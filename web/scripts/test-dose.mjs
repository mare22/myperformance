// Unit tests of reading a plan's dose (src/lib/dose.ts), node's own test runner:
//   node --test scripts/test-dose.mjs      (from web/; Node 22.18+ strips the types itself)
// The coach's proposal card prints a session's dose the way the plan screens do, so it reads the
// dose text the payload carries into the same numbers: the plan file's grammar and nothing more,
// whole metres and seconds, a ceiling without a floor, and null for anything it would not accept.
import { test } from 'node:test'
import assert from 'node:assert/strict'
import { parseDose } from '../src/lib/dose.ts'

const parts = (over) => ({ distance_min_m: null, distance_max_m: null, duration_min_s: null, duration_max_s: null, is_ceiling: false, ...over })

test('a distance is a fixed dose in whole metres', () => {
  assert.deepEqual(parseDose('8km'), parts({ dose_text: '8km', distance_min_m: 8000, distance_max_m: 8000 }))
  assert.deepEqual(parseDose('9.5km'), parts({ dose_text: '9.5km', distance_min_m: 9500, distance_max_m: 9500 }))
  // 21.1 * 1000 is 21100.000000000004 in floating point
  assert.deepEqual(parseDose('21.1km'), parts({ dose_text: '21.1km', distance_min_m: 21100, distance_max_m: 21100 }))
  assert.deepEqual(parseDose('400m'), parts({ dose_text: '400m', distance_min_m: 400, distance_max_m: 400 }))
})

test('a band, a ceiling and a time read as the plan file reads them', () => {
  assert.deepEqual(parseDose('6-8km'), parts({ dose_text: '6-8km', distance_min_m: 6000, distance_max_m: 8000 }))
  assert.deepEqual(parseDose('6–8 km'), parts({ dose_text: '6–8 km', distance_min_m: 6000, distance_max_m: 8000 }))
  assert.deepEqual(parseDose('<=8km'), parts({ dose_text: '<=8km', distance_max_m: 8000, is_ceiling: true }))
  assert.deepEqual(parseDose('≤ 6km'), parts({ dose_text: '≤ 6km', distance_max_m: 6000, is_ceiling: true }))
  assert.deepEqual(parseDose('60-90min'), parts({ dose_text: '60-90min', duration_min_s: 3600, duration_max_s: 5400 }))
  assert.deepEqual(parseDose('1.5h'), parts({ dose_text: '1.5h', duration_min_s: 5400, duration_max_s: 5400 }))
  assert.deepEqual(parseDose(' 45 MIN '), parts({ dose_text: '45 MIN', duration_min_s: 2700, duration_max_s: 2700 }))
})

test('nothing, a dash or a shape the plan file does not know is null (shown as written)', () => {
  for (const text of [null, undefined, '', '  ', '-', '—', '9,5km', '8', 'km', '8 miles', 'easy 8km', '8km easy', '>=8km', '8-km'])
    assert.equal(parseDose(text), null, String(text))
})
