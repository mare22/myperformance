// Unit tests of the nutrition goal's arithmetic (src/lib/goal.ts), node's own test runner:
//   node --test scripts/test-goal.mjs      (from web/; Node 22.18+ strips the types itself)
// What the athlete wants to and from the stored adjustment, and the grams of a macro goal as the API rounds them.
import { test } from 'node:test'
import assert from 'node:assert/strict'
import { gramsOfShares, gramsPerKg, ownRange, readAdjustment, roundEven, startingPace } from '../src/lib/goal.ts'

const PACES = [
  { key: 'easy', kcal: 250, kg_per_week: 0.2 },
  { key: 'moderate', kcal: 500, kg_per_week: 0.5 },
  { key: 'fast', kcal: 750, kg_per_week: 0.7 },
]
const ENERGY = { protein_g: 4, carb_g: 4, fat_g: 9 }

test('an adjustment on file reads as keep, a pace either way, or an own number', () => {
  assert.deepEqual(readAdjustment(0, PACES), { kind: 'keep', pace: null })
  assert.deepEqual(readAdjustment(-500, PACES), { kind: 'lose', pace: 'moderate' })
  assert.deepEqual(readAdjustment(-750, PACES), { kind: 'lose', pace: 'fast' })
  assert.deepEqual(readAdjustment(250, PACES), { kind: 'gain', pace: 'easy' })
  assert.deepEqual(readAdjustment(-300, PACES), { kind: 'own', pace: null })
  assert.deepEqual(readAdjustment(501, PACES), { kind: 'own', pace: null })
})

test('losing starts on the moderate pace and gaining on the slowest', () => {
  assert.equal(startingPace('lose', PACES), 'moderate')
  assert.equal(startingPace('gain', PACES), 'easy')
  assert.equal(startingPace('lose', [PACES[2]]), 'fast')
  assert.equal(startingPace('gain', []), null)
})

test('an own number stays within the limits of a day and of the adjustment', () => {
  assert.deepEqual(ownRange(2367, [800, 8000], [-2000, 2000]), [800, 4367])
  assert.deepEqual(ownRange(3500, [800, 8000], [-2000, 2000]), [1500, 5500])
  assert.deepEqual(ownRange(7000, [800, 8000], [-2000, 2000]), [5000, 8000])
})

test('a tie rounds to the even gram', () => {
  assert.deepEqual([72.5, 73.5, 72.4, 72.6, 72].map(roundEven), [72, 74, 72, 73, 72])
})

test('grams per kilogram leave the rest of the goal to carbohydrate', () => {
  assert.deepEqual(gramsPerKg(1867, 72.5, 2, 1, ENERGY), { protein: 145, fat: 72, carbs: 160, over: false })
  // protein and fat alone go over the goal
  assert.deepEqual(gramsPerKg(1867, 72.5, 4, 2, ENERGY), { protein: 290, fat: 145, carbs: null, over: true })
  // missing is not zero
  assert.deepEqual(gramsPerKg(1867, null, 2, 1, ENERGY), { protein: null, fat: null, carbs: null, over: false })
  assert.deepEqual(gramsPerKg(null, 72.5, 2, null, ENERGY), { protein: 145, fat: null, carbs: null, over: false })
})

test('shares of the goal become grams', () => {
  assert.deepEqual(gramsOfShares(2400, 25, 30, 45, ENERGY), { protein: 150, fat: 80, carbs: 270, over: false })
  assert.deepEqual(gramsOfShares(2400, 0, null, 45, ENERGY), { protein: 0, fat: null, carbs: 270, over: false })
  assert.deepEqual(gramsOfShares(null, 25, 30, 45, ENERGY), { protein: null, fat: null, carbs: null, over: false })
})
