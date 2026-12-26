// Unit tests of the Strength page's rules (src/lib/strengthPage.ts), node's own test runner:
//   node --test scripts/test-strength-page.mjs      (from web/; Node 22.18+ strips the types itself)
// How a search reads a name, which list an exercise is in, what a chart's range holds and which
// point is its best real set, how a row says its age, what a set is counted in and how it is
// written, how the pages of earlier sessions make one list, what a star does.
import { test } from 'node:test'
import assert from 'node:assert/strict'
import { ageText, arcOf, bestPoint, foldText, kgText, matchesSearch, muscleLists, nextOffset, pageLists, pinsAfter, pointsInRange, rangeStart, samePaging, searchExercises, searchKey, sessionsOf, setParts, setShape, setValue } from '../src/lib/strengthPage.ts'

const exercise = (id, name, extra = {}) => ({
  user_exercise_id: id,
  name,
  name_sr: null,
  aliases: [],
  primary_muscles: [],
  secondary_muscles: [],
  regular: true,
  ...extra,
})

const BOOK = [
  exercise(6, 'Pullups', { name_sr: 'Zgibovi', primary_muscles: ['lats'], secondary_muscles: ['biceps', 'middle back'] }),
  exercise(9, 'Bulgarian Split Squat', { name_sr: 'Bugarski čučanj', primary_muscles: ['quadriceps', 'glutes'], secondary_muscles: ['hamstrings'] }),
  exercise(8, 'Plank', { primary_muscles: ['abdominals'], secondary_muscles: ['shoulders'] }),
  exercise(1, 'Back Squat', { name_sr: 'Čučanj', aliases: ['squat sa šipkom'], primary_muscles: ['quadriceps'], secondary_muscles: ['glutes', 'lower back'] }),
  exercise(2, 'Deadlift', { name_sr: 'Mrtvo dizanje', primary_muscles: ['lower back', 'hamstrings'], secondary_muscles: ['glutes', 'traps'] }),
  exercise(10, "Farmer's Walk", { primary_muscles: ['forearms'], secondary_muscles: ['traps'], regular: false }),
  exercise(5, 'Front Squat', { name_sr: 'Prednji čučanj', primary_muscles: ['quadriceps'], regular: false }),
]

const MUSCLES_SR = { lats: 'Leđa (latovi)', quadriceps: 'Kvadricepsi', glutes: 'Gluteusi', 'lower back': 'Donja leđa', hamstrings: 'Zadnja loža', abdominals: 'Trbušnjaci' }
const muscleSr = (muscle) => MUSCLES_SR[muscle] ?? muscle

test('fold: case, diacritics and punctuation do not count', () => {
  assert.equal(foldText('Čučanj'), 'cucanj')
  assert.equal(foldText('  ŠIPKA, žica; ćošak '), 'sipka zica cosak')
  assert.equal(foldText("Farmer's Walk"), 'farmers walk')
  assert.equal(foldText('Farmer’s walk'), 'farmers walk')
  // an apostrophe that is not inside a word is punctuation like any other
  assert.equal(foldText("'pull' ups'"), 'pull ups')
  assert.equal(foldText('Leđa'), 'ledja')
  assert.equal(foldText('Đ'), 'dj')
  assert.equal(foldText('Pull-Ups (weighted) 2×'), 'pull ups weighted 2')
  assert.equal(foldText(' — '), '')
})

test('search key: a name with "đ" is found by both ways of typing it without the letter', () => {
  const key = searchKey(['Leđa', null, undefined, ''])
  assert.equal(key, 'ledja\nleda')
  assert.equal(matchesSearch(key, 'ledja'), true)
  assert.equal(matchesSearch(key, 'leda'), true)
  assert.equal(matchesSearch(key, 'LEĐA'), true)
  assert.equal(matchesSearch(key, 'ledza'), false)
})

test('search: every word of the query has to be in the row, an empty query finds nothing', () => {
  const key = searchKey(['Bulgarian Split Squat', 'Bugarski čučanj'])
  assert.equal(matchesSearch(key, 'cuc'), true)
  assert.equal(matchesSearch(key, 'split bug'), true)
  assert.equal(matchesSearch(key, 'split bench'), false)
  assert.equal(matchesSearch(key, ''), false)
  assert.equal(matchesSearch(key, ' , '), false)
})

test('search: by the name, the Serbian gloss, an alias and a muscle as the screen names it, in the order given', () => {
  const ids = (query) => searchExercises(BOOK, query, muscleSr).map((e) => e.user_exercise_id)
  assert.deepEqual(ids('squat'), [9, 1, 5])
  assert.deepEqual(ids('cucanj'), [9, 1, 5])
  assert.deepEqual(ids('ČUČ'), [9, 1, 5])
  assert.deepEqual(ids('sipkom'), [1])
  assert.deepEqual(ids('mrtvo diz'), [2])
  // a muscle: primary and secondary alike
  assert.deepEqual(ids('gluteus'), [9, 1, 2])
  assert.deepEqual(ids('donja leda'), [1, 2])
  // with the apostrophe, without it, or only up to it
  assert.deepEqual(ids('farmers'), [10])
  assert.deepEqual(ids("farmer's"), [10])
  assert.deepEqual(ids('farmer'), [10])
  assert.deepEqual(ids('   '), [])
  assert.deepEqual(ids('nema toga'), [])
})

test('the page: the last session in the order done, then the regular ones, the rest under the closed row', () => {
  const lists = pageLists(BOOK, [9, 6, 8, 99, 9])
  assert.deepEqual(lists.last.map((e) => e.user_exercise_id), [9, 6, 8])
  assert.deepEqual(lists.regular.map((e) => e.user_exercise_id), [1, 2])
  assert.deepEqual(lists.other.map((e) => e.user_exercise_id), [10, 5])
})

test('the page: an exercise of the last session is in the card only, regular or not', () => {
  const lists = pageLists(BOOK, [5])
  assert.deepEqual(lists.last.map((e) => e.user_exercise_id), [5])
  assert.deepEqual(lists.other.map((e) => e.user_exercise_id), [10])
  assert.deepEqual(pageLists(BOOK, []).last, [])
  assert.equal(pageLists(BOOK, []).regular.length, 5)
})

test('a muscle: the exercises it leads, then the ones it only helps in', () => {
  const quads = muscleLists(BOOK, 'quadriceps')
  assert.deepEqual(quads.primary.map((e) => e.user_exercise_id), [9, 1, 5])
  assert.deepEqual(quads.secondary, [])
  const glutes = muscleLists(BOOK, 'glutes')
  assert.deepEqual(glutes.primary.map((e) => e.user_exercise_id), [9])
  assert.deepEqual(glutes.secondary.map((e) => e.user_exercise_id), [1, 2])
  assert.deepEqual(muscleLists(BOOK, 'neck'), { primary: [], secondary: [] })
})

test('a ring: the hard sets against what fills it, never trained is not zero', () => {
  assert.equal(arcOf(null, 6), null)
  assert.equal(arcOf(0, 6), 0)
  assert.equal(arcOf(3, 6), 0.5)
  assert.equal(arcOf(9, 6), 1)
  assert.equal(arcOf(2, 0), 1)
})

test('pins: a star adds or removes one, in the page order, and never more than the bound', () => {
  const board = ['quadriceps', 'hamstrings', 'glutes', 'abdominals', 'lats', 'chest', 'biceps'].map((muscle, i) => ({ muscle, pinned: i < 4 }))
  assert.deepEqual(pinsAfter(board, 'chest', true, 5), ['quadriceps', 'hamstrings', 'glutes', 'abdominals', 'chest'])
  assert.deepEqual(pinsAfter(board, 'glutes', false, 5), ['quadriceps', 'hamstrings', 'abdominals'])
  // already so: nothing to send
  assert.equal(pinsAfter(board, 'glutes', true, 5), null)
  assert.equal(pinsAfter(board, 'biceps', false, 5), null)
  assert.equal(pinsAfter(board, 'neck', true, 5), null)
  // full: one more does nothing, one less still works
  const full = board.map((m, i) => ({ ...m, pinned: i < 5 }))
  assert.equal(pinsAfter(full, 'biceps', true, 5), null)
  assert.deepEqual(pinsAfter(full, 'lats', false, 5), ['quadriceps', 'hamstrings', 'glutes', 'abdominals'])
})

test('age: today, yesterday, days up to the bound, a date after it', () => {
  const words = { today: 'danas', yesterday: 'juče', days: (n) => `pre ${n} d`, date: (day) => `date:${day}` }
  assert.equal(ageText(0, '2026-11-10', 60, words), 'danas')
  assert.equal(ageText(1, '2026-11-09', 60, words), 'juče')
  assert.equal(ageText(2, '2026-11-08', 60, words), 'pre 2 d')
  assert.equal(ageText(60, '2026-09-11', 60, words), 'pre 60 d')
  assert.equal(ageText(61, '2026-09-10', 60, words), 'date:2026-09-10')
  // the bound is the API's: a shorter one turns to dates sooner
  assert.equal(ageText(8, '2026-11-02', 7, words), 'date:2026-11-02')
})

test('a set: what it holds decides how it is written', () => {
  const set = (extra) => ({ weight_kg: null, reps: null, seconds: null, distance_m: null, per_side: false, ...extra })
  assert.equal(setShape(set({ weight_kg: 105, reps: 5 })), 'weight_reps')
  assert.equal(setShape(set({ reps: 12 })), 'reps')
  assert.equal(setShape(set({ seconds: 90 })), 'time')
  assert.equal(setShape(set({ weight_kg: 10, seconds: 60 })), 'weight_time')
  assert.equal(setShape(set({ weight_kg: 64, distance_m: 40 })), 'weight_distance')
  assert.equal(setShape(set({ distance_m: 40 })), 'distance')
  assert.equal(setShape(set({ weight_kg: 20 })), 'weight')
  assert.equal(setShape(set({})), 'none')
  assert.equal(setShape(null), 'none')
  assert.equal(setValue(set({ weight_kg: 105, reps: 5 }), 'kg'), 105)
  assert.equal(setValue(set({ weight_kg: 105, reps: 5 }), 'reps'), 5)
  assert.equal(setValue(set({ seconds: 90 }), 's'), 90)
  assert.equal(setValue(set({ weight_kg: 64, distance_m: 40 }), 'm'), 40)
  assert.equal(setValue(set({ reps: 12 }), 'kg'), null)
})

const point = (local_date, value, weight_kg = null) => ({ local_date, value, breaks_before: false, top: { weight_kg, reps: 5, seconds: null, distance_m: null, per_side: false } })

test('range: the last N days with today as the last of them', () => {
  assert.equal(rangeStart('2026-11-10', 28), '2026-10-14')
  assert.equal(rangeStart('2026-11-10', 1), '2026-11-10')
  assert.equal(rangeStart('2026-03-01', 365), '2025-03-02')
  assert.equal(rangeStart('2024-03-01', 2), '2024-02-29')
  const points = ['2026-10-13', '2026-10-14', '2026-11-01', '2026-11-10', '2026-11-11'].map((day) => point(day, 100))
  assert.deepEqual(pointsInRange(points, '2026-11-10', 28).map((p) => p.local_date), ['2026-10-14', '2026-11-01', '2026-11-10'])
  assert.deepEqual(pointsInRange(points, '2026-11-10', 365).map((p) => p.local_date), ['2026-10-13', '2026-10-14', '2026-11-01', '2026-11-10'])
  assert.deepEqual(pointsInRange([], '2026-11-10', 28), [])
})

test('the gold mark: the heaviest set really lifted, not the highest estimate; of equals the first', () => {
  const points = [point('2026-09-01', 150, 130), point('2026-09-20', 158, 142.5), point('2026-10-10', 161, 140), point('2026-10-30', 160, 142.5)]
  assert.deepEqual(bestPoint(points, 'kg'), { local_date: '2026-09-20', value: 142.5 })
  // only what the range shows counts
  assert.deepEqual(bestPoint(pointsInRange(points, '2026-11-10', 35), 'kg'), { local_date: '2026-10-30', value: 142.5 })
  assert.equal(bestPoint([], 'kg'), null)
})

test('the gold mark: in seconds, repetitions or metres it is the highest value', () => {
  const points = [point('2026-09-01', 60), point('2026-09-20', 90), point('2026-10-10', 75), point('2026-10-30', 90)]
  assert.deepEqual(bestPoint(points, 's'), { local_date: '2026-09-20', value: 90 })
  // a day whose best set has no weight is no mark on a kilogram chart
  assert.equal(bestPoint([point('2026-09-01', 40)], 'kg'), null)
})

// ---- how a set is written ----------------------------------------------------------------------------
// the Serbian interface's words, and its decimal comma
const WORDS = {
  num: (value) => String(value),
  kg: (value) => String(value).replace('.', ','),
  unit: (unit) => ({ kg: 'kg', reps: 'pon.', s: 's', m: 'm' })[unit],
  reps: (count) => (count === 1 ? 'ponavljanje' : 'ponavljanja'),
  per: (limb) => ({ leg: 'po nozi', arm: 'po ruci', side: 'po strani' })[limb],
}
const liftSet = (values) => ({ weight_kg: null, reps: null, seconds: null, distance_m: null, per_side: false, ...values })
const written = (values, style = {}) => setParts(liftSet(values), style, WORDS)

test('a set written: the weight is the large number, what it was done for stands beside it', () => {
  assert.deepEqual(written({ weight_kg: 87.5, reps: 5 }), { value: '87,5', unit: 'kg', sub: '× 5' })
  assert.deepEqual(written({ weight_kg: 48, distance_m: 40 }), { value: '48', unit: 'kg', sub: '40 m' })
  // a hold is its seconds, the weight beside them
  assert.deepEqual(written({ weight_kg: 10, seconds: 60 }), { value: '60', unit: 's', sub: '10 kg' })
  assert.deepEqual(written({ weight_kg: 100 }), { value: '100', unit: 'kg' })
  assert.deepEqual(written({ seconds: 75 }), { value: '75', unit: 's' })
  assert.deepEqual(written({ distance_m: 400 }), { value: '400', unit: 'm' })
  assert.deepEqual(setParts(null, {}, WORDS), { value: null })
  assert.deepEqual(written({}), { value: null })
})

test('a set written: a weight on top of body mass carries its "+", unless there is none', () => {
  assert.deepEqual(written({ weight_kg: 12.5, reps: 5 }, { added: true }), { value: '+12,5', unit: 'kg', sub: '× 5' })
  assert.deepEqual(written({ weight_kg: 10, seconds: 60 }, { added: true }), { value: '60', unit: 's', sub: '+10 kg' })
  assert.deepEqual(written({ weight_kg: 0, reps: 8 }, { added: true }), { value: '0', unit: 'kg', sub: '× 8' })
  assert.deepEqual(written({ weight_kg: 12.5, reps: 5 }), { value: '12,5', unit: 'kg', sub: '× 5' })
  assert.equal(kgText(12.5, true, WORDS), '+12,5')
  assert.equal(kgText(12.5, false, WORDS), '12,5')
  assert.equal(kgText(0, true, WORDS), '0')
})

test('a set written: repetitions alone say their word, whole or short', () => {
  assert.deepEqual(written({ reps: 8 }), { value: '8', sub: 'ponavljanja' })
  assert.deepEqual(written({ reps: 1 }), { value: '1', sub: 'ponavljanje' })
  assert.deepEqual(written({ reps: 8 }, { shortReps: true }), { value: '8', sub: 'pon.' })
})

test('a set written: each side is said by the leg or the arm, or as "8/8", and only where the screen asks', () => {
  const each = { reps: 12, per_side: true }
  // the card says it once: the set does not
  assert.deepEqual(written(each), { value: '12', sub: 'ponavljanja' })
  // in words the short word for repetitions, so that the line fits a row's value column
  assert.deepEqual(written(each, { side: 'leg' }), { value: '12', sub: 'pon. po nozi' })
  assert.deepEqual(written(each, { side: 'arm' }), { value: '12', sub: 'pon. po ruci' })
  // the trunk has neither
  assert.deepEqual(written(each, { side: 'side' }), { value: '12', sub: 'pon. po strani' })
  assert.deepEqual(written(each, { side: 'slash' }), { value: '12/12', sub: 'ponavljanja' })
  assert.deepEqual(written(each, { side: 'slash', shortReps: true }), { value: '12/12', sub: 'pon.' })
  const loaded = { weight_kg: 20, reps: 8, per_side: true }
  assert.deepEqual(written(loaded), { value: '20', unit: 'kg', sub: '× 8' })
  assert.deepEqual(written(loaded, { side: 'leg' }), { value: '20', unit: 'kg', sub: '× 8 po nozi' })
  assert.deepEqual(written(loaded, { side: 'arm' }), { value: '20', unit: 'kg', sub: '× 8 po ruci' })
  assert.deepEqual(written(loaded, { side: 'slash' }), { value: '20', unit: 'kg', sub: '× 8/8' })
  // a set done on both sides at once is never marked
  assert.deepEqual(written({ reps: 12 }, { side: 'leg' }), { value: '12', sub: 'ponavljanja' })
  assert.deepEqual(written({ weight_kg: 20, reps: 8 }, { side: 'slash' }), { value: '20', unit: 'kg', sub: '× 8' })
})

// ---- the pages of earlier sessions ---------------------------------------------------------------------
const sessionPage = (ids, total, hasMore) => ({ sessions: ids.map((id) => ({ session_id: id })), total, has_more: hasMore })
const idsOf = (pages) => sessionsOf(pages).map((s) => s.session_id)

test('older sessions: the next page starts after everything loaded, and there is none after the last', () => {
  assert.equal(nextOffset([]), undefined)
  assert.equal(nextOffset([sessionPage([30, 29, 28], 8, true)]), 3)
  assert.equal(nextOffset([sessionPage([30, 29, 28], 8, true), sessionPage([27, 26, 25], 8, true)]), 6)
  assert.equal(nextOffset([sessionPage([30, 29, 28], 8, true), sessionPage([27, 26, 25], 8, true), sessionPage([24, 23], 8, false)]), undefined)
  assert.equal(nextOffset([sessionPage([30, 29, 28], 3, false)]), undefined)
  // a page that brought nothing is the end, whatever it says
  assert.equal(nextOffset([sessionPage([30, 29, 28], 8, true), sessionPage([], 8, true)]), undefined)
})

test('older sessions: the pages are one list, newest first, and no session is in it twice', () => {
  assert.deepEqual(idsOf([]), [])
  assert.deepEqual(idsOf([sessionPage([30, 29, 28], 8, true), sessionPage([27, 26, 25], 8, true)]), [30, 29, 28, 27, 26, 25])
  // a session was added elsewhere between two requests: the second page starts one earlier
  assert.deepEqual(idsOf([sessionPage([30, 29, 28], 8, true), sessionPage([28, 27, 26], 9, true)]), [30, 29, 28, 27, 26])
})

test('older sessions: pages that count different histories do not belong together', () => {
  assert.equal(samePaging([]), true)
  assert.equal(samePaging([sessionPage([30, 29, 28], 8, true)]), true)
  assert.equal(samePaging([sessionPage([30, 29, 28], 8, true), sessionPage([27, 26, 25], 8, true)]), true)
  // one was added, or deleted, after the first page was answered
  assert.equal(samePaging([sessionPage([30, 29, 28], 8, true), sessionPage([28, 27, 26], 9, true)]), false)
  assert.equal(samePaging([sessionPage([30, 29, 28], 8, true), sessionPage([26, 25, 24], 7, true)]), false)
})
