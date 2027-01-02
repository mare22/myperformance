// Unit tests of a diary row whose Copy and Delete slide in on a swipe (src/lib/swipe.ts), with
// node's own test runner:
//   node --test scripts/test-swipe.mjs        (from web/; Node 22.18+ strips the types itself)
// The gesture is felt, not seen: a row that opens on a scroll, a swipe that also changes the day,
// or a slow drag that snaps shut are bugs no typecheck or screenshot shows.
import { test } from 'node:test'
import assert from 'node:assert/strict'
import { axisOf, dayMayTake, FLICK, OPEN_AT, rubber, settle, SLOP } from '../src/lib/swipe.ts'

test('a drag has no direction inside the slop, and is sideways only when mostly sideways', () => {
  assert.equal(axisOf(SLOP, 0), null)
  assert.equal(axisOf(-3, 4), null)
  assert.equal(axisOf(-20, 4), 'x')
  assert.equal(axisOf(20, -10), 'x')
  // a diagonal is the page's scroll: vertical scrolling is never trapped by a row
  assert.equal(axisOf(-12, 11), 'y')
  assert.equal(axisOf(2, 30), 'y')
})

test('the actions follow the finger between closed and open, and at a third past either end', () => {
  assert.equal(rubber(-40, 152), -40)
  assert.equal(rubber(0, 152), 0)
  assert.equal(rubber(30, 152), 10)
  assert.equal(rubber(-152, 152), -152)
  assert.equal(rubber(-182, 152), -162)
  assert.equal(rubber(-106, 76), -86)
})

test('released, it opens past the threshold or on a left flick, and shuts otherwise', () => {
  assert.equal(settle(-(OPEN_AT + 1), 0, 152), 'open')
  assert.equal(settle(-(OPEN_AT - 1), 0, 152), 'closed')
  // a narrow row (only Delete, 76 px) opens at 40 % of it
  assert.equal(settle(-31, 0, 76), 'open')
  assert.equal(settle(-29, 0, 76), 'closed')
  // a flick decides by its direction, however short the drag
  assert.equal(settle(-10, -(FLICK + 0.1), 152), 'open')
  assert.equal(settle(-140, FLICK + 0.1, 152), 'closed')
  // a swipe to the right on a closed row never opens it
  assert.equal(settle(20, 0.2, 152), 'closed')
})

test('the day keeps its swipe, except a left swipe on a row and any gesture that closed a row', () => {
  assert.equal(dayMayTake(null, -100), true)
  assert.equal(dayMayTake({ onRow: false, hadOpen: false }, -100), true)
  assert.equal(dayMayTake({ onRow: false, hadOpen: false }, 100), true)
  // a right swipe on a closed row is still the previous day
  assert.equal(dayMayTake({ onRow: true, hadOpen: false }, 100), true)
  // a left swipe on a row opens the row, and the day stays
  assert.equal(dayMayTake({ onRow: true, hadOpen: false }, -100), false)
  // with a row open, the gesture closes it and does nothing else
  assert.equal(dayMayTake({ onRow: true, hadOpen: true }, 100), false)
  assert.equal(dayMayTake({ onRow: false, hadOpen: true }, -100), false)
})
