// Unit tests of the AI run follower (src/api/ai/stream.ts), with node's own test runner:
//   node --test scripts/test-ai-stream.mjs      (from web/; Node 22.18+ strips the types itself)
// A scripted fetch stands in for GET /api/v1/ai/runs/{id}/stream and records every request's
// Last-Event-ID; sleeping is instant.
import { test } from 'node:test'
import assert from 'node:assert/strict'
import { followRun, parseFrames } from '../src/api/ai/stream.ts'
import { foldEvent } from '../src/api/ai/fold.ts'

const enc = new TextEncoder()

/** A Response whose body streams these string chunks. */
function sse(chunks, status = 200, headers = {}) {
  const body = new ReadableStream({
    start(c) {
      for (const chunk of chunks) c.enqueue(enc.encode(chunk))
      c.close()
    },
  })
  return new Response(body, { status, headers: { 'Content-Type': 'text/event-stream', ...headers } })
}

const frame = (id, event, data) => `${id ? `id: ${id}\n` : ''}event: ${event}\ndata: ${JSON.stringify(data)}\n\n`
const done = { type: 'done', run: { id: 7, kind: 'chat', status: 'succeeded' }, message: { id: 3, text: 'ab' } }

function harness(script) {
  const asked = []
  const fetchImpl = async (url, init) => {
    asked.push({ url, last: init.headers['Last-Event-ID'] ?? null })
    const next = script.shift()
    if (!next) throw new Error('no more answers')
    if (next instanceof Error) throw next
    return typeof next === 'function' ? next() : next
  }
  return { asked, fetchImpl, sleep: async () => {} }
}

test('parses frames split anywhere, comments and retry included', () => {
  const a = parseFrames('retry: 2000\n\n: ping\n\nid: 1-0\nevent: text_delta\ndata: {"type":"text_delta","text":"a"}\n\nid: 1-1\nev')
  assert.equal(a.retryMs, 2000)
  assert.deepEqual(a.frames.map((f) => f.id), ['1-0'])
  assert.equal(a.rest, 'id: 1-1\nev')
  const b = parseFrames(a.rest + 'ent: done\ndata: {}\r\n\r\n')
  assert.deepEqual(b.frames, [{ id: '1-1', event: 'done', data: '{}' }])
})

test('follows to done, reconnects on `reconnect` with the last id, and never repeats an event', async () => {
  const h = harness([
    sse([frame('1-0', 'text_delta', { type: 'text_delta', text: 'a', message_id: 'm' }), 'event: reconnect\ndata: {}\n\n']),
    sse([frame('1-1', 'text_delta', { type: 'text_delta', text: 'b', message_id: 'm' }), frame('1-999999999', 'done', done)]),
  ])
  const seen = []
  const f = followRun(7, { onEvent: (e, id) => seen.push([e.type, id]), fetchImpl: h.fetchImpl, sleep: h.sleep })
  const end = await f.done
  assert.equal(end.type, 'done')
  assert.deepEqual(seen, [['text_delta', '1-0'], ['text_delta', '1-1'], ['done', '1-999999999']])
  assert.deepEqual(h.asked.map((a) => a.last), [null, '1-0'])
  assert.equal(h.asked[0].url, '/api/v1/ai/runs/7/stream')
  assert.equal(f.lastEventId, '1-999999999')
})

test('resumes after a dropped connection and waits out a 429', async () => {
  const h = harness([
    sse([frame('2-0', 'tool_start', { type: 'tool_start', id: 't', tool: 'food_day', allowed: true })]),
    new TypeError('network down'),
    () => new Response('{"code":"too_many_streams"}', { status: 429, headers: { 'Retry-After': '1' } }),
    sse([frame('2-999999999', 'done', done)]),
  ])
  const f = followRun(7, { lastEventId: '1-4', onEvent: () => {}, fetchImpl: h.fetchImpl, sleep: h.sleep })
  assert.equal((await f.done).type, 'done')
  assert.deepEqual(h.asked.map((a) => a.last), ['1-4', '2-0', '2-0', '2-0'])
})

test('stops on a refusal retrying cannot fix, and on close()', async () => {
  const h = harness([() => new Response('{"code":"not_found"}', { status: 404 })])
  const errors = []
  const f = followRun(9, { onEvent: () => {}, onError: (e) => errors.push(e), fetchImpl: h.fetchImpl, sleep: h.sleep })
  assert.equal(await f.done, null)
  assert.deepEqual(errors, [{ status: 404, code: 'not_found' }])

  const hang = harness([() => new Promise(() => {})])
  const g = followRun(9, { onEvent: () => {}, fetchImpl: hang.fetchImpl, sleep: hang.sleep })
  g.close()
  assert.equal(await g.done, null)
})

test('folds events into blocks the way the server stores them, a withheld message dropped', () => {
  const blocks = []
  const refused = new Set()
  for (const e of [
    { type: 'text_delta', text: 'Gle', message_id: 'm1' },
    { type: 'text_delta', text: 'dam.', message_id: 'm1' },
    { type: 'tool_start', id: 't1', tool: 'training_today', allowed: true, args: '{}' },
    { type: 'tool_end', id: 't1', tool: 'training_today', ok: true, error: null, ms: 210 },
    { type: 'text_delta', text: 'skriveno', message_id: 'm2' },
    { type: 'error', kind: 'refused', final: false, message: 'x', message_id: 'm2' },
  ]) foldEvent(blocks, refused, e)
  assert.equal(blocks[0].text, 'Gledam.')
  assert.deepEqual([blocks[1].tool, blocks[1].ok, blocks[1].ms], ['training_today', true, 210])
  assert.ok(refused.has('m2'))
})
