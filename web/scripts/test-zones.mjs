// Unit tests of the zone editor's arithmetic (src/lib/zones.ts), node's own test runner:
//   node --test scripts/test-zones.mjs      (from web/; Node 22.18+ strips the types itself)
// A pace is read and written as m:ss, and a draft of bounds becomes a contiguous set or says why not.
import { test } from 'node:test'
import assert from 'node:assert/strict'
import { applySuggestion, boundErrors, boundValue, draftFromZones, draftValue, paceText, parsePace, resizeDraft, sameBounds, zonesFromDraft } from '../src/lib/zones.ts'

const HR = [
  { zone_index: 0, name: 'Z1', label: 'Oporavak', lo: 0, hi: 130 },
  { zone_index: 1, name: 'Z2', label: 'Aerobna', lo: 130, hi: 150 },
  { zone_index: 2, name: 'Z3', label: null, lo: 150, hi: 163 },
  { zone_index: 3, name: 'Z4', label: null, lo: 163, hi: 176 },
  { zone_index: 4, name: 'Z5', label: null, lo: 176, hi: null },
]
const PACE = [
  { zone_index: 0, name: 'P1', label: null, fast_s_per_km: 370, slow_s_per_km: null },
  { zone_index: 1, name: 'P2', label: null, fast_s_per_km: 315, slow_s_per_km: 370 },
  { zone_index: 2, name: 'P3', label: null, fast_s_per_km: 284, slow_s_per_km: 315 },
  { zone_index: 3, name: 'P4', label: null, fast_s_per_km: 262, slow_s_per_km: 284 },
  { zone_index: 4, name: 'P5', label: null, fast_s_per_km: null, slow_s_per_km: 262 },
]

test('a pace is read as m:ss or whole minutes; empty is null, anything else NaN', () => {
  assert.equal(parsePace('4:30'), 270)
  assert.equal(parsePace(' 5:05 '), 305)
  assert.equal(parsePace('12:00'), 720)
  assert.equal(parsePace('5'), 300)
  assert.equal(parsePace(''), null)
  assert.equal(parsePace('   '), null)
  assert.equal(parsePace(null), null)
  for (const bad of ['4:3', '4:60', '4:300', '4.30', '4,5', ':30', '4:', 'brzo', '-4:30', '4:30 /km', '123:00']) {
    assert.ok(Number.isNaN(parsePace(bad)), bad)
  }
})

test('seconds per km print as m:ss, rounded to the second; nothing prints as an empty field', () => {
  assert.equal(paceText(270), '4:30')
  assert.equal(paceText(305), '5:05')
  assert.equal(paceText(60), '1:00')
  assert.equal(paceText(346.2), '5:46')
  assert.equal(paceText(359.6), '6:00')
  assert.equal(paceText(null), '')
  assert.equal(paceText(undefined), '')
  assert.equal(parsePace(paceText(1799)), 1799)
})

test('a heart-rate set becomes the bounds between its zones and back, names and labels kept', () => {
  const draft = draftFromZones('hr', HR)
  assert.deepEqual(draft.bounds, ['130', '150', '163', '176'])
  assert.equal(draft.floor, 0)
  assert.deepEqual(boundErrors(draft, [1, 250]), [null, null, null, null])
  assert.deepEqual(zonesFromDraft(draft), [
    { name: 'Z1', label: 'Oporavak', lo: 0, hi: 130 },
    { name: 'Z2', label: 'Aerobna', lo: 130, hi: 150 },
    { name: 'Z3', label: null, lo: 150, hi: 163 },
    { name: 'Z4', label: null, lo: 163, hi: 176 },
    { name: 'Z5', label: null, lo: 176, hi: null },
  ])
})

test('a lowest zone that does not start at 0 keeps its start', () => {
  const draft = draftFromZones('hr', [{ lo: 95, hi: 130 }, { lo: 130, hi: 160 }, { lo: 160, hi: null }])
  assert.equal(draft.floor, 95)
  assert.equal(zonesFromDraft(draft)[0].lo, 95)
  // a bound at or under the floor is out of order
  assert.deepEqual(boundErrors({ ...draft, bounds: ['95', '160'] }, [1, 250]), ['order', null])
})

test('a pace set becomes m:ss bounds, slowest first, open at both ends', () => {
  const draft = draftFromZones('pace', PACE)
  assert.deepEqual(draft.bounds, ['6:10', '5:15', '4:44', '4:22'])
  assert.deepEqual(boundErrors(draft, [60, 1800]), [null, null, null, null])
  const zones = zonesFromDraft(draft)
  assert.deepEqual(zones.map((z) => [z.fast_s_per_km, z.slow_s_per_km]), [[370, null], [315, 370], [284, 315], [262, 284], [null, 262]])
  assert.equal(zones[0].name, 'P1')
})

test('every bound is typed, readable, in range and in order', () => {
  const hr = draftFromZones('hr', HR)
  // order is judged against the last bound that could be read, so one mistake is one error
  assert.deepEqual(boundErrors({ ...hr, bounds: ['', '15o', '300', '140'] }, [1, 250]), ['required', 'unreadable', 'range', null])
  assert.deepEqual(boundErrors({ ...hr, bounds: ['150', '', '140', '160'] }, [1, 250]), [null, 'required', 'order', null])
  assert.deepEqual(boundErrors({ ...hr, bounds: ['130', '130', '150', '160'] }, [1, 250]), [null, 'order', null, null])
  assert.deepEqual(boundErrors({ ...hr, bounds: ['130', '150.5', '150', '160'] }, [1, 250]), [null, 'unreadable', null, null])
  const pace = draftFromZones('pace', PACE)
  // a pace bound must be faster than the one before it
  assert.deepEqual(boundErrors({ ...pace, bounds: ['6:10', '6:10', '6:30', '4:22'] }, [60, 1800]), [null, 'order', 'order', null])
  assert.deepEqual(boundErrors({ ...pace, bounds: ['0:59', '31:00', '4,44', ''] }, [60, 1800]), ['range', 'range', 'unreadable', 'required'])
})

test('an empty draft has the asked number of zones and nothing typed', () => {
  const draft = draftFromZones('pace', [], 5)
  assert.deepEqual(draft.bounds, ['', '', '', ''])
  assert.equal(draft.names.length, 5)
  assert.deepEqual(boundErrors(draft, [60, 1800]), ['required', 'required', 'required', 'required'])
  assert.equal(draftFromZones('hr', [], 3).bounds.length, 2)
})

test('resizing adds or removes zones at the fast end and keeps what was typed', () => {
  const draft = draftFromZones('hr', HR)
  const three = resizeDraft(draft, 3)
  assert.deepEqual(three.bounds, ['130', '150'])
  assert.deepEqual(three.names, ['Z1', 'Z2', 'Z3'])
  assert.deepEqual(zonesFromDraft(three).map((z) => [z.lo, z.hi]), [[0, 130], [130, 150], [150, null]])
  const five = resizeDraft(three, 5)
  assert.deepEqual(five.bounds, ['130', '150', '', ''])
  assert.deepEqual(five.names, ['Z1', 'Z2', 'Z3', null, null])
  // a zone without a name leaves it to the server's default
  assert.equal('name' in zonesFromDraft({ ...five, bounds: ['130', '150', '160', '170'] })[4], false)
})

test('a suggestion replaces the bounds and keeps the labels already there', () => {
  const draft = draftFromZones('hr', HR)
  const next = applySuggestion(draft, [
    { name: 'Z1', label: null, lo: 0, hi: 146 },
    { name: 'Z2', label: null, lo: 146, hi: 155 },
    { name: 'Z3', label: null, lo: 155, hi: 163 },
    { name: 'Z4', label: null, lo: 163, hi: 172 },
    { name: 'Z5', label: null, lo: 172, hi: null },
  ])
  assert.deepEqual(next.bounds, ['146', '155', '163', '172'])
  assert.deepEqual(next.labels, ['Oporavak', 'Aerobna', null, null, null])
})

test('two drafts are the same when their bounds are, however they were typed', () => {
  const draft = draftFromZones('pace', PACE)
  assert.equal(sameBounds(draft, { ...draft, bounds: ['6:10 ', '5:15', '4:44', '4:22'] }), true)
  assert.equal(sameBounds(draft, { ...draft, bounds: ['6:11', '5:15', '4:44', '4:22'] }), false)
  assert.equal(sameBounds(draft, resizeDraft(draft, 4)), false)
  assert.equal(sameBounds({ ...draft, bounds: ['x', '', '', ''] }, { ...draft, bounds: ['x', '', '', ''] }), true)
  assert.equal(boundValue('hr', ' 150 '), 150)
  assert.ok(Number.isNaN(boundValue('hr', '1500')))
})

test('a bound stored with decimals is sent as it is stored unless its own field was retyped', () => {
  const stored = [
    { name: 'P1', label: null, fast_s_per_km: 346.2, slow_s_per_km: null },
    { name: 'P2', label: null, fast_s_per_km: 310.3, slow_s_per_km: 346.2 },
    { name: 'P3', label: null, fast_s_per_km: 284.2, slow_s_per_km: 310.3 },
    { name: 'P4', label: null, fast_s_per_km: 264.7, slow_s_per_km: 284.2 },
    { name: 'P5', label: null, fast_s_per_km: null, slow_s_per_km: 264.7 },
  ]
  const draft = draftFromZones('pace', stored)
  assert.deepEqual(draft.bounds, ['5:46', '5:10', '4:44', '4:25'])
  // untouched: exactly the stored set
  assert.deepEqual(zonesFromDraft(draft).map((z) => [z.fast_s_per_km, z.slow_s_per_km]), stored.map((z) => [z.fast_s_per_km, z.slow_s_per_km]))

  // one bound retyped: only that one changes, on both zones it separates
  const edited = { ...draft, bounds: ['5:46', '5:12', ' 4:44 ', '4:25'] }
  assert.deepEqual(zonesFromDraft(edited).map((z) => [z.fast_s_per_km, z.slow_s_per_km]), [[346.2, null], [312, 346.2], [284.2, 312], [264.7, 284.2], [null, 264.7]])
  assert.deepEqual(boundErrors(edited, [60, 1800]), [null, null, null, null])
  assert.equal(sameBounds(draft, edited), false)
  assert.equal(sameBounds(draft, { ...draft, bounds: ['5:46 ', '5:10', '4:44', '4:25'] }), true)

  // retyped to another reading, then back to the text it had: the stored number again
  assert.equal(draftValue({ ...draft, bounds: ['5:47', '5:10', '4:44', '4:25'] }, 0), 347)
  assert.equal(draftValue(draft, 0), 346.2)

  // a zone added keeps the stored bounds and has nothing behind the new one
  const more = resizeDraft(resizeDraft(draft, 3), 4)
  assert.deepEqual(more.stored, [346.2, 310.3, null])
  assert.equal(draftValue({ ...more, bounds: ['5:46', '5:10', '4:40'] }, 2), 280)
  // a suggestion brings its own numbers
  assert.deepEqual(applySuggestion(draft, [{ fast_s_per_km: 348, slow_s_per_km: null }, { fast_s_per_km: 308, slow_s_per_km: 348 }, { fast_s_per_km: null, slow_s_per_km: 308 }]).stored, [348, 308])
})
