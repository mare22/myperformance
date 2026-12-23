// Unit tests of the time-zone helpers behind Podešavanja (src/lib/timezone.ts), node's own runner:
//   node --test scripts/test-timezone.mjs      (from web/; Node 22.18+ strips the types itself)
// The list, the search and the labels are the browser's Intl, which Node has as well.
import { test } from 'node:test'
import assert from 'node:assert/strict'
import { deviceZone, isZone, sameZone, searchZones, zoneArea, zoneCity, zoneClock, zoneList, zoneOffset } from '../src/lib/timezone.ts'

const ZONES = ['America/Argentina/Buenos_Aires', 'America/New_York', 'America/North_Dakota/New_Salem', 'Asia/Tokyo', 'Europe/Belgrade', 'Europe/Berlin', 'Pacific/Auckland', 'UTC']

test('the list is sorted, has no doubles, and always holds UTC and a zone the account already has', () => {
  const list = zoneList(['Asia/Calcutta', null, undefined, 'Not/A_Zone', 'Europe/Belgrade'])
  assert.ok(list.includes('UTC'))
  assert.ok(list.includes('Europe/Belgrade'))
  assert.ok(list.includes('Asia/Calcutta'), 'an older spelling the account holds is offered, not lost')
  assert.ok(!list.includes('Not/A_Zone'))
  assert.equal(new Set(list).size, list.length)
  assert.deepEqual(list, [...list].sort((a, b) => a.localeCompare(b, 'en')))
  assert.ok(list.length > 300, 'the engine gave its zones')
})

test('a zone is one this engine can compute with', () => {
  assert.equal(isZone('Europe/Belgrade'), true)
  assert.equal(isZone('Asia/Calcutta'), true)
  assert.equal(isZone('Mars/Olympus'), false)
  assert.equal(isZone(''), false)
  assert.equal(typeof deviceZone(), 'string')
})

test('two spellings of one zone are the same zone, two zones with the same clock are not', () => {
  assert.equal(sameZone('Asia/Calcutta', 'Asia/Kolkata'), true)
  assert.equal(sameZone('Europe/Kiev', 'Europe/Kyiv'), true)
  assert.equal(sameZone('Europe/Belgrade', 'Europe/Belgrade'), true)
  assert.equal(sameZone('Europe/Belgrade', 'Europe/Berlin'), false)
  assert.equal(sameZone('Europe/Belgrade', 'Mars/Olympus'), false)
})

test('a name is shown as its city and its area', () => {
  assert.equal(zoneCity('America/New_York'), 'New York')
  assert.equal(zoneArea('America/New_York'), 'America')
  assert.equal(zoneCity('America/Argentina/Buenos_Aires'), 'Buenos Aires')
  assert.equal(zoneArea('America/Argentina/Buenos_Aires'), 'America / Argentina')
  assert.equal(zoneCity('UTC'), 'UTC')
  assert.equal(zoneArea('UTC'), '')
})

test('the offset and the clock are the zone\'s own at that moment, summer and winter', () => {
  const winter = new Date('2026-01-15T12:00:00Z')
  const summer = new Date('2026-07-15T12:00:00Z')
  assert.equal(zoneOffset('Europe/Belgrade', winter, 'en-GB'), 'GMT+1')
  assert.equal(zoneOffset('Europe/Belgrade', summer, 'en-GB'), 'GMT+2')
  assert.match(zoneOffset('UTC', winter, 'en-GB'), /^(UTC|GMT)(\+0)?$/) // engines differ on how they write zero
  assert.equal(zoneClock('Europe/Belgrade', winter, 'en-GB'), '13:00')
  assert.equal(zoneClock('America/New_York', summer, 'sr-Latn-RS'), '08:00')
  assert.equal(zoneClock('Asia/Kolkata', winter, 'en-GB'), '17:30')
  assert.equal(zoneOffset('Mars/Olympus', winter, 'en-GB'), '')
  assert.equal(zoneClock('Mars/Olympus', winter, 'en-GB'), '')
})

test('the search folds case, accents and the name\'s punctuation, and wants every word', () => {
  assert.deepEqual(searchZones(ZONES, 'new york'), ['America/New_York'])
  assert.deepEqual(searchZones(ZONES, 'NEW_YORK'), ['America/New_York'])
  assert.deepEqual(searchZones(ZONES, 'Tōkyō'), ['Asia/Tokyo'])
  assert.deepEqual(searchZones(ZONES, 'america salem'), ['America/North_Dakota/New_Salem'])
  assert.deepEqual(searchZones(ZONES, 'europe/be'), ['Europe/Belgrade', 'Europe/Berlin'])
  assert.deepEqual(searchZones(ZONES, 'utc'), ['UTC'])
  assert.deepEqual(searchZones(ZONES, 'atlantis'), [])
  assert.deepEqual(searchZones(ZONES, '   '), [])
})

test('a city that starts with the query comes before a name that merely contains it', () => {
  assert.deepEqual(searchZones(ZONES, 'be'), ['Europe/Belgrade', 'Europe/Berlin'])
  // "new": two cities start with it; "auckland" holds no "new" at all
  assert.deepEqual(searchZones(ZONES, 'new'), ['America/New_York', 'America/North_Dakota/New_Salem'])
  // "a": no city starts with it here except Auckland; the areas come after
  assert.equal(searchZones(ZONES, 'a')[0], 'Pacific/Auckland')
  assert.equal(searchZones(ZONES, 'a', 3).length, 3)
})

test('against the engine\'s whole list the usual cities are found first', () => {
  const all = zoneList()
  assert.equal(searchZones(all, 'belg')[0], 'Europe/Belgrade')
  assert.equal(searchZones(all, 'new y')[0], 'America/New_York')
  assert.equal(searchZones(all, 'tokyo')[0], 'Asia/Tokyo')
  assert.ok(searchZones(all, 'a').length <= 8)
})
