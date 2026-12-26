// Unit tests of the offline outbox core (src/lib/outbox.ts), with node's own test runner:
//   node --test scripts/test-outbox.mjs        (from web/; Node 22.18+ strips the types itself)
// A memory store, a fake clock and a scripted `send` stand in for IndexedDB, time and the network.
import { test } from 'node:test'
import assert from 'node:assert/strict'
import { createOutbox, memoryStore, isRetryable, OutboxRejected, newClientId } from '../src/lib/outbox.ts'
import { isStrengthWrite, keptSession, namesSession, refusedWrites, stillStands } from '../src/api/strength/writes.ts'

function harness(script = []) {
  let t = 1_000_000
  const sent = []
  const store = memoryStore()
  const timers = []
  const queue = [...script]
  const send = async (entry) => {
    sent.push({ method: entry.method, url: entry.url, body: entry.body })
    const next = queue.length ? queue.shift() : { ok: true, status: 200, data: {} }
    return typeof next === 'function' ? next(entry) : next
  }
  const landed = []
  const refused = []
  const box = createOutbox({
    store,
    send,
    now: () => t,
    random: () => 0.5,
    uuid: () => 'aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeeeee',
    onSent: (e) => landed.push(e.url),
    onFailed: (e, err) => refused.push([e.url, err.status, err.code]),
    setTimer: (fn, ms) => {
      timers.push({ fn, ms })
      return timers.length
    },
    clearTimer: () => {},
  })
  return { box, store, sent, landed, refused, timers, queue, advance: (ms) => (t += ms) }
}

const offline = { ok: false, status: null, code: null, retry: true }
const create = (n) => ({ method: 'POST', url: '/nutrition/meals', scope: 'nutrition', body: { client_id: `cid-${n}`, kind: 'quick', kcal: n } })

test('a write that goes through is sent once and leaves the store', async () => {
  const h = harness([{ ok: true, status: 201, data: { meal: { id: 7 } } }])
  const r = await h.box.submit(create(1))
  assert.equal(r.status, 'sent')
  assert.deepEqual(r.data, { meal: { id: 7 } })
  assert.equal(r.entry.clientId, 'cid-1') // the body's client_id is the entry's key
  assert.equal(h.store.rows.size, 0)
  assert.equal(h.box.state().pending, 0)
  assert.deepEqual(h.landed, ['/nutrition/meals'])
})

test('offline, a write is kept, retried with backoff, and lands on the next round', async () => {
  const h = harness([offline, offline])
  const r = await h.box.submit(create(1))
  assert.equal(r.status, 'queued')
  assert.equal(h.box.state().pending, 1)
  assert.equal(h.store.rows.size, 1)
  const [entry] = h.box.entries()
  assert.equal(entry.attempts, 1)
  assert.equal(entry.nextAt - 1_000_000, 2000) // 2 s, jitter centred (random 0.5)

  assert.deepEqual(await h.box.flush(), { sent: 0, failed: 0, deferred: 0 }) // not due yet
  h.advance(2000)
  assert.deepEqual(await h.box.flush(), { sent: 0, failed: 0, deferred: 1 })
  assert.equal(h.box.entries()[0].nextAt - 1_002_000, 4000) // then 4 s
  assert.deepEqual(h.box.entries()[0].lastError, { status: null, code: null })
  h.advance(4000)
  assert.deepEqual(await h.box.flush(), { sent: 1, failed: 0, deferred: 0 })
  assert.equal(h.box.state().pending, 0)
  assert.equal(h.sent.length, 3)
  assert.ok(h.timers.length > 0) // a retry round was scheduled
})

test('backoff doubles from 2 s and is capped at five minutes', async () => {
  const h = harness(Array(12).fill(offline))
  let clock = 1_000_000
  await h.box.submit(create(1))
  const delays = [h.box.entries()[0].nextAt - clock]
  for (let i = 0; i < 9; i++) {
    clock += 1
    h.advance(1)
    await h.box.flush(true)
    delays.push(h.box.entries()[0].nextAt - clock)
  }
  assert.deepEqual(delays, [2000, 4000, 8000, 16000, 32000, 64000, 128000, 256000, 300000, 300000])
  assert.equal(h.box.entries()[0].attempts, 10)
})

test('two creates are never merged, and go out in the order they were made', async () => {
  const h = harness([offline])
  await h.box.submit(create(1))
  await h.box.enqueue(create(2))
  assert.equal(h.box.state().pending, 2)
  h.advance(10_000)
  await h.box.flush()
  assert.deepEqual(h.sent.map((s) => s.body.kcal), [1, 1, 2])
  assert.equal(h.box.state().pending, 0)
})

test('PATCHes to one row are merged while they wait, keeping the first edit\'s version', async () => {
  const h = harness([offline])
  const url = '/nutrition/meals/12'
  await h.box.submit({ method: 'PATCH', url, scope: 'nutrition', body: { slot: 'lunch', updated_at: 'v1' } })
  await h.box.enqueue({ method: 'PATCH', url, scope: 'nutrition', body: { slot: 'dinner', time: '19:00', updated_at: 'v2' } })
  await h.box.enqueue({ method: 'PATCH', url: '/nutrition/meals/13', scope: 'nutrition', body: { slot: 'snack' } })
  assert.equal(h.box.state().pending, 2)
  h.advance(10_000)
  await h.box.flush()
  assert.deepEqual(h.sent.at(-2), { method: 'PATCH', url, body: { slot: 'dinner', time: '19:00', updated_at: 'v1' } })
  assert.deepEqual(h.sent.at(-1).url, '/nutrition/meals/13')
})

test('field-by-field PUTs that name their key (a check-in day) merge like PATCHes; other PUTs never do', async () => {
  const h = harness([offline])
  const url = '/wellness/checkin/2026-06-17'
  const key = `PUT ${url}`
  await h.box.submit({ method: 'PUT', url, scope: 'checkin', coalesce: key, versionField: 'version', body: { mood: 4, version: 1 } })
  await h.box.enqueue({ method: 'PUT', url, scope: 'checkin', coalesce: key, versionField: 'version', body: { fatigue: 3, version: 2 } })
  await h.box.enqueue({ method: 'PUT', url: '/wellness/inbox/activity/9', scope: 'wellness', body: { state: 'saved' } })
  await h.box.enqueue({ method: 'PUT', url: '/wellness/inbox/activity/9', scope: 'wellness', body: { state: 'skipped' } })
  assert.equal(h.box.state().pending, 3)
  h.advance(10_000)
  await h.box.flush()
  assert.deepEqual(h.sent.at(-3), { method: 'PUT', url, body: { mood: 4, fatigue: 3, version: 1 } })
})

// A write that replaces a whole value (the pinned muscles): the scripted `send` holds the first one
// on its way until the test lets it end, so that newer choices are made meanwhile.
const pins = (...muscles) => ({ method: 'PUT', url: '/strength/muscles/pins', scope: 'strength', coalesce: 'PUT /strength/muscles/pins', replaces: true, body: { muscles } })
const until = async (cond) => {
  while (!cond()) await new Promise((r) => setImmediate(r))
}
function held(outcome) {
  let end
  const waiting = new Promise((r) => (end = r))
  return { send: () => waiting.then(() => outcome), end }
}

test('whole replaces that wait merge into the last one', async () => {
  const h = harness([offline])
  assert.equal((await h.box.submit(pins('chest'))).status, 'queued')
  await h.box.enqueue(pins('chest', 'lats'))
  await h.box.enqueue(pins('lats'))
  assert.equal(h.box.state().pending, 1)
  h.advance(10_000)
  assert.deepEqual(await h.box.flush(), { sent: 1, failed: 0, deferred: 0 })
  assert.deepEqual(h.sent.map((s) => s.body.muscles), [['chest'], ['lats']])
})

test('a whole replace made while an older one is on its way is the last one sent: the older one is dropped, never tried again', async () => {
  const first = held(offline)
  const h = harness([first.send])
  const a = h.box.submit(pins('chest'))
  await until(() => h.sent.length === 1)
  // two more choices while the first is on its way: they cannot merge into it, so they wait as one
  const b = h.box.submit(pins('chest', 'lats'))
  const c = h.box.submit(pins('chest', 'lats', 'biceps'))
  await until(() => h.box.state().pending === 2)
  first.end()
  assert.equal((await a).status, 'dropped')
  assert.equal((await b).status, 'queued')
  assert.equal((await c).status, 'queued')
  // only the newest choice is kept, in the store too
  assert.deepEqual(h.box.entries().map((e) => e.body.muscles), [['chest', 'lats', 'biceps']])
  assert.equal(h.store.rows.size, 1)
  assert.deepEqual(await h.box.flush(), { sent: 1, failed: 0, deferred: 0 })
  // however long the outbox goes on, the first choice never follows the last
  h.advance(600_000)
  assert.deepEqual(await h.box.flush(true), { sent: 0, failed: 0, deferred: 0 })
  assert.deepEqual(h.sent.map((s) => s.body.muscles), [['chest'], ['chest', 'lats', 'biceps']])
  assert.equal(h.store.rows.size, 0)
})

test('a whole replace that lands while a newer one waits is followed by the newer one', async () => {
  const first = held({ ok: true, status: 200, data: { pins: 'first' } })
  const h = harness([first.send, { ok: true, status: 200, data: { pins: 'second' } }])
  const a = h.box.submit(pins('chest'))
  await until(() => h.sent.length === 1)
  const b = h.box.submit(pins('lats'))
  await until(() => h.box.state().pending === 2)
  first.end()
  assert.deepEqual((await a).data, { pins: 'first' })
  assert.deepEqual((await b).data, { pins: 'second' })
  assert.deepEqual(h.sent.map((s) => s.body.muscles), [['chest'], ['lats']])
  assert.equal(h.store.rows.size, 0)
})

test('a field-by-field PUT is not a whole replace: one on its way that fails is tried again, after the later one', async () => {
  const first = held(offline)
  const h = harness([first.send])
  const url = '/wellness/checkin/2026-06-17'
  const checkin = (body) => ({ method: 'PUT', url, scope: 'checkin', coalesce: `PUT ${url}`, body })
  const a = h.box.submit(checkin({ mood: 4 }))
  await until(() => h.sent.length === 1)
  const b = h.box.submit(checkin({ fatigue: 3 }))
  await until(() => h.box.state().pending === 2)
  first.end()
  assert.equal((await a).status, 'queued')
  assert.equal((await b).status, 'queued')
  assert.equal(h.box.state().pending, 2)
  assert.deepEqual(await h.box.flush(), { sent: 1, failed: 0, deferred: 0 })
  h.advance(10_000)
  assert.deepEqual(await h.box.flush(), { sent: 1, failed: 0, deferred: 0 })
  // its fields are its own: dropping it would lose the mood
  assert.deepEqual(h.sent.map((s) => s.body), [{ mood: 4 }, { fatigue: 3 }, { mood: 4 }])
})

test('a DELETE drops the edits waiting for the same row, and a 404 on it counts as done', async () => {
  const h = harness([offline, { ok: false, status: 404, code: null, retry: false }])
  const url = '/nutrition/meals/12'
  const patch = h.box.submit({ method: 'PATCH', url, scope: 'nutrition', body: { slot: 'lunch' } })
  assert.equal((await patch).status, 'queued')
  const del = await h.box.enqueue({ method: 'DELETE', url, scope: 'nutrition' })
  assert.equal(h.box.entries().length, 1)
  assert.equal(h.box.entries()[0].id, del.id)
  h.advance(10_000)
  assert.deepEqual(await h.box.flush(), { sent: 1, failed: 0, deferred: 0 })
  assert.equal(h.store.rows.size, 0)
})

test('a refused write is kept as failed with its code, and the round goes on', async () => {
  const h = harness([{ ok: false, status: 422, code: 'invalid', retry: false }, { ok: true, status: 201, data: {} }])
  await assert.rejects(h.box.submit(create(1)), (e) => e instanceof OutboxRejected && e.error.status === 422)
  assert.deepEqual(h.box.state(), { pending: 0, failed: 1, sending: false, byScope: { nutrition: { pending: 0, failed: 1 } } })
  const r = await h.box.submit(create(2))
  assert.equal(r.status, 'sent')
  assert.deepEqual(h.refused, [['/nutrition/meals', 422, 'invalid']])
  const failed = h.box.entries()[0]
  await h.box.discard(failed.id)
  assert.equal(h.box.state().failed, 0)
})

test('a network failure stops the round, so a later write never overtakes an earlier one', async () => {
  const h = harness([offline])
  await h.box.enqueue(create(1))
  await h.box.enqueue(create(2))
  await h.box.flush()
  assert.equal(h.sent.length, 1)
  assert.equal(h.box.state().pending, 2)
})

test('a landed edit moves the waiting edits made against the same version to the new one', async () => {
  const url = '/nutrition/meal-items/5'
  let release
  const h = harness([
    () => new Promise((resolve) => (release = () => resolve({ ok: true, status: 200, data: { item: { updated_at: 'v2' } } }))),
    { ok: true, status: 200, data: { item: { updated_at: 'v3' } } },
  ])
  const first = h.box.submit({ method: 'PATCH', url, scope: 'nutrition', body: { amount: 2, updated_at: 'v1' }, versionPath: 'item.updated_at' })
  await new Promise((r) => setTimeout(r, 0))
  // made while the first is out, against the same version: a new entry, not a merge into the one in flight
  await h.box.enqueue({ method: 'PATCH', url, scope: 'nutrition', body: { amount: 3, updated_at: 'v1' }, versionPath: 'item.updated_at' })
  release()
  assert.equal((await first).status, 'sent')
  await h.box.flush()
  assert.deepEqual(h.sent.map((s) => s.body), [{ amount: 2, updated_at: 'v1' }, { amount: 3, updated_at: 'v2' }])
})

test('what is kept survives a reload: a new outbox on the same store finds it', async () => {
  const h = harness([offline])
  await h.box.submit(create(1))
  const sent = []
  const again = createOutbox({ store: h.store, send: async (e) => (sent.push(e.body.client_id), { ok: true, status: 200, data: {} }), setTimer: () => 0, clearTimer: () => {} })
  await again.load()
  assert.equal(again.state().pending, 1)
  await again.flush(true)
  assert.deepEqual(sent, ['cid-1'])
  assert.equal(h.store.rows.size, 0)
})

test('a kept write to a path the server does not have (404) fails for good, and the writes behind it still go', async () => {
  const h = harness([offline])
  await h.box.submit({ method: 'POST', url: '/strength/no-such-path', scope: 'strength', body: { client_id: 'cid-old' } })
  await h.box.enqueue({ method: 'POST', url: '/strength/sessions', scope: 'strength', body: { client_id: 'cid-s1' } })
  const sent = []
  const send = async (e) => (sent.push(e.url), e.url === '/strength/no-such-path' ? { ok: false, status: 404, code: null, retry: false } : { ok: true, status: 201, data: {} })
  const again = createOutbox({ store: h.store, send, setTimer: () => 0, clearTimer: () => {} })
  assert.deepEqual(await again.flush(true), { sent: 1, failed: 1, deferred: 0 })
  assert.deepEqual(sent, ['/strength/no-such-path', '/strength/sessions'])
  assert.deepEqual(again.state().byScope, { strength: { pending: 0, failed: 1 } })
  // a second round leaves the failed one alone
  assert.deepEqual(await again.flush(true), { sent: 0, failed: 0, deferred: 0 })
  assert.equal(sent.length, 2)
})

test('a kept write the app no longer makes is deleted when the store is read: never sent, never counted, nothing waits behind it', async () => {
  const h = harness([offline])
  // kept while offline: a write of a screen that is gone, a failed one of the same kind, a create
  // the API no longer takes (sets, no sentence), and one the app still makes
  await h.box.submit({ method: 'POST', url: '/strength/sessions/7/exercises', scope: 'strength', body: { client_id: 'cid-old' } })
  await h.box.enqueue({ method: 'DELETE', url: '/strength/sets/3', scope: 'strength' })
  await h.box.enqueue({ method: 'POST', url: '/strength/sessions', scope: 'strength', body: { client_id: 'cid-s0', local_date: '2026-06-15', exercises: [] } })
  await h.box.enqueue({ method: 'POST', url: '/strength/sessions', scope: 'strength', body: { client_id: 'cid-s1', activity_id: 5, sentence: 'plank 3x60 s' } })
  const [, stale] = h.box.entries()
  await h.store.put({ ...stale, state: 'failed', lastError: { status: 404, code: null } })
  assert.equal(h.store.rows.size, 4)

  const sent = []
  const known = (e) => e.scope !== 'strength' || isStrengthWrite(e.method, e.url, e.body)
  const again = createOutbox({ store: h.store, send: async (e) => (sent.push(`${e.method} ${e.url}`), { ok: true, status: 201, data: {} }), known, setTimer: () => 0, clearTimer: () => {} })
  await again.load()
  assert.deepEqual(again.state().byScope, { strength: { pending: 1, failed: 0 } })
  assert.deepEqual([...h.store.rows.values()].map((e) => e.body.client_id), ['cid-s1'])
  assert.deepEqual(await again.flush(true), { sent: 1, failed: 0, deferred: 0 })
  assert.deepEqual(sent, ['POST /strength/sessions'])
  assert.equal(h.store.rows.size, 0)
})

test('a store that cannot delete still keeps an unknown write out of the round', async () => {
  const h = harness([offline])
  await h.box.submit({ method: 'DELETE', url: '/strength/sets/3', scope: 'strength' })
  const store = { ...h.store, delete: async () => Promise.reject(new Error('read-only')) }
  const sent = []
  const again = createOutbox({ store, send: async (e) => (sent.push(e.url), { ok: true, status: 200, data: {} }), known: () => false, setTimer: () => 0, clearTimer: () => {} })
  assert.deepEqual(await again.flush(true), { sent: 0, failed: 0, deferred: 0 })
  assert.deepEqual(sent, [])
  assert.deepEqual(again.state(), { pending: 0, failed: 0, sending: false, byScope: {} })
})

test('the strength writes the app makes: a session of a sentence or of exercises, either changed, a session tied or deleted (by id or client id), the pins', () => {
  for (const [method, url, body] of [
    ['POST', '/strength/sessions', { client_id: 'c', activity_id: 5, sentence: 'plank 3x60 s' }],
    ['PATCH', '/strength/sessions/42', { version: 2, sentence: 'plank 3x75 s' }],
    ['PATCH', '/strength/sessions/aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeeeee', { sentence: 'plank 3x75 s' }],
    ['PATCH', '/strength/sessions/42', { activity_id: 5 }],
    ['POST', '/strength/sessions', { client_id: 'c', activity_id: 5, exercises: [{ name: 'Plank' }] }],
    ['PUT', '/strength/sessions/42/exercises', { version: 2, exercises: [{ name: 'Plank' }] }],
    ['PUT', '/strength/sessions/aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeeeee/exercises', { version: 1, exercises: [{ name: 'Plank' }] }],
    ['DELETE', '/strength/sessions/42', { version: 2 }],
    ['DELETE', '/strength/sessions/aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeeeee', null],
    ['PUT', '/strength/muscles/pins', { muscles: [] }],
  ]) {
    assert.equal(isStrengthWrite(method, url, body), true, `${method} ${url}`)
  }
  for (const [method, url, body] of [
    ['DELETE', '/strength/sessions', null],
    ['DELETE', '/strength/sessions/42/exercises', null],
    ['POST', '/strength/sessions/42/exercises', { exercise: 'Plank' }],
    // all of the exercises or none of the write: no version, or nothing to put in their place
    ['PUT', '/strength/sessions/42/exercises', { exercises: [{ name: 'Plank' }] }],
    ['PUT', '/strength/sessions/42/exercises', { version: 2, exercises: [] }],
    ['POST', '/strength/sessions', { client_id: 'c', activity_id: 5, exercises: [] }],
    ['POST', '/strength/sessions/42/order', { exercises: [1] }],
    ['PATCH', '/strength/session-exercises/7', { note: 'x' }],
    ['POST', '/strength/session-exercises/7/sets', { reps: 5 }],
    ['PATCH', '/strength/sets/3', { reps: 5 }],
    ['DELETE', '/strength/sets/3', undefined],
    // the paths that stay, with what they no longer take: sets or a day in place of a sentence, a note, an untying
    ['POST', '/strength/sessions', { client_id: 'c', local_date: '2026-06-15', exercises: [] }],
    ['POST', '/strength/sessions', { client_id: 'c', local_date: '2026-06-15', sentence: 'plank 3x60 s' }],
    ['PATCH', '/strength/sessions/42', { version: 2, note: 'x', time: '07:00' }],
    ['PATCH', '/strength/sessions/42', { activity_id: null }],
    ['PATCH', '/strength/sessions', { sentence: 'x' }],
    ['PUT', '/strength/muscles/pins', null],
    ['POST', '/nutrition/meals', { name: 'x' }],
  ]) {
    assert.equal(isStrengthWrite(method, url, body), false, `${method} ${url} ${JSON.stringify(body)}`)
  }
})

test('a gym session written offline is read back from the outbox: the sentence, then the exercises over it, then nothing once it is deleted', async () => {
  const h = harness([offline])
  const cid = 'aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeeeee'
  const kept = (activity, session = null) => keptSession(h.box.entries(), activity, session)
  assert.equal(kept(5), null)
  await h.box.submit({ method: 'POST', url: '/strength/sessions', scope: 'strength', body: { client_id: cid, activity_id: 5, sentence: 'plank 3x60 s' } })
  assert.deepEqual(kept(5), { sentence: 'plank 3x60 s', cards: null, row: cid })
  assert.equal(kept(6), null) // another activity's card
  // an edit of the session, named by its id or by the client id it was created with
  await h.box.enqueue({ method: 'PATCH', url: '/strength/sessions/42', scope: 'strength', body: { version: 1, sentence: 'plank 3x75 s' } })
  assert.equal(kept(5, { id: 42, client_id: cid }).sentence, 'plank 3x75 s')
  await h.box.enqueue({ method: 'PATCH', url: `/strength/sessions/${cid}`, scope: 'strength', body: { sentence: 'plank 3x90 s' }, coalesce: false })
  assert.equal(kept(5, { id: 42, client_id: cid }).sentence, 'plank 3x90 s')
  assert.equal(kept(5, { id: 43, client_id: null }).sentence, 'plank 3x60 s') // another session's edits are not this one's
  // a tie has nothing to draw
  await h.box.enqueue({ method: 'PATCH', url: '/strength/sessions/7', scope: 'strength', body: { activity_id: 9 } })
  assert.equal(kept(9, { id: 7, client_id: null }), null)
  // the exercises say whose they are: found also before the session they belong to is known here
  const cards = [{ key: 'ue:4:time' }]
  await h.box.enqueue({ method: 'PUT', url: `/strength/sessions/${cid}/exercises`, scope: 'strength', body: { version: 1, exercises: [{ name: 'Plank' }] }, view: { activity_id: 5, cards } })
  assert.deepEqual(kept(5), { sentence: 'plank 3x60 s', cards, row: cid })
  await h.box.enqueue({ method: 'DELETE', url: `/strength/sessions/${cid}`, scope: 'strength', view: { activity_id: 5 } })
  assert.deepEqual(kept(5), { sentence: null, cards: null, row: null })
  await h.box.enqueue({ method: 'POST', url: '/strength/sessions', scope: 'strength', body: { client_id: 'cid-2', activity_id: 5, exercises: [{ name: 'Plank' }] }, view: { activity_id: 5, cards } })
  assert.deepEqual(kept(5), { sentence: null, cards, row: 'cid-2' })
})

test('exercises saved offline that the server refuses later are kept with what was typed, and no longer wait', async () => {
  const stale = { ok: false, status: 409, code: 'stale', retry: false, data: { code: 'stale', version: 4 } }
  const h = harness([offline, stale])
  const cards = [{ key: 'ue:4:time' }]
  const put = { method: 'PUT', url: '/strength/sessions/42/exercises', scope: 'strength', body: { version: 2, exercises: [{ name: 'Plank' }] }, view: { activity_id: 5, cards } }
  assert.equal((await h.box.submit(put)).status, 'queued')
  assert.deepEqual(refusedWrites(h.box.entries(), 5, null), [])
  await h.box.flush(true)
  assert.equal(keptSession(h.box.entries(), 5, { id: 42, client_id: null }), null)
  const [entry] = refusedWrites(h.box.entries(), 5, { id: 42, client_id: null })
  assert.deepEqual([entry.view.cards, entry.lastError.code], [cards, 'stale'])
  assert.deepEqual(refusedWrites(h.box.entries(), 6, { id: 43, client_id: null }), [])
  assert.equal(h.store.rows.size, 1) // also after a reload
})

test('what a waiting write is drawn from is kept with it, never sent, and is the newest one after a merge', async () => {
  const h = harness([offline])
  const put = (n) => ({ method: 'PUT', url: '/strength/sessions/42/exercises', scope: 'strength', coalesce: 'PUT /strength/sessions/42/exercises', replaces: true, versionField: 'version', body: { version: n, exercises: [n] }, view: { n } })
  await h.box.submit(put(1))
  await h.box.enqueue(put(2))
  const [entry] = h.box.entries()
  assert.deepEqual([entry.view, entry.body], [{ n: 2 }, { version: 1, exercises: [2] }])
  await h.box.flush(true)
  assert.deepEqual(h.sent.at(-1), { method: 'PUT', url: '/strength/sessions/42/exercises', body: { version: 1, exercises: [2] } })
})

test('a DELETE drops the writes waiting under its row too, and leaves another row whose id starts the same', async () => {
  const h = harness([offline])
  await h.box.submit({ method: 'PUT', url: '/strength/sessions/42/exercises', scope: 'strength', body: { version: 2 } })
  await h.box.enqueue({ method: 'PUT', url: '/strength/sessions/421/exercises', scope: 'strength', body: { version: 2 } })
  await h.box.enqueue({ method: 'DELETE', url: '/strength/sessions/42', scope: 'strength' })
  assert.deepEqual(h.box.entries().map((e) => `${e.method} ${e.url}`), ['PUT /strength/sessions/421/exercises', 'DELETE /strength/sessions/42'])
})

test('in a lane a later write never overtakes one that waits for its next try, and has it tried again at once', async () => {
  const h = harness([offline, offline])
  const cid = 'aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeeeee'
  const lane = 'strength/activity/5'
  const post = { method: 'POST', url: '/strength/sessions', scope: 'strength', lane, body: { client_id: cid, activity_id: 5, exercises: [1] } }
  const put = { method: 'PUT', url: `/strength/sessions/${cid}/exercises`, scope: 'strength', lane, body: { version: 1, exercises: [2] } }
  assert.equal((await h.box.submit(post)).status, 'queued')
  // the server is back, but nobody has said so: the create would wait two more seconds
  const second = h.box.submit(put)
  assert.equal((await second).status, 'queued') // still no answer: the create was tried first, and the edit stayed behind it
  assert.deepEqual(h.sent.map((r) => r.method), ['POST', 'POST'])
  // due at different times: the edit is due now, its create is not
  assert.deepEqual(await h.box.flush(), { sent: 0, failed: 0, deferred: 0 })
  // the next round is planned for the create, not for the edit that waits behind it
  assert.equal(h.timers.at(-1).ms, h.box.entries()[0].nextAt - 1_000_000)
  h.advance(4000)
  assert.deepEqual(await h.box.flush(), { sent: 2, failed: 0, deferred: 0 })
  assert.deepEqual(h.sent.slice(2).map((r) => `${r.method} ${r.url}`), ['POST /strength/sessions', `PUT /strength/sessions/${cid}/exercises`])
})

test('a write out of the lane still overtakes one that waits, and a refused one lets the lane go on', async () => {
  const h = harness([offline, { ok: true, status: 200, data: {} }, { ok: false, status: 409, code: 'stale', retry: false }, { ok: true, status: 201, data: {} }])
  const write = (url, lane) => ({ method: 'POST', url, scope: 'strength', lane, body: { client_id: url } })
  await h.box.submit(write('/a', 'one'))
  assert.equal((await h.box.submit(write('/b', 'two'))).status, 'sent')
  await h.box.enqueue(write('/c', 'one'))
  assert.deepEqual(await h.box.flush(), { sent: 1, failed: 1, deferred: 0 })
  assert.deepEqual(h.sent.map((r) => r.url), ['/a', '/b', '/a', '/c'])
})

test('a session deleted offline does not stand for the one written in its place', async () => {
  const h = harness([offline])
  const old = { id: 42, client_id: null }
  const cards = [{ key: 'ue:4:time' }]
  const kept = () => keptSession(h.box.entries(), 5, old)
  assert.equal(stillStands(kept(), old), true)
  assert.equal(stillStands(kept(), null), false)
  await h.box.submit({ method: 'PUT', url: '/strength/sessions/42/exercises', scope: 'strength', body: { version: 2 }, view: { activity_id: 5, cards } })
  assert.equal(stillStands(kept(), old), true) // an edit of it
  await h.box.enqueue({ method: 'DELETE', url: '/strength/sessions/42', scope: 'strength', body: { version: 2 }, view: { activity_id: 5 } })
  assert.equal(stillStands(kept(), old), false)
  await h.box.enqueue({ method: 'POST', url: '/strength/sessions', scope: 'strength', body: { client_id: 'cid-2', activity_id: 5, exercises: [1] }, view: { activity_id: 5, cards } })
  assert.equal(stillStands(kept(), old), false)
  // what the server made of it is the same session, whichever of its names the path uses
  assert.equal(stillStands(kept(), { id: 43, client_id: 'cid-2' }), true)
  assert.deepEqual([namesSession('43', { id: 43, client_id: null }), namesSession(null, { id: 43, client_id: null }), namesSession('43', null)], [true, false, false])
})

test('listeners hear the pending count per scope', async () => {
  const h = harness([offline])
  const seen = []
  h.box.subscribe((s) => seen.push(s.pending))
  await h.box.submit(create(1))
  await h.box.enqueue({ method: 'POST', url: '/strength/sessions', scope: 'strength', body: { client_id: 'cid-s1' } })
  assert.deepEqual(h.box.state().byScope, { nutrition: { pending: 1, failed: 0 }, strength: { pending: 1, failed: 0 } })
  assert.equal(seen.at(-1), 2)
})

test('retryable: network, 5xx, 429, 401, 419 and the temporary-password gate; not 422, 409, 404, other 403s', () => {
  for (const [status, code] of [[null, null], [0, null], [500, null], [503, null], [429, null], [401, null], [419, null], [403, 'password_change_required']]) {
    assert.equal(isRetryable(status, code), true, `${status} ${code}`)
  }
  for (const [status, code] of [[422, 'invalid'], [409, 'stale'], [404, null], [403, 'shared_food_readonly'], [400, null]]) {
    assert.equal(isRetryable(status, code), false, `${status} ${code}`)
  }
  assert.match(newClientId(), /^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/)
})

test('a write kept for one user is never sent or counted while another is signed in', async () => {
  let who = 1
  const sent = []
  const store = memoryStore()
  const box = createOutbox({
    store,
    send: async (e) => (sent.push(e.owner), who === 1 && sent.length === 1 ? { ok: false, status: null, code: null, retry: true } : { ok: true, status: 200, data: {} }),
    currentOwner: () => who,
    setTimer: () => 0,
    clearTimer: () => {},
  })
  assert.equal((await box.submit(create(1))).status, 'queued')
  assert.equal(box.entries()[0].owner, 1)
  who = 2
  box.refresh()
  assert.equal(box.state().pending, 0)
  assert.deepEqual(await box.flush(true), { sent: 0, failed: 0, deferred: 0 })
  who = null
  assert.deepEqual(await box.flush(true), { sent: 0, failed: 0, deferred: 0 })
  who = 1
  assert.deepEqual(await box.flush(true), { sent: 1, failed: 0, deferred: 0 })
  assert.deepEqual(sent, [1, 1])
})
