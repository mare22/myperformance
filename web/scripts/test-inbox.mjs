// Unit tests of Za upis opening by itself (src/lib/inbox.ts autoOpenVeto), node's own test runner:
//   node --test scripts/test-inbox.mjs      (from web/; Node 22.18+ strips the types itself)
// The rule: open only for something new to this device, never over the
// check-in form, a field being typed in or another dialog, and not within ten minutes of a close.
import { test } from 'node:test'
import assert from 'node:assert/strict'
import { COOLDOWN_MS, autoOpenVeto, quietRoute } from '../src/lib/inbox.ts'

const NOW = Date.parse('2026-11-20T07:30:00Z')
const run = { key: 'activity/12', kind: 'activity' }
const morning = { key: 'checkin/2026-11-20', kind: 'checkin' }
const fresh = { seen: {}, closedAt: null }
const base = { now: NOW, path: '/', typing: false, dialog: false, off: false }

test('something new to this device opens it', () => {
  assert.equal(autoOpenVeto({ ...base, items: [run], device: fresh }), null)
  assert.equal(autoOpenVeto({ ...base, items: [morning], device: fresh }), null)
})

test('nothing waiting, or everything already shown here: shut', () => {
  assert.equal(autoOpenVeto({ ...base, items: [], device: fresh }), 'nothing waiting')
  const seen = { seen: { 'activity/12': '2026-11-20T06:00:00Z' }, closedAt: null }
  assert.equal(autoOpenVeto({ ...base, items: [run], device: seen }), 'all shown here before')
  // one new item among seen ones is enough
  assert.equal(autoOpenVeto({ ...base, items: [run, morning], device: seen }), null)
})

test('never over the check-in form, typing, another dialog, or a device that turned it off', () => {
  assert.equal(autoOpenVeto({ ...base, items: [morning], device: fresh, path: '/checkin' }), 'route has its own form')
  assert.equal(autoOpenVeto({ ...base, items: [run], device: fresh, typing: true }), 'typing')
  assert.equal(autoOpenVeto({ ...base, items: [run], device: fresh, dialog: true }), 'another dialog is open')
  assert.equal(autoOpenVeto({ ...base, items: [run], device: fresh, off: true }), 'off on this device')
})

test("a form of Telo is a route with its own form; its pages that only show are not", () => {
  for (const path of ['/checkin', '/checkin?date=2026-11-19', '/telo/novo', '/telo/novo/povreda', '/telo/novo/beleska', '/telo/12/zapis', '/telo/12/zapis?log=4', '/telo/12/izmena', '/telo/jutro']) {
    assert.equal(quietRoute(path), true, path)
    assert.equal(autoOpenVeto({ ...base, items: [run], device: fresh, path }), 'route has its own form', path)
  }
  for (const path of ['/', '/telo', '/telo/12', '/telo/proslo', '/trening/12']) assert.equal(quietRoute(path), false, path)
})

test('closed a moment ago: shut until the cooldown has passed', () => {
  const closed = (ms) => ({ seen: {}, closedAt: new Date(NOW - ms).toISOString() })
  assert.equal(autoOpenVeto({ ...base, items: [run], device: closed(60_000) }), 'closed a moment ago')
  assert.equal(autoOpenVeto({ ...base, items: [run], device: closed(COOLDOWN_MS) }), null)
})
