// Unit tests of the first-run setup's own logic, node's own test runner:
//   node --test scripts/test-onboarding.mjs      (from web/; Node 22.18+ strips the types itself)
// What becomes of a credential that was never proved, what the end screen says of the coach, a
// page that comes back from the back/forward cache, and a write's answer against an older read.
import { test } from 'node:test'
import assert from 'node:assert/strict'
import { QueryClient } from '@tanstack/vue-query'
import { effectScope } from 'vue'
import { writeAnswer } from '../src/api/writeAnswer.ts'
import { onPageRestored } from '../src/lib/pageRestored.ts'
import { coachState } from '../src/screens/onboarding/steps.ts'
import { unprovedCredential } from '../src/screens/onboarding/unproved.ts'

/** The guard with a count of how often the credential was taken back. */
function guard(forget = async () => undefined) {
  let forgotten = 0
  const credential = unprovedCredential(() => {
    forgotten += 1
    return forget()
  })
  return { credential, forgotten: () => forgotten }
}

test('leaving while the test runs takes the credential back, once', () => {
  const { credential, forgotten } = guard()
  assert.equal(credential.stored(), true)
  credential.leave()
  credential.leave()
  assert.equal(forgotten(), 1)
})

test('a credential stored after the step was left is taken back and not tested', () => {
  const { credential, forgotten } = guard()
  credential.leave()
  assert.equal(forgotten(), 0)
  assert.equal(credential.left(), true)
  assert.equal(credential.stored(), false)
  assert.equal(forgotten(), 1)
})

test('leaving with nothing stored, or after the test ended, takes nothing back', () => {
  const untouched = guard()
  untouched.credential.leave()
  assert.equal(untouched.forgotten(), 0)
  const ended = guard()
  ended.credential.stored()
  ended.credential.settled()
  ended.credential.leave()
  assert.equal(ended.forgotten(), 0)
})

test('a credential that could not be taken back is no unhandled error', async () => {
  const { credential } = guard(() => Promise.reject(new Error('offline')))
  credential.stored()
  credential.leave()
  await new Promise((resolve) => setImmediate(resolve))
})

test('the coach is connected only on a credential that was proved', () => {
  const on = (ready, proved) => ({ ready, secret: { set: ready, hint: null, updated_at: null, proved } })
  assert.equal(coachState(on(true, true)), 'connected')
  assert.equal(coachState(on(true, false)), 'saved')
  assert.equal(coachState(on(false, false)), 'skipped')
})

test('a page back from the back/forward cache is told so; a loaded one, or a scope that ended, is not', () => {
  globalThis.window = new EventTarget()
  const show = (persisted) => window.dispatchEvent(Object.assign(new Event('pageshow'), { persisted }))
  let restored = 0
  const scope = effectScope()
  scope.run(() => onPageRestored(() => (restored += 1)))
  show(false)
  assert.equal(restored, 0)
  show(true)
  assert.equal(restored, 1)
  scope.stop()
  show(true)
  assert.equal(restored, 1)
  delete globalThis.window
})

test('a read that was under way before a write does not put the old state back', async () => {
  const qc = new QueryClient({ defaultOptions: { queries: { retry: false } } })
  const key = ['profile', 'nutrition-goal']
  let answer
  const read = qc.fetchQuery({ queryKey: key, queryFn: () => new Promise((resolve) => (answer = resolve)) }).catch(() => undefined)
  await writeAnswer(qc, key, { goal: 'written' })
  answer({ goal: null })
  await read
  await new Promise((resolve) => setImmediate(resolve))
  assert.deepEqual(qc.getQueryData(key), { goal: 'written' })
  qc.clear()
})
