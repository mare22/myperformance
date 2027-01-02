// Unit tests of the diary's copy sheet words and days (src/screens/nutrition/diary/copy.ts), with
// node's own test runner and the real catalogues:
//   node --test scripts/test-copy.mjs        (from web/; Node 22.18+ strips the types itself)
// The button is the only place that says where a copy goes ("Copy to dinner · tomorrow"), so a
// wrong case ending, a missing count or a day off by one is a copy into the wrong meal.
import { test } from 'node:test'
import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { copyButtonLabel, copyDays, copyWhere, relativeDay, shiftDay } from '../src/screens/nutrition/diary/copy.ts'

const catalogue = (language) => JSON.parse(readFileSync(new URL(`../src/i18n/${language}.json`, import.meta.url), 'utf8'))

/** vue-i18n's named interpolation, enough for these messages (none of them is plural) */
function translator(language) {
  const messages = catalogue(language)
  return (key, named = {}) => {
    const message = key.split('.').reduce((node, part) => node?.[part], messages)
    assert.equal(typeof message, 'string', `${language}: ${key} is a message`)
    return message.replace(/\{(\w+)\}/g, (_, name) => String(named[name]))
  }
}
const intl = { sr: 'sr-Latn-RS', en: 'en-GB' }
const formatter = (language) => (iso) => new Intl.DateTimeFormat(intl[language], { weekday: 'short', day: 'numeric', month: 'short' }).format(new Date(`${iso}T12:00:00`))

const TODAY = '2027-01-02'

test('days move by the calendar, across months and years', () => {
  assert.equal(shiftDay(TODAY, 1), '2027-01-03')
  assert.equal(shiftDay(TODAY, -2), '2026-12-31')
  assert.equal(shiftDay('2028-02-28', 1), '2028-02-29')
  assert.equal(shiftDay('2026-03-29', 1), '2026-03-30')
})

test('yesterday, today and tomorrow are words, the rest are dates', () => {
  assert.equal(relativeDay(TODAY, TODAY), 'today')
  assert.equal(relativeDay('2027-01-01', TODAY), 'yesterday')
  assert.equal(relativeDay('2027-01-03', TODAY), 'tomorrow')
  assert.equal(relativeDay('2027-01-04', TODAY), null)
})

test('the strip is three weeks around the user\'s today, and keeps a day picked outside them', () => {
  const days = copyDays(TODAY)
  assert.equal(days.length, 21)
  assert.equal(days[10], TODAY)
  assert.equal(days[0], '2026-12-23')
  assert.equal(days[20], '2027-01-12')
  assert.deepEqual(copyDays(TODAY, '2027-01-05'), days)
  const far = copyDays(TODAY, '2027-03-01')
  assert.equal(far.length, 22)
  assert.equal(far.at(-1), '2027-03-01')
  assert.equal(copyDays(TODAY, '2026-11-01')[0], '2026-11-01')
})

test('the button says where the copy goes, in Serbian', () => {
  const t = translator('sr')
  const f = formatter('sr')
  assert.equal(copyButtonLabel({ chosen: 1, total: 1, slot: 'dinner', date: '2027-01-03', today: TODAY }, t, f), 'Kopiraj u večeru · sutra')
  assert.equal(copyButtonLabel({ chosen: 3, total: 3, slot: 'breakfast', date: TODAY, today: TODAY }, t, f), 'Kopiraj u doručak · danas')
  assert.equal(copyButtonLabel({ chosen: 2, total: 3, slot: 'lunch', date: '2027-01-04', today: TODAY }, t, f), 'Kopiraj 2 u ručak · pon 4. jan')
  assert.equal(copyButtonLabel({ chosen: 1, total: 1, slot: 'snack', date: '2027-01-01', today: TODAY }, t, f), 'Kopiraj u užinu · juče')
  assert.equal(copyButtonLabel({ chosen: 0, total: 3, slot: 'lunch', date: TODAY, today: TODAY }, t, f), 'Ništa nije izabrano')
  assert.equal(copyButtonLabel({ chosen: 1, total: 1, slot: null, date: TODAY, today: TODAY }, t, f), 'Izaberi obrok')
})

test('the button says where the copy goes, in English', () => {
  const t = translator('en')
  const f = formatter('en')
  assert.equal(copyButtonLabel({ chosen: 1, total: 1, slot: 'dinner', date: '2027-01-03', today: TODAY }, t, f), 'Copy to dinner · tomorrow')
  assert.equal(copyButtonLabel({ chosen: 2, total: 3, slot: 'lunch', date: '2027-01-04', today: TODAY }, t, f), 'Copy 2 to lunch · Mon 4 Jan')
  assert.equal(copyWhere('breakfast', '2027-01-01', TODAY, t, f), 'breakfast · yesterday')
})

test('the toast says where it went with the same words', () => {
  const t = translator('sr')
  assert.equal(t('nutrition.diary.toast.copiedTo', { where: copyWhere('dinner', '2027-01-03', TODAY, t, formatter('sr')) }), 'Kopirano u večeru · sutra')
})
