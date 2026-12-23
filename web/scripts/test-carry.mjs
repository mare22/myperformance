// Unit tests of unsaved answers handed from a Za upis card to the form that continues it
// (src/screens/wellness/carry.ts and checkin/draft.ts), node's own test runner:
//   node --test scripts/test-carry.mjs      (from web/; Node 22.18+ strips the types itself)
// What was changed arrives as an unsaved change, once; what was not touched stays as it was.
import { test } from 'node:test'
import assert from 'node:assert/strict'
import { carryCheckin, carryRating, takeCheckin, takeRating } from '../src/screens/wellness/carry.ts'
import { EMPTY, applyChanges, changesFrom, clone } from '../src/screens/wellness/checkin/draft.ts'

const DAY = '2026-11-20'
const SCALES = { sleep_quality: null, fatigue: null, soreness: null, stress: null, mood: null }
const hm = (s) => `${Math.floor(s / 3600)}:${String(Math.floor((s % 3600) / 60)).padStart(2, '0')}`
const draft = (over = {}) => ({ ...clone(EMPTY), likert: { ...SCALES }, ...over })

test('the full form gets the answers of the card as unsaved changes, and nothing else', () => {
  const card = draft({ sleep: '7:30' })
  card.likert.fatigue = 4
  card.likert.mood = 2
  carryCheckin(DAY, changesFrom(draft(), card))

  const carried = takeCheckin()
  assert.equal(carried.date, DAY)
  const form = draft()
  applyChanges(form, carried.patch, hm)
  assert.deepEqual(form, card)
  assert.equal(form.likert.stress, null)
  assert.equal(form.weight_kg, '')
  assert.deepEqual(changesFrom(draft(), form), { sleep: '7:30', fatigue: 4, mood: 2 })
})

test('fields the card did not change keep what the server has by then', () => {
  const server = draft({ resting_hr: '48', note: 'synthetic', flags: { travel: true } })
  applyChanges(server, { fatigue: 3 }, hm)
  assert.equal(server.likert.fatigue, 3)
  assert.equal(server.resting_hr, '48')
  assert.equal(server.note, 'synthetic')
  assert.deepEqual(server.flags, { travel: true })
})

test('an answer cleared in the card arrives cleared', () => {
  const server = draft({ sleep: '7:00', likert: { ...SCALES, mood: 5 } })
  const card = clone(server)
  card.sleep = ''
  card.likert.mood = null
  const form = clone(server)
  applyChanges(form, changesFrom(server, card), hm)
  assert.deepEqual(form, card)
})

test('a check-in is taken once, and a card left untouched carries nothing', () => {
  carryCheckin(DAY, { fatigue: 4 })
  assert.deepEqual(takeCheckin(), { date: DAY, patch: { fatigue: 4 } })
  assert.equal(takeCheckin(), null)

  carryCheckin(DAY, { fatigue: 4 })
  carryCheckin(DAY, changesFrom(draft(), draft()))
  assert.equal(takeCheckin(), null)
})

test('a rating waits for its own activity, is taken once, and 0 is a rating', () => {
  carryRating(12, { rpe: 0, note: 'synthetic' })
  assert.equal(takeRating(13), null)
  assert.deepEqual(takeRating(12), { rpe: 0, note: 'synthetic' })
  assert.equal(takeRating(12), null)

  carryRating(12, { rpe: 7 })
  carryRating(12, {})
  assert.equal(takeRating(12), null)
})
