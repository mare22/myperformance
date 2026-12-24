// Unit tests of the strength parts' layout arithmetic (src/components/ui/strengthLayout.ts), node's own test runner:
//   node --test scripts/test-strength-layout.mjs      (from web/; Node 22.18+ strips the types itself)
// How many set tiles go in a row, when their type steps down, how tall a set's bar is and how a small trend line is scaled.
import { test } from 'node:test'
import assert from 'node:assert/strict'
import { setBars, tileColumns, tilesTight, trendRange } from '../src/components/ui/strengthLayout.ts'

test('set tiles: at most five in a row and the rows evened out', () => {
  const columns = [1, 2, 3, 4, 5, 6, 7, 8, 9, 10, 11, 12, 15, 16].map((count) => [count, tileColumns(count)])
  assert.deepEqual(columns, [[1, 1], [2, 2], [3, 3], [4, 4], [5, 5], [6, 3], [7, 4], [8, 4], [9, 5], [10, 5], [11, 4], [12, 4], [15, 5], [16, 4]])
  assert.equal(tileColumns(0), 1)
  assert.equal(tileColumns(Number.NaN), 1)
})

test('set tiles: a long number steps the type down only where the tiles are narrow', () => {
  assert.equal(tilesTight(['120', '130', '142,5', '142,5'], 4), true)
  assert.equal(tilesTight(['102,5', '112,5', '122,5', '132,5', '142,5'], 5), true)
  assert.equal(tilesTight(['87,5', '85', '80', '75', '70'], 5), false)
  assert.equal(tilesTight(['142,5', '140', '130'], 3), false)
  assert.equal(tilesTight([null, undefined, '60'], 4), false)
})

test('set bars: taller is heavier, the heaviest of the session is marked, a floor keeps light sets visible', () => {
  assert.deepEqual(setBars([120, 130, 140]), [
    { progress: 0.68, top: false },
    { progress: 0.84, top: false },
    { progress: 1, top: true },
  ])
  // every set at the session's heaviest is marked
  assert.deepEqual(setBars([110, 110, 110]).map((bar) => bar.top), [true, true, true])
  // against the best of every session on screen the bars of a lighter day stay lower
  assert.deepEqual(setBars([110, 110, 110], 142.5).map((bar) => bar.progress), [0.49, 0.49, 0.49])
  // at 55 % of the reference or under a bar is the shortest, never below it
  assert.deepEqual(setBars([40, 60, 100]).map((bar) => bar.progress), [0, 0.11, 1])
})

test('set bars: a set without a value is the shortest bar and never the heaviest; a reference under the own best is ignored', () => {
  assert.deepEqual(setBars([null, 60, undefined]), [
    { progress: 0, top: false },
    { progress: 1, top: true },
    { progress: 0, top: false },
  ])
  assert.deepEqual(setBars([]), [])
  assert.deepEqual(setBars([null, null]), [{ progress: 0, top: false }, { progress: 0, top: false }])
  assert.deepEqual(setBars([0, 0]), [{ progress: 0, top: false }, { progress: 0, top: false }])
  assert.deepEqual(setBars([100, 120], 90).map((bar) => bar.progress), [0.63, 1])
})

test('trend line: a level series keeps a range of a fifth of its size, a real change keeps its own', () => {
  assert.deepEqual(trendRange([98, 100, 99, 100]), { lo: 89, hi: 109 })
  assert.deepEqual(trendRange([100, 110, 125]), { lo: 100, hi: 125 })
  assert.deepEqual(trendRange([60]), { lo: 54, hi: 66 })
  assert.deepEqual(trendRange([100, 100], 0.5), { lo: 75, hi: 125 })
})

test('trend line: nothing to draw and all zeros still give a range that can be divided by', () => {
  assert.deepEqual(trendRange([]), { lo: 0, hi: 1 })
  assert.deepEqual(trendRange([0, 0]), { lo: 0, hi: 1 })
})
