// Unit tests of the heart-rate zones form's arithmetic (src/lib/hrZones.ts), node's own test runner:
//   node --test scripts/test-hr-zones.mjs      (from web/; Node 22.18+ strips the types itself)
// Zones follow a maximum heart rate by the shares the API sends, or are typed as the last beat of
// each zone; on the wire the upper bound is exclusive. Then what the form starts from, how it
// follows a profile that changes under it, and what its switch does.
import { test } from 'node:test'
import assert from 'node:assert/strict'
import { barShares, beats, endErrors, endsOf, followProfile, openHrForm, sameBounds, turnSwitch, within, zonesFromEnds, zonesFromMax } from '../src/lib/hrZones.ts'

// what GET /api/v1/profile/training sends as zones.hr.scheme.shares
const SHARES = [0.59, 0.78, 0.87, 0.97]
const starts = (zones) => zones.map((z) => z.lo)
const set = (...lo) => lo.map((from, i) => ({ lo: from, hi: lo[i + 1] ?? null }))

test('beats are a whole number; empty is null, anything else NaN', () => {
  assert.equal(beats('186'), 186)
  assert.equal(beats(' 99 '), 99)
  assert.equal(beats('0'), 0)
  assert.equal(beats(''), null)
  assert.equal(beats('   '), null)
  assert.equal(beats(null), null)
  for (const bad of ['18,5', '18.5', '-5', '1e2', 'sto', '18 6', '12345']) assert.ok(Number.isNaN(beats(bad)), bad)
})

test('a value is within a range at its edges, and never when empty or unreadable', () => {
  assert.equal(within(100, [100, 250]), true)
  assert.equal(within(250, [100, 250]), true)
  assert.equal(within(99, [100, 250]), false)
  assert.equal(within(251, [100, 250]), false)
  assert.equal(within(null, [100, 250]), false)
  assert.equal(within(Number.NaN, [100, 250]), false)
})

test('a maximum gives five contiguous zones that start where the server puts them', () => {
  assert.deepEqual(zonesFromMax(185, SHARES), set(0, 109, 144, 161, 179))
  assert.deepEqual(starts(zonesFromMax(198, SHARES)), [0, 117, 154, 172, 192])
  // the numbers the API's own test pins, halves included (88.5, 130.5, 136.5 and 145.5 beats round up)
  assert.deepEqual(starts(zonesFromMax(100, SHARES)), [0, 59, 78, 87, 97])
  assert.deepEqual(starts(zonesFromMax(150, SHARES)), [0, 89, 117, 131, 146])
  assert.deepEqual(starts(zonesFromMax(175, SHARES)), [0, 103, 137, 152, 170])
  assert.deepEqual(starts(zonesFromMax(250, SHARES)), [0, 148, 195, 218, 243])
  // every maximum the profile takes gives zones that rise, each at least a beat wide
  for (let max = 100; max <= 250; max++) {
    const zones = zonesFromMax(max, SHARES)
    assert.equal(zones.length, 5)
    assert.equal(zones[4].hi, null)
    zones.slice(0, 4).forEach((z, i) => {
      assert.ok(z.hi > z.lo, `max ${max} zone ${i + 1}`)
      assert.equal(z.hi, zones[i + 1].lo)
    })
    assert.ok(zones[4].lo < max, `max ${max}: the top zone starts under the maximum`)
  }
})

test('the screen edits the last beat of a zone: one under the exclusive bound, and back', () => {
  const zones = zonesFromMax(185, SHARES)
  assert.deepEqual(endsOf(zones), ['108', '143', '160', '178'])
  assert.deepEqual(zonesFromEnds(endsOf(zones), 0), zones)
  assert.deepEqual(zonesFromEnds(['109', '144', '161', '179'], 0), set(0, 110, 145, 162, 180))
  // a set of three keeps its count, and a lowest zone that does not start at 0 its floor
  assert.deepEqual(endsOf(set(90, 140, 165)), ['139', '164'])
  assert.deepEqual(zonesFromEnds(['139', '164'], 90), set(90, 140, 165))
  assert.deepEqual(endsOf([]), [])
})

test('typed last beats must be there, whole numbers in range, each above the one before', () => {
  const range = [0, 250]
  assert.deepEqual(endErrors(['109', '144', '161', '179'], 0, range), [null, null, null, null])
  // a zone that ends at or under the previous one
  assert.deepEqual(endErrors(['109', '100', '161', '179'], 0, range), [null, 'order', null, null])
  assert.deepEqual(endErrors(['109', '109', '161', '179'], 0, range), [null, 'order', null, null])
  // a field not typed yet is "empty", an unreadable or out-of-range one "range"; the beat after either is not judged against it
  assert.deepEqual(endErrors(['', '144', 'x', '179'], 0, range), ['empty', null, 'range', null])
  assert.deepEqual(endErrors(['120', ' ', '', ''], 0, range), [null, 'empty', 'empty', 'empty'])
  assert.deepEqual(endErrors(['109', '144', '161', '250'], 0, range), [null, null, null, 'range'])
  assert.deepEqual(endErrors(['109', '144', '161', '249'], 0, range), [null, null, null, null])
  assert.deepEqual(endErrors(['0', '1', '2', '3'], 0, range), [null, null, null, null])
  // the lowest zone must hold at least the beat it starts at
  assert.deepEqual(endErrors(['89', '164'], 90, range), ['range', null])
  assert.deepEqual(endErrors(['90', '164'], 90, range), [null, null])
})

test('two sets are the same when every bound is, whatever their names', () => {
  const a = zonesFromMax(185, SHARES)
  assert.equal(sameBounds(a, a.map((z, i) => ({ ...z, name: `Z${i + 1}`, label: 'x' }))), true)
  assert.equal(sameBounds(a, zonesFromMax(186, SHARES)), false)
  assert.equal(sameBounds(a, a.slice(0, 4)), false)
  assert.equal(sameBounds([], []), true)
  assert.equal(sameBounds(a, set(0, 109, 144, 161, 180)), false)
})

test('the bar draws zones by their span, the lowest at a fixed width and the top one up to the maximum', () => {
  const close = (a, b) => assert.ok(Math.abs(a - b) < 1e-9, `${a} vs ${b}`)
  const shares = barShares(zonesFromMax(185, SHARES), 185)
  // 26 + 35 + 17 + 18 + 8 beats (185 - 179 is under the least the top zone gets)
  const total = 26 + 35 + 17 + 18 + 8
  ;[26, 35, 17, 18, 8].forEach((width, i) => close(shares[i], width / total))
  close(shares.reduce((a, b) => a + b, 0), 1)
  // a top zone with more room than the least
  close(barShares(set(0, 100, 150), 190)[2], 40 / (26 + 50 + 40))
  // no maximum known: the top zone still shows
  close(barShares(set(0, 100, 150), null)[2], 8 / (26 + 50 + 8))
  // nothing to draw: equal parts
  assert.deepEqual(barShares(null, 185), [0.2, 0.2, 0.2, 0.2, 0.2])
  assert.deepEqual(barShares(null, null, 3), [1 / 3, 1 / 3, 1 / 3])
})

// what the form reads of GET /api/v1/profile/training
const profile = ({ max = null, estimate = null, zones = [] } = {}) => ({
  anchors: { max_hr: max },
  max_hr_estimate: estimate === null ? null : { bpm: estimate },
  zones: { hr: { zones, scheme: { shares: SHARES } } },
  limits: { max_hr: [100, 250], zone_count: [3, 5] },
})
const byHand = set(0, 130, 150, 163, 176)

test('the form opens on the maximum on file, with the switch on only for a set that maximum does not give', () => {
  const of186 = zonesFromMax(186, SHARES)
  assert.deepEqual(openHrForm(profile({ max: 186, zones: of186 })), { max: '186', lent: false, manual: false, ends: null, own: false })
  assert.deepEqual(openHrForm(profile({ max: 186, zones: byHand })), { max: '186', lent: false, manual: true, ends: ['129', '149', '162', '175'], own: true })
  assert.equal(openHrForm(profile({ max: 186 })).manual, false)
  // the estimate only where there is neither a maximum nor a set
  assert.equal(openHrForm(profile({ estimate: 186 })).max, '186')
  assert.equal(openHrForm(profile({ estimate: 186, zones: byHand })).max, '')
  assert.equal(openHrForm(profile({ estimate: 186, max: 190 })).max, '190')
  assert.equal(openHrForm(profile()).max, '')
})

test('a set with more zones than a save takes is not offered for editing', () => {
  const seven = profile({ max: 186, zones: set(0, 100, 120, 140, 150, 160, 170) })
  const form = openHrForm(seven)
  assert.equal(form.manual, false)
  assert.equal(turnSwitch(form, true, seven).ends.length, 4)
  const noMax = { ...seven, anchors: { max_hr: null } }
  assert.deepEqual(turnSwitch(openHrForm(noMax), true, noMax).ends, ['', '', '', ''])
})

test('a new maximum on file before its zones leaves the switch off, so the zones can still be saved', () => {
  const before = profile({ max: 186, zones: zonesFromMax(186, SHARES) })
  // the first of the two writes went through: the new maximum, the old zones
  const between = profile({ max: 192, zones: zonesFromMax(186, SHARES) })
  const after = profile({ max: 192, zones: zonesFromMax(192, SHARES) })
  const typed = { ...openHrForm(before), max: '192' }

  const half = followProfile(typed, openHrForm(before), between)
  assert.deepEqual(half, { ...typed, manual: false, ends: null })
  // read again, and after the zones went through as well
  assert.deepEqual(followProfile(half, openHrForm(between), profile({ max: 192, zones: zonesFromMax(186, SHARES) })), half)
  assert.deepEqual(followProfile(half, openHrForm(between), after), half)

  // a 409 with another maximum: the typed one stays, with its zones
  const elsewhere = profile({ max: 188, zones: zonesFromMax(186, SHARES) })
  assert.deepEqual(followProfile(typed, openHrForm(before), elsewhere), typed)
})

test('an untouched form follows the profile, and so does the switch once the maximum was cleared', () => {
  const before = profile({ max: 186, zones: zonesFromMax(186, SHARES) })
  const other = profile({ max: 190, zones: byHand })
  assert.deepEqual(followProfile(openHrForm(before), openHrForm(before), other), openHrForm(other))
  // no maximum left to compute from: the zones on file are the ones to show
  const cleared = profile({ zones: zonesFromMax(186, SHARES) })
  const form = followProfile({ ...openHrForm(before), max: '' }, openHrForm(before), cleared)
  assert.equal(form.max, '')
  assert.equal(form.manual, true)
  // ends typed by hand stay
  const typed = { ...openHrForm(other), ends: ['131', '149', '162', '175'] }
  assert.deepEqual(followProfile(typed, openHrForm(other), profile({ max: 190, zones: set(0, 120, 140, 160, 180) })), typed)
})

test('the switch lends the estimate while it is off and takes it back, unless it was typed over', () => {
  const p = profile({ estimate: 186, zones: byHand })
  const opened = openHrForm(p)
  const off = turnSwitch(opened, false, p)
  assert.equal(off.max, '186')
  assert.equal(off.lent, true)
  assert.deepEqual(turnSwitch(off, true, p), opened)
  // typed: the form clears `lent`, and the number stays
  assert.equal(turnSwitch({ ...off, max: '188', lent: false }, true, p).max, '188')
  // a maximum that reached the profile meanwhile replaces the estimate
  assert.equal(followProfile(off, opened, profile({ max: 190, zones: byHand })).max, '190')
  // the estimate an account without zones starts on is not the switch's: it stays, marked, and a save writes it
  const fresh = profile({ estimate: 186 })
  const on = turnSwitch(openHrForm(fresh), true, fresh)
  assert.equal(on.max, '186')
  assert.deepEqual(on.ends, endsOf(zonesFromMax(186, SHARES)))
})

test('the switch brings back typed ends, and otherwise starts from the zones on screen', () => {
  const p = profile({ max: 186, zones: zonesFromMax(186, SHARES) })
  const on = turnSwitch({ ...openHrForm(p), max: '192' }, true, p)
  assert.deepEqual(on.ends, endsOf(zonesFromMax(192, SHARES)))
  const typed = { ...on, ends: ['115', '149', '166', '185'], own: true }
  assert.deepEqual(turnSwitch(turnSwitch(typed, false, p), true, p), typed)
  assert.equal(turnSwitch(typed, true, p), typed)
})
