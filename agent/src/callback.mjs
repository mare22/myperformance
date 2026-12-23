// Delivers a run's events to Laravel: POST <callback>/internal/ai/runs/<run_id>/events, signed
// (hmac.mjs), in batches about every 150 ms, strictly in order: batch N+1 leaves only after
// Laravel acknowledged batch N (2xx). A failed batch is retried with backoff and the events that
// arrived meanwhile ride along in the next attempt (Laravel deduplicates by `seq`, see below).
//
// Body: {run_id, seq, events: [...], done}
//   seq   1, 2, 3, ... per run; a retried batch keeps its seq and its events, so Laravel can
//         drop a seq it already stored (idempotent)
//   done  true on the last batch (the one that ends with the result event)
//
// Laravel's answer:
//   2xx       stored
//   404/410   it no longer wants this run (unknown, finished, cancelled): the run is stopped
//   other 4xx not retried (a bug on one side), logged; the run is stopped
//   5xx, 429, network errors: retried with backoff for up to MP_AGENT_CALLBACK_RETRY_FOR_MS

import { signHeaders } from './hmac.mjs';
import { logger } from './log.mjs';
import { redactDeep } from './redact.mjs';

const MAX_BATCH_BYTES = 512 * 1024;

export class CallbackSink {
  /**
   * @param {object} o
   * @param {string} o.url         full URL of the run's events endpoint
   * @param {string} o.path        its path (signed)
   * @param {string} o.key         HMAC key that signs
   * @param {string} o.runId
   * @param {number} o.batchMs
   * @param {number} o.timeoutMs   per request
   * @param {number} o.retryForMs  give up on a batch after this long
   * @param {(reason: string) => void} o.onRejected   Laravel does not want the run any more
   * @param {typeof fetch} [o.fetchImpl]
   */
  constructor(o) {
    Object.assign(this, o);
    this.fetchImpl = o.fetchImpl || fetch;
    this.queue = [];
    this.seq = 0;
    this.inflight = null; // {seq, events, done}
    this.timer = null;
    this.closed = false; // done batch queued
    this.dead = false; // delivery gave up
    this.delivered = 0;
    this.finished = new Promise((resolve) => { this.resolveFinished = resolve; });
  }

  push(event) {
    if (this.dead) return;
    const last = this.queue[this.queue.length - 1];
    // coalesce consecutive text of the same message: fewer, larger events
    if (last && event.type === 'text_delta' && last.type === 'text_delta' && last.message_id === event.message_id && last.text.length < 16_384) {
      last.text += event.text;
    } else {
      this.queue.push({ ...event });
    }
    this.schedule();
  }

  /** The last event has been pushed: flush now and resolve `finished` once delivered (or dead). */
  close() {
    this.closed = true;
    this.schedule(0);
    return this.finished;
  }

  schedule(delay = this.batchMs) {
    if (this.timer || this.inflight || this.dead) return;
    this.timer = setTimeout(() => {
      this.timer = null;
      this.flush();
    }, delay);
  }

  takeBatch() {
    const events = [];
    let size = 0;
    while (this.queue.length) {
      const next = this.queue[0];
      const n = JSON.stringify(next).length;
      if (events.length && size + n > MAX_BATCH_BYTES) break;
      events.push(this.queue.shift());
      size += n;
    }
    return events;
  }

  async flush() {
    if (this.inflight || this.dead) return;
    if (!this.queue.length) {
      if (this.closed && this.delivered === this.seq) this.resolveFinished({ delivered: true });
      return;
    }
    const events = this.takeBatch();
    this.seq += 1;
    // the result is always the run's last event: the batch that carries it is the done batch,
    // whether or not close() has been called yet
    const done = this.queue.length === 0 && events.at(-1)?.type === 'result';
    this.inflight = { seq: this.seq, events, done };
    const ok = await this.deliver(this.inflight);
    this.inflight = null;
    if (!ok) {
      this.dead = true;
      this.queue = [];
      this.resolveFinished({ delivered: false });
      return;
    }
    this.delivered = this.seq;
    if (this.queue.length) this.schedule(this.closed ? 0 : this.batchMs);
    else if (this.closed) this.resolveFinished({ delivered: true });
  }

  async deliver(batch) {
    const body = JSON.stringify(redactDeep({ run_id: this.runId, seq: batch.seq, events: batch.events, done: batch.done }));
    const started = Date.now();
    let attempt = 0;
    for (;;) {
      attempt += 1;
      let status = 0;
      let failure = null;
      try {
        const res = await this.fetchImpl(this.url, {
          method: 'POST',
          headers: { 'content-type': 'application/json', accept: 'application/json', ...signHeaders(this.key, 'POST', this.path, body) },
          body,
          signal: AbortSignal.timeout(this.timeoutMs),
        });
        status = res.status;
        await res.arrayBuffer().catch(() => {});
      } catch (e) {
        failure = e.name === 'TimeoutError' ? 'timeout' : e.cause?.code || e.code || e.name || 'network error';
      }
      if (status >= 200 && status < 300) return true;
      if (status === 404 || status === 410) {
        logger.warn('callback: Laravel no longer wants this run', { run_id: this.runId, seq: batch.seq, status });
        this.onRejected?.(`callback answered ${status}`);
        return false;
      }
      if (status >= 400 && status < 500 && status !== 408 && status !== 429) {
        logger.error('callback: refused, not retried', { run_id: this.runId, seq: batch.seq, status });
        this.onRejected?.(`callback answered ${status}`);
        return false;
      }
      const elapsed = Date.now() - started;
      if (elapsed >= this.retryForMs) {
        logger.error('callback: gave up on a batch', { run_id: this.runId, seq: batch.seq, status, failure, attempts: attempt });
        this.onRejected?.('callback unreachable');
        return false;
      }
      const delay = Math.min(5000, 200 * 2 ** Math.min(attempt - 1, 5)) + Math.floor(Math.random() * 100);
      logger.warn('callback: retrying', { run_id: this.runId, seq: batch.seq, status, failure, attempt, delay_ms: delay });
      await new Promise((r) => setTimeout(r, delay));
    }
  }
}
