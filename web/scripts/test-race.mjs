// Unit tests of the race form's logic (src/lib/race.ts), node's own test runner:
//   node --test scripts/test-race.mjs      (from web/; Node 22.18+ strips the types itself)
// A goal time reads as h:mm:ss or m:ss and nothing else, a point or a comma in kilometres is a
// decimal mark in either language, kilometres become metres without float noise, an empty field
// is null and never zero, a field the format hides is not read, and an edit sends only what was
// touched.
import { test } from 'node:test'
import assert from 'node:assert/strict'
import { clockParts, goalTimeText, kmToMetres, parseClimb, parseCount, parseGoalTime, parseKm, raceChanges, raceForm, readRaceForm } from '../src/lib/race.ts'

/** What lib/format.ts `decimalInput` prints in English: a decimal point, no grouping, no trailing zeros. */
const printEn = (value, digits) => String(Number(value.toFixed(digits)))
/** The same in Serbian: a decimal comma. */
const print = (value, digits) => printEn(value, digits).replace('.', ',')

const RACE = {
  id: 7, slug: 'synthetic-half-2027-04-18', name: 'Synthetic Half', date: '2027-04-18', start_time: '09:00', sport_type: 'Run', format: null,
  distance_m: 21097.5, elevation_gain_m: 80, lap_distance_m: null, goal_laps: null, goal_time_s: 5850, goal_note: 'Under 1:37:30.',
  priority: 'A', status: 'planned', notes: null, result_activity_id: null, plans: [], updated_at: '2026-12-01T10:00:00+00:00',
}
const BACKYARD = { ...RACE, id: 8, name: 'Synthetic Backyard', format: 'backyard', distance_m: null, lap_distance_m: 6706, goal_laps: 20, goal_time_s: null, goal_note: null }

test('a goal time is h:mm:ss or m:ss; a bare number or anything else is unreadable', () => {
  assert.equal(parseGoalTime('1:37:30'), 5850)
  assert.equal(parseGoalTime(' 0:47:12 '), 2832)
  assert.equal(parseGoalTime('47:12'), 2832)
  assert.equal(parseGoalTime('3:30'), 210)
  assert.equal(parseGoalTime('100:00:00'), 360000)
  assert.equal(parseGoalTime(''), null)
  assert.equal(parseGoalTime('   '), null)
  for (const bad of ['90', '1:60:00', '1:37:60', '1:3:30', '1.37.30', '1h37', '-1:00:00', '1:37:30:00', 'abc', ':30'])
    assert.ok(Number.isNaN(parseGoalTime(bad)), bad)
})

test('a goal time is printed with its hours and reads back as the same seconds', () => {
  assert.equal(goalTimeText(5850), '1:37:30')
  assert.equal(goalTimeText(2832), '0:47:12')
  assert.equal(goalTimeText(59), '0:00:59')
  assert.equal(goalTimeText(null), '')
  for (const s of [1, 59, 60, 3599, 3600, 5850, 86400, 360000]) assert.equal(parseGoalTime(goalTimeText(s)), s)
  assert.deepEqual(clockParts(5850), { h: 1, m: 37, s: 30 })
  assert.deepEqual(clockParts(210), { h: 0, m: 3, s: 30 })
})

test('a lone point or comma in kilometres is the decimal mark, three digits after it or not', () => {
  assert.equal(parseKm('42.195'), 42.195)
  assert.equal(parseKm('21.097'), 21.097)
  assert.equal(parseKm('6.706'), 6.706)
  assert.equal(parseKm('1.609'), 1.609)
  assert.equal(parseKm('5.000'), 5)
  assert.equal(parseKm('42,195'), 42.195)
  assert.equal(parseKm('21,0975'), 21.0975)
  assert.equal(parseKm('10'), 10)
  assert.equal(parseKm('10.5'), 10.5)
  assert.equal(parseKm(' 10,5 '), 10.5)
  assert.equal(parseKm(''), null)
  assert.equal(parseKm('  '), null)
  // both marks: the first groups thousands, the last is the decimal one
  assert.equal(parseKm('1.234,5'), 1234.5)
  assert.equal(parseKm('1,234.5'), 1234.5)
  for (const bad of ['1.234.567', '1,2,3', '12.34,5', 'abc', '-5', '5.', '.5', '1e3', '12 km', '42.195.']) assert.ok(Number.isNaN(parseKm(bad)), bad)
})

test('what the form prints for a distance reads back as the same metres, in English and in Serbian', () => {
  for (const [metres, en, sr] of [[42195, '42.195', '42,195'], [21097.5, '21.0975', '21,0975'], [6706, '6.706', '6,706'], [1609, '1.609', '1,609'], [5000, '5', '5'], [10000, '10', '10'], [400, '0.4', '0,4']]) {
    const race = { ...RACE, distance_m: metres }
    for (const [printer, text] of [[printEn, en], [print, sr]]) {
      const form = raceForm(race, printer)
      assert.equal(form.distanceKm, text)
      const { body, errors } = readRaceForm(form)
      assert.deepEqual(errors, {})
      assert.equal(body.distance_m, metres)
    }
  }
  const yard = readRaceForm({ ...raceForm(BACKYARD, printEn), lapKm: '6.706' })
  assert.deepEqual(yard.errors, {})
  assert.equal(yard.body.lap_distance_m, 6706)
})

test('metres of climb group thousands with either mark; laps are whole', () => {
  assert.equal(parseClimb('350'), 350)
  assert.equal(parseClimb('0'), 0)
  assert.equal(parseClimb('1.250'), 1250)
  assert.equal(parseClimb('1,250'), 1250)
  assert.equal(parseClimb('350,5'), 350.5)
  // a space may group digits, as the language prints them
  assert.equal(parseClimb('1 250'), 1250)
  assert.equal(parseClimb('12.5'), 12.5)
  assert.equal(parseClimb(''), null)
  for (const bad of ['-5', '1.2.3', 'strmo', '1.250,5.0']) assert.ok(Number.isNaN(parseClimb(bad)), bad)
  assert.equal(parseCount('24'), 24)
  assert.equal(parseCount(''), null)
  for (const bad of ['2,5', '2.0', '-1', 'tri']) assert.ok(Number.isNaN(parseCount(bad)), bad)
})

test('kilometres become metres to the decimetre, without float noise', () => {
  assert.equal(kmToMetres(21.0975), 21097.5)
  assert.equal(kmToMetres(42.195), 42195)
  assert.equal(kmToMetres(6.706), 6706)
  assert.equal(kmToMetres(0.4), 400)
  assert.equal(kmToMetres(100), 100000)
})

test('a new race starts empty, the date too, and only a name and a date are asked for', () => {
  const form = raceForm(null, print)
  assert.deepEqual(form, { name: '', date: '', startTime: '', sport: '', format: '', distanceKm: '', climbM: '', lapKm: '', goalLaps: '', goalTime: '', goalNote: '', priority: '', status: 'planned', notes: '' })
  assert.deepEqual(readRaceForm(form).errors, { name: 'required', date: 'required' })

  const { body, errors } = readRaceForm({ ...form, name: '  Synthetic 10K ', date: '2027-05-09' })
  assert.deepEqual(errors, {})
  assert.deepEqual(body, {
    name: 'Synthetic 10K', date: '2027-05-09', start_time: null, sport_type: null, format: null, distance_m: null, elevation_gain_m: null,
    lap_distance_m: null, goal_laps: null, goal_time_s: null, goal_note: null, priority: null, status: 'planned', notes: null,
  })
})

test('a race fills the form in the units of the screen and reads back as itself', () => {
  const form = raceForm(RACE, print)
  assert.equal(form.distanceKm, '21,0975')
  assert.equal(form.climbM, '80')
  assert.equal(form.goalTime, '1:37:30')
  assert.equal(form.startTime, '09:00')
  const { body, errors } = readRaceForm(form)
  assert.deepEqual(errors, {})
  assert.equal(body.distance_m, 21097.5)
  assert.equal(body.elevation_gain_m, 80)
  assert.equal(body.goal_time_s, 5850)
  assert.equal(body.start_time, '09:00')
  assert.equal(body.priority, 'A')
  assert.deepEqual(raceChanges(form, form, body), {})
})

test('a climb of zero is a value; an empty climb is null', () => {
  const form = { ...raceForm(RACE, print), climbM: '0' }
  assert.equal(readRaceForm(form).body.elevation_gain_m, 0)
  assert.equal(readRaceForm({ ...form, climbM: '' }).body.elevation_gain_m, null)
})

test('what cannot be a distance, a climb, laps, a time or a start is named by field', () => {
  const form = { ...raceForm(BACKYARD, print), distanceKm: '0', climbM: '-5', lapKm: 'six', goalLaps: '2,5', startTime: '25:00', date: '18.04.2027' }
  assert.deepEqual(readRaceForm(form).errors, { date: 'invalid', startTime: 'invalid', distanceKm: 'invalid', climbM: 'invalid', lapKm: 'invalid', goalLaps: 'invalid' })
  assert.deepEqual(readRaceForm({ ...raceForm(RACE, print), goalTime: '90' }).errors, { goalTime: 'invalid' })
  assert.deepEqual(readRaceForm({ ...raceForm(RACE, print), goalTime: '0:00:00' }).errors, { goalTime: 'invalid' })
  // a distance is at least a metre
  assert.deepEqual(readRaceForm({ ...raceForm(RACE, print), distanceKm: '0,0004' }).errors, { distanceKm: 'invalid' })
  assert.deepEqual(readRaceForm({ ...raceForm(RACE, print), distanceKm: '1.234.567' }).errors, { distanceKm: 'invalid' })
})

test('a goal time belongs to a normal race: a backyard does not read it, whatever its text holds', () => {
  const stuck = { ...raceForm(RACE, print), goalTime: '97', format: 'backyard' }
  const { body, errors } = readRaceForm(stuck)
  assert.deepEqual(errors, {})
  assert.equal(body.goal_time_s, null)

  // made a backyard, the goal time it had is cleared with the format
  const normal = raceForm(RACE, print)
  const made = { ...normal, format: 'backyard' }
  assert.deepEqual(raceChanges(made, normal, readRaceForm(made).body), { format: 'backyard', lap_distance_m: null, goal_laps: null, goal_time_s: null })

  // a goal time text that changed while hidden is not part of a backyard's edit
  const yard = raceForm(BACKYARD, print)
  const typed = { ...yard, goalTime: '1:00:00', notes: 'Synthetic notes.' }
  assert.deepEqual(raceChanges(typed, yard, readRaceForm(typed).body), { notes: 'Synthetic notes.' })
})

test('laps belong to a backyard: a normal race sends them as null and does not check what was typed', () => {
  const { body, errors } = readRaceForm({ ...raceForm(RACE, print), lapKm: 'six', goalLaps: '3' })
  assert.deepEqual(errors, {})
  assert.equal(body.lap_distance_m, null)
  assert.equal(body.goal_laps, null)

  const yard = readRaceForm(raceForm(BACKYARD, print))
  assert.equal(yard.body.format, 'backyard')
  assert.equal(yard.body.lap_distance_m, 6706)
  assert.equal(yard.body.goal_laps, 20)
})

test('an edit sends only the fields that were touched', () => {
  const initial = raceForm(RACE, print)
  const form = { ...initial, goalTime: '1:35:00', notes: ' Flat course. ', priority: '' }
  const { body } = readRaceForm(form)
  assert.deepEqual(raceChanges(form, initial, body), { goal_time_s: 5700, notes: 'Flat course.', priority: null })

  // a distance stored finer than the form prints it is not rewritten by an edit of something else
  const fine = { ...RACE, distance_m: 5000.123 }
  const start = raceForm(fine, print)
  assert.equal(start.distanceKm, '5,0001')
  const edited = { ...start, name: 'Synthetic 5K' }
  assert.deepEqual(raceChanges(edited, start, readRaceForm(edited).body), { name: 'Synthetic 5K' })

  // clearing a field sends null
  const cleared = { ...initial, distanceKm: '', goalTime: ' ', startTime: '' }
  assert.deepEqual(raceChanges(cleared, initial, readRaceForm(cleared).body), { start_time: null, distance_m: null, goal_time_s: null })
})

test('changing the format sends the laps with it: null for a normal race, the typed ones for a backyard', () => {
  const yard = raceForm(BACKYARD, print)
  const plain = { ...yard, format: '' }
  assert.deepEqual(raceChanges(plain, yard, readRaceForm(plain).body), { format: null, lap_distance_m: null, goal_laps: null, goal_time_s: null })
  const timed = { ...plain, goalTime: '30:00:00' }
  assert.deepEqual(raceChanges(timed, yard, readRaceForm(timed).body), { format: null, lap_distance_m: null, goal_laps: null, goal_time_s: 108000 })

  const normal = raceForm(RACE, print)
  const made = { ...normal, format: 'backyard', lapKm: '6,706', goalLaps: '24' }
  assert.deepEqual(raceChanges(made, normal, readRaceForm(made).body), { format: 'backyard', lap_distance_m: 6706, goal_laps: 24, goal_time_s: null })

  const more = { ...yard, goalLaps: '30' }
  assert.deepEqual(raceChanges(more, yard, readRaceForm(more).body), { goal_laps: 30 })
})
