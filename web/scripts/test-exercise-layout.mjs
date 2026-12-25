// Unit tests of the exercise card's arithmetic (src/components/ui/exerciseLayout.ts) and of its picture
// data (theme/src/muscles.json), node's own test runner:
//   node --test scripts/test-exercise-layout.mjs      (from web/; Node 22.18+ strips the types itself)
// Where the medal and the "+" stand, where Enter and the arrow keys take the focus, and that every muscle the app names has a picture.
import { test } from 'node:test'
import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { binAfter, fieldBelow, fieldIndex, medalColumn, rove, weightSign } from '../src/components/ui/exerciseLayout.ts'

const json = (path) => JSON.parse(readFileSync(new URL(path, import.meta.url), 'utf8'))

test('the "+" of an added weight comes with the first digit, never before an empty field', () => {
  assert.equal(weightSign('15', true), '+')
  assert.equal(weightSign('0', true), '+')
  assert.equal(weightSign('', true), '')
  assert.equal(weightSign(null, true), '')
  assert.equal(weightSign('15', false), '')
  assert.equal(weightSign('15', undefined), '')
})

test('the medal stands beside the weight, and beside what was counted when there is no weight', () => {
  assert.equal(medalColumn({ record: true, weight: '82.5' }), 'weight')
  assert.equal(medalColumn({ record: true, weight: null }), 'count')
  assert.equal(medalColumn({ record: false, weight: '82.5' }), null)
  assert.equal(medalColumn({ weight: '82.5' }), null)
})

test('fields are counted line by line, and Enter goes down the column until the last set', () => {
  assert.deepEqual([fieldIndex(0, 'count'), fieldIndex(0, 'weight'), fieldIndex(1, 'count'), fieldIndex(6, 'weight')], [0, 1, 2, 13])
  assert.equal(fieldBelow(0, 'count', 3), 2)
  assert.equal(fieldBelow(1, 'weight', 3), 5)
  assert.equal(fieldBelow(2, 'count', 3), null)
  assert.equal(fieldBelow(0, 'weight', 1), null)
})

test('after a set is removed the focus goes to the bin in its place, else to the last one', () => {
  assert.equal(binAfter(0, 3), 0)
  assert.equal(binAfter(2, 3), 2)
  assert.equal(binAfter(3, 3), 2)
  assert.equal(binAfter(0, 0), null)
})

test('arrow keys go round the ends and past what is disabled', () => {
  const rows = [true, true, false, true, true]
  assert.equal(rove('ArrowDown', 1, rows), 3)
  assert.equal(rove('ArrowUp', 3, rows), 1)
  assert.equal(rove('ArrowDown', 4, rows), 0)
  assert.equal(rove('ArrowUp', 0, rows), 4)
  assert.equal(rove('Home', 3, [false, true, true]), 1)
  assert.equal(rove('End', 0, [true, true, false]), 1)
  // nothing has the focus yet
  assert.equal(rove('ArrowDown', -1, rows), 0)
  assert.equal(rove('ArrowUp', -1, rows), 4)
  // another key, and nothing to stop at
  assert.equal(rove('a', 1, rows), null)
  assert.equal(rove('ArrowDown', 0, [false, false]), null)
  assert.equal(rove('ArrowDown', -1, []), null)
})

test('every muscle the app names has a picture with that muscle lit, and "none" has nothing lit', () => {
  const art = json('../../theme/src/muscles.json')
  const { none, ...muscles } = art
  for (const lang of ['en', 'sr']) assert.deepEqual(Object.keys(muscles).sort(), Object.keys(json(`../src/i18n/${lang}.json`).strength.muscles).sort())
  assert.equal(none.lit, undefined)
  for (const [name, tile] of Object.entries(art)) {
    const [, , width, height] = tile.box.split(' ').map(Number)
    assert.ok(width > 0 && width === height, `${name}: a square crop`)
    if (name !== 'none') assert.ok(tile.lit, `${name}: lit`)
    // path data and nothing else: no markup, no colour, no address
    for (const kind of Object.keys(tile).filter((key) => key !== 'box')) assert.match(tile[kind], /^M[0-9a-zA-Z .,-]+$/, `${name}.${kind}`)
  }
})
