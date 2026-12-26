// Unit tests of the Body page's rules (src/lib/body.ts), node's own test runner:
//   node --test scripts/test-body.mjs      (from web/; Node 22.18+ strips the types itself)
// A record's name, a day's label, a series as bars, a thread with its gaps, the stretch a record
// is in and the days a row or a closing may carry, the diary's filter, what a row's form sends
// and what it keeps when the row changed elsewhere, when today's check-in is still to be written
// and when the step after the morning check-in is shown. Throughout: a day without a rating is unknown, never zero, and "today" is the one
// handed in.
import { test } from 'node:test'
import assert from 'node:assert/strict'
import {
  askable,
  clampDay,
  closingMin,
  dayLabel,
  daysApart,
  emptyLog,
  filterDays,
  followupWord,
  logFields,
  logFromRow,
  logPatch,
  logSaysSomething,
  morningDue,
  morningMissing,
  nothingYet,
  rebaseDraft,
  recordTitle,
  relativeDay,
  rowDays,
  seriesBars,
  shiftDay,
  stretchStart,
  threadItems,
  writtenOn,
} from '../src/lib/body.ts'

const TODAY = '2027-01-12'
const names = { type: (t) => ({ injury: 'Povreda', illness: 'Bolest', note: 'Beleška', weight: 'Težina' })[t], area: (a) => ({ knee: 'koleno', hamstring: 'zadnja loža' })[a] ?? a }
const words = { today: 'Danas', yesterday: 'Juče', date: (iso) => `<${iso}>` }
let nextId = 1
const row = (date, over = {}) => ({ id: nextId++, entry_id: 1, client_id: null, version: 1, date, kind: 'log', rating: null, training: null, symptoms: [], note: null, opens: false, updated_at: `${date}T08:00:00Z`, ...over })

test('days are counted without a clock, across a month and a year', () => {
  assert.equal(shiftDay('2027-01-01', -1), '2026-12-31')
  assert.equal(shiftDay('2027-02-28', 1), '2027-03-01')
  assert.equal(daysApart('2026-12-30', '2027-01-02'), 3)
  assert.equal(daysApart(TODAY, '2027-01-04'), -8)
  assert.equal(clampDay('2027-01-02', '2027-01-04', TODAY), '2027-01-04')
  assert.equal(clampDay('2027-01-20', '2027-01-04', TODAY), TODAY)
  assert.equal(clampDay('2027-01-08', '2027-01-04', TODAY), '2027-01-08')
  // limits that cross: never a day after the upper one
  assert.equal(clampDay('2027-01-08', '2027-01-20', TODAY), TODAY)
  assert.equal(clampDay('2027-01-30', '2027-01-20', TODAY), TODAY)
  assert.equal(clampDay('2027-01-08', null, null), '2027-01-08')
})

test('a day block is headed "Today · date", "Yesterday · date", otherwise the date alone', () => {
  assert.equal(relativeDay(TODAY, TODAY), 'today')
  assert.equal(relativeDay('2027-01-11', TODAY), 'yesterday')
  assert.equal(relativeDay('2027-01-10', TODAY), null)
  assert.equal(relativeDay('2027-01-13', TODAY), null)
  assert.equal(dayLabel(TODAY, TODAY, words), 'Danas · <2027-01-12>')
  assert.equal(dayLabel('2027-01-11', TODAY, words), 'Juče · <2027-01-11>')
  assert.equal(dayLabel('2027-01-10', TODAY, words), '<2027-01-10>')
})

test('a record is called by its label, else its area, else its type', () => {
  assert.equal(recordTitle({ type: 'injury', area: 'knee', label: 'Koleno, spolja' }, names), 'Koleno, spolja')
  assert.equal(recordTitle({ type: 'injury', area: 'knee', label: '  ' }, names), 'Koleno')
  assert.equal(recordTitle({ type: 'injury', area: 'hamstring', label: null }, names), 'Zadnja loža')
  assert.equal(recordTitle({ type: 'injury', area: 'levi palac', label: null }, names), 'Levi palac')
  assert.equal(recordTitle({ type: 'illness', area: null, label: null }, names), 'Bolest')
  assert.equal(recordTitle({ type: 'note', area: null, label: null }, names), 'Beleška')
})

test('a series becomes bars: a gap stays null, a recorded 0 stays 0, only an unrated today is pending', () => {
  const series = [
    { date: '2027-01-09', rating: 3 },
    { date: '2027-01-10', rating: null },
    { date: '2027-01-11', rating: 0 },
    { date: TODAY, rating: null },
  ]
  assert.deepEqual(seriesBars(series, { today: TODAY }), [
    { key: '2027-01-09', value: 3 },
    { key: '2027-01-10', value: null },
    { key: '2027-01-11', value: 0 },
    { key: TODAY, value: null, pending: true },
  ])
  // a closed record has no day still to be written
  assert.equal(seriesBars(series).some((b) => b.pending), false)
  // today once rated is a bar like any other
  assert.deepEqual(seriesBars([{ date: TODAY, rating: 0 }], { today: TODAY }), [{ key: TODAY, value: 0 }])
})

test('the days under a large chart are all named while they fit, then every second or fourth', () => {
  const days = (n) => Array.from({ length: n }, (_, i) => ({ date: shiftDay('2027-01-04', i), rating: 1 }))
  const named = (n) => seriesBars(days(n), { label: (iso) => iso.slice(8) }).map((b) => b.label ?? '')
  assert.deepEqual(named(8), ['04', '05', '06', '07', '08', '09', '10', '11'])
  assert.deepEqual(named(14).filter(Boolean), ['04', '06', '08', '10', '12', '14', '16'])
  assert.deepEqual(named(28).filter(Boolean), ['04', '08', '12', '16', '20', '24', '28'])
  assert.equal(seriesBars(days(3))[0].label, undefined)
})

test('a row says when the record began, was over, or came back, and nothing otherwise', () => {
  assert.equal(followupWord({ kind: 'log', opens: true }), 'opened')
  assert.equal(followupWord({ kind: 'log', opens: false }), null)
  assert.equal(followupWord({ kind: 'closed', opens: false }), 'closed')
  assert.equal(followupWord({ kind: 'reopened', opens: false }), 'reopened')
})

test('a thread lists its rows newest first with the unwritten days between them as one item per run', () => {
  const thread = [row('2027-01-11', { rating: 2 }), row('2027-01-08', { rating: 4 }), row('2027-01-06', { rating: 4 }), row('2027-01-04', { rating: 6, opens: true })]
  const items = threadItems(thread, '2027-01-04')
  assert.deepEqual(
    items.map((i) => (i.kind === 'row' ? i.row.date : `gap ${i.from}..${i.to} (${i.days})`)),
    ['2027-01-11', 'gap 2027-01-09..2027-01-10 (2)', '2027-01-08', 'gap 2027-01-07..2027-01-07 (1)', '2027-01-06', 'gap 2027-01-05..2027-01-05 (1)', '2027-01-04'],
  )
  assert.deepEqual(threadItems([], '2027-01-04'), [])
})

test('several rows of one day stay together, the later written first, whatever order they arrive in', () => {
  const a = row('2027-01-08', { rating: 4 })
  const b = row('2027-01-08', { note: 'synthetic' })
  const c = row('2027-01-09', { rating: 3 })
  assert.deepEqual(threadItems([a, c, b], '2027-01-08').map((i) => i.kind === 'row' && i.row.id), [c.id, b.id, a.id])
})

test('the days after the newest row, the first day and a closed stretch are not gaps', () => {
  // begun on the 4th with nothing written that day; first row on the 6th: only the 5th is a gap
  const late = threadItems([row('2027-01-06', { rating: 3 })], '2027-01-04')
  assert.deepEqual(late.map((i) => (i.kind === 'row' ? i.row.date : `gap ${i.from}..${i.to}`)), ['2027-01-06', 'gap 2027-01-05..2027-01-05'])

  // over on the 6th, back on the 10th: the 7th-9th were not going on; the 11th is a real gap
  const thread = [
    row('2027-01-04', { rating: 5, opens: true }),
    row('2027-01-06', { rating: 0 }),
    row('2027-01-06', { kind: 'closed' }),
    row('2027-01-10', { kind: 'reopened', rating: 3 }),
    row('2027-01-12', { rating: 2 }),
  ]
  const items = threadItems(thread, '2027-01-04')
  assert.deepEqual(
    items.map((i) => (i.kind === 'row' ? `${i.row.date} ${i.row.kind}` : `gap ${i.from}..${i.to}`)),
    ['2027-01-12 log', 'gap 2027-01-11..2027-01-11', '2027-01-10 reopened', '2027-01-06 closed', '2027-01-06 log', 'gap 2027-01-05..2027-01-05', '2027-01-04 log'],
  )
})

const checkin = (date) => ({ date, weight_kg: 72.4 })
const followupItem = (date, entryId, type = 'injury') => ({ kind: 'followup', followup: row(date, { entry_id: entryId, rating: 2 }), entry: { id: entryId, type, area: null, side: null, label: null, resolved: false } })
const entryItem = (date, type, id = 90) => ({ kind: 'entry', entry: { id, type, date } })
const DAYS = [
  { date: TODAY, checkin: checkin(TODAY), items: [] },
  { date: '2027-01-11', checkin: checkin('2027-01-11'), items: [followupItem('2027-01-11', 1), followupItem('2027-01-11', 2, 'illness')] },
  { date: '2027-01-09', checkin: null, items: [followupItem('2027-01-09', 1), entryItem('2027-01-09', 'note'), entryItem('2027-01-09', 'weight', 91)] },
]

test('the filter keeps mornings, records or notes, drops a day left empty, and never lists a weight', () => {
  const all = filterDays(DAYS, 'all')
  assert.deepEqual(all.map((d) => [d.date, !!d.checkin, d.items.length]), [[TODAY, true, 0], ['2027-01-11', true, 2], ['2027-01-09', false, 2]])
  assert.deepEqual(filterDays(DAYS, 'mornings').map((d) => [d.date, d.items.length]), [[TODAY, 0], ['2027-01-11', 0]])
  assert.deepEqual(filterDays(DAYS, 'records').map((d) => [d.date, !!d.checkin, d.items.length]), [['2027-01-11', false, 2], ['2027-01-09', false, 1]])
  const notes = filterDays(DAYS, 'notes')
  assert.deepEqual(notes.map((d) => d.date), ['2027-01-09'])
  assert.equal(notes[0].items[0].entry.type, 'note')
  // the days handed in are not changed
  assert.equal(DAYS[2].items.length, 3)
})

test('the page introduces itself only while nothing is open, nothing was closed and no entry is in the window', () => {
  const mornings = [{ date: TODAY, checkin: checkin(TODAY), items: [] }]
  assert.equal(nothingYet({ open: [], days: mornings, closed: { count: 0 } }), true)
  assert.equal(nothingYet({ open: [], days: [], closed: { count: 0 } }), true)
  assert.equal(nothingYet({ open: [], days: mornings, closed: { count: 2 } }), false)
  assert.equal(nothingYet({ open: [{}], days: mornings, closed: { count: 0 } }), false)
  assert.equal(nothingYet({ open: [], days: DAYS, closed: { count: 0 } }), false)
  // an old weight row alone is not an entry of this page
  assert.equal(nothingYet({ open: [], days: [{ date: TODAY, checkin: null, items: [entryItem(TODAY, 'weight')] }], closed: { count: 0 } }), true)
})

test('a row must say something, and 0 is something', () => {
  const blank = emptyLog(TODAY)
  assert.equal(logSaysSomething(blank, 'injury'), false)
  assert.equal(logSaysSomething({ ...blank, note: '   ' }, 'injury'), false)
  assert.equal(logSaysSomething({ ...blank, rating: 0 }, 'injury'), true)
  assert.equal(logSaysSomething({ ...blank, training: 'none' }, 'injury'), true)
  assert.equal(logSaysSomething({ ...blank, symptoms: ['nose'] }, 'illness'), true)
  // a tap that its type does not offer is not sent, so it does not count
  assert.equal(logSaysSomething({ ...blank, symptoms: ['nose'] }, 'injury'), false)
  assert.equal(logSaysSomething({ ...blank, training: 'none' }, 'illness'), false)
})

test('a row sends training under an injury, symptoms only under an illness, and trimmed text or null', () => {
  const draft = { date: TODAY, rating: 2, training: 'felt_it', symptoms: ['nose'], note: '  synthetic  ' }
  assert.deepEqual(logFields(draft, 'injury'), { rating: 2, training: 'felt_it', note: 'synthetic' })
  assert.deepEqual(logFields(draft, 'illness'), { rating: 2, symptoms: ['nose'], note: 'synthetic' })
  assert.deepEqual(logFields(emptyLog(TODAY), 'injury'), { rating: null, training: null, note: null })
})

test('an edit sends only what changed; a cleared rating goes as null and the order of symptoms is no change', () => {
  const saved = row('2027-01-10', { rating: 6, symptoms: ['fever', 'nose'], note: 'synthetic' })
  const base = logFromRow(saved)
  assert.deepEqual(logPatch(base, logFromRow(saved), 'illness'), {})
  assert.deepEqual(logPatch(base, { ...base, symptoms: ['nose', 'fever'] }, 'illness'), {})
  assert.deepEqual(logPatch(base, { ...base, rating: null }, 'illness'), { rating: null })
  assert.deepEqual(logPatch(base, { ...base, rating: 0, date: '2027-01-11' }, 'illness'), { date: '2027-01-11', rating: 0 })
  assert.deepEqual(logPatch(base, { ...base, symptoms: ['nose'], note: '' }, 'illness'), { symptoms: ['nose'], note: null })
  // the form's copy is its own: editing it does not touch the row
  base.symptoms.push('cough')
  assert.deepEqual(saved.symptoms, ['fever', 'nose'])
})

test('a draft whose row changed elsewhere keeps what was changed here and takes the rest from the row', () => {
  const base = logFromRow(row('2027-01-10', { rating: 6, training: 'felt_it', symptoms: ['fever', 'nose'], note: 'synthetic' }))
  // here: the rating and the text; elsewhere: the day, the rating, the training and a symptom
  const draft = { ...base, symptoms: [...base.symptoms], rating: 4, note: 'synthetic, longer' }
  const current = logFromRow(row('2027-01-09', { rating: 7, training: 'shortened', symptoms: ['fever', 'nose', 'cough'], note: 'synthetic' }))
  const merged = rebaseDraft(base, draft, current)
  assert.deepEqual(merged, { date: '2027-01-09', rating: 4, training: 'shortened', symptoms: ['fever', 'nose', 'cough'], note: 'synthetic, longer' })
  // the next save sends the athlete's changes only
  assert.deepEqual(logPatch(current, merged, 'illness'), { rating: 4, note: 'synthetic, longer' })
  // a cleared rating is a change, and so is a symptom taken off; the same taps in another order are not
  assert.equal(rebaseDraft(base, { ...base, rating: null }, current).rating, null)
  assert.deepEqual(rebaseDraft(base, { ...base, symptoms: ['nose'] }, current).symptoms, ['nose'])
  assert.deepEqual(rebaseDraft(base, { ...base, symptoms: ['nose', 'fever'] }, current).symptoms, ['fever', 'nose', 'cough'])
  // space around untouched text is no change
  assert.equal(rebaseDraft(base, { ...base, note: 'synthetic ' }, { ...current, note: 'synthetic, theirs' }).note, 'synthetic, theirs')
  // nothing changed here: the draft is the row as it now is, with lists of its own
  const untouched = rebaseDraft(base, { ...base, symptoms: [...base.symptoms] }, current)
  assert.deepEqual(untouched, current)
  assert.notEqual(untouched.symptoms, current.symptoms)
  // any flat draft: a record's own fields
  assert.deepEqual(
    rebaseDraft({ date: '2027-01-04', side: 'left', label: '' }, { date: '2027-01-04', side: 'left', label: 'Synthetic knee' }, { date: '2027-01-03', side: 'right', label: '' }),
    { date: '2027-01-03', side: 'right', label: 'Synthetic knee' },
  )
})

const stretch = (over = {}) => ({ date: '2026-12-08', day: null, resolved: false, resolved_on: null, last: null, ...over })

test('the stretch a record is in begins `day - 1` days before its last day, never before the record', () => {
  // never came back: its own date
  assert.equal(stretchStart(stretch({ date: '2027-01-04', day: 9 }), TODAY), '2027-01-04')
  // came back two days ago
  assert.equal(stretchStart(stretch({ day: 3 }), TODAY), '2027-01-10')
  // closed: counted to the day it was resolved; one resolved on a day still to come is counted to today
  assert.equal(stretchStart(stretch({ day: 5, resolved: true, resolved_on: '2027-01-08' }), TODAY), '2027-01-04')
  assert.equal(stretchStart(stretch({ day: 5, resolved: true, resolved_on: '2027-02-01' }), TODAY), '2027-01-08')
  // closed without a date: no count, only its own date
  assert.equal(stretchStart(stretch({ resolved: true }), TODAY), '2026-12-08')
  // a count longer than the record's life does not reach before it
  assert.equal(stretchStart(stretch({ date: '2027-01-11', day: 9 }), TODAY), '2027-01-11')
})

test('a new closing is offered no day before the newest row the screen knows of', () => {
  // only the card: the newest rated row, or the first day of the stretch
  assert.equal(closingMin(stretch({ date: '2027-01-04', day: 9, last: { date: '2027-01-10', rating: 2 } }), TODAY), '2027-01-10')
  assert.equal(closingMin(stretch({ day: 3 }), TODAY), '2027-01-10')
  assert.equal(closingMin(stretch({ date: '2027-01-04', day: 9 }), TODAY), '2027-01-04')
  // rows the screen holds: an unrated row or a reopening counts, an older closing does not
  const rows = [{ date: '2027-01-11', kind: 'log' }, { date: '2027-01-09', kind: 'reopened' }, { date: '2027-01-12', kind: 'closed' }]
  assert.equal(closingMin(stretch({ date: '2027-01-04', day: 9, last: { date: '2027-01-10', rating: 2 } }), TODAY, rows), '2027-01-11')
  assert.equal(closingMin(stretch({ date: '2027-01-04', day: 9 }), '2027-01-10', [{ date: '2027-01-10', kind: 'log' }]), '2027-01-10')
})

test('a row is offered only the days the order of its thread allows', () => {
  const open = { date: '2027-01-02', resolved: false, resolved_on: null }
  const shut = { date: '2027-01-02', resolved: true, resolved_on: '2027-01-10' }
  const thread = [
    { id: 1, date: '2027-01-02', kind: 'log' },
    { id: 2, date: '2027-01-04', kind: 'log' },
    { id: 3, date: '2027-01-05', kind: 'closed' },
    { id: 4, date: '2027-01-08', kind: 'reopened' },
    { id: 5, date: '2027-01-09', kind: 'log' },
    { id: 6, date: '2027-01-10', kind: 'closed' },
  ]
  // a day's row: from the record's first day to today, or to the day a closed record was resolved
  assert.deepEqual(rowDays(open, thread.slice(0, 2), 'log', null, TODAY), { min: '2027-01-02', max: TODAY })
  assert.deepEqual(rowDays(shut, thread, 'log', thread[4], TODAY), { min: '2027-01-02', max: '2027-01-10' })
  assert.deepEqual(rowDays({ ...shut, resolved_on: '2027-02-01' }, thread, 'log', thread[4], TODAY), { min: '2027-01-02', max: TODAY })
  // a new reopening: not before the day it was resolved
  assert.deepEqual(rowDays(shut, thread, 'reopened', null, TODAY), { min: '2027-01-10', max: TODAY })
  // an old reopening stays between the closing before it and the closing after it
  assert.deepEqual(rowDays(shut, thread, 'reopened', thread[3], TODAY), { min: '2027-01-05', max: '2027-01-10' })
  // the closing the record stands on: not before its newest row
  assert.deepEqual(rowDays(shut, thread, 'closed', thread[5], TODAY), { min: '2027-01-09', max: TODAY })
  // an older closing: not before the rows written up to it, not after the reopening that followed
  assert.deepEqual(rowDays(shut, thread, 'closed', thread[2], TODAY), { min: '2027-01-04', max: '2027-01-08' })
  // a new closing: not before the newest row or reopening
  assert.deepEqual(rowDays(open, thread.slice(0, 5), 'closed', null, TODAY), { min: '2027-01-09', max: TODAY })
  // a record resolved without a date gives a reopening only the record's own limits
  assert.deepEqual(rowDays({ date: '2027-01-02', resolved: true, resolved_on: null }, thread.slice(0, 2), 'reopened', null, TODAY), { min: '2027-01-02', max: TODAY })
})

const card = (id, date, entry = {}) => ({ entry: { id, date, day: (Date.parse(TODAY) - Date.parse(date)) / 864e5 + 1, resolved: false, resolved_on: null, ...entry }, series: [], ask: null, quiet_days: 0 })
const BODY = { today: TODAY, from: '2026-12-30', open: [card(1, '2027-01-04'), card(2, '2027-01-09')], days: DAYS }

test('a day can be asked about for the records begun by then that have no row for it', () => {
  assert.equal(writtenOn(BODY, 1, '2027-01-11'), true)
  assert.equal(writtenOn(BODY, 2, '2027-01-09'), false)
  assert.equal(writtenOn(BODY, 1, '2027-01-10'), false)
  assert.deepEqual(askable(BODY, '2027-01-11').map((c) => c.entry.id), [])
  assert.deepEqual(askable(BODY, '2027-01-10').map((c) => c.entry.id), [1, 2])
  assert.deepEqual(askable(BODY, '2027-01-09').map((c) => c.entry.id), [2])
  assert.deepEqual(askable(BODY, '2027-01-08').map((c) => c.entry.id), [1])
  // a day before the window: its rows are not here, so nothing is asked about it
  assert.deepEqual(askable({ ...BODY, from: '2027-01-09' }, '2027-01-08').map((c) => c.entry.id), [])
  assert.deepEqual(askable({ ...BODY, from: '2027-01-09' }, '2027-01-10').map((c) => c.entry.id), [1, 2])
  // a note of that day is not a row of the record
  assert.equal(writtenOn({ days: [{ date: TODAY, checkin: null, items: [entryItem(TODAY, 'note', 1)] }] }, 1, TODAY), false)
  // a record that came back today still stood closed yesterday: it is asked about from the day it returned
  const back = { ...BODY, open: [card(3, '2026-12-01', { day: 1 })], days: [] }
  assert.deepEqual(askable(back, '2027-01-11').map((c) => c.entry.id), [])
  assert.deepEqual(askable(back, TODAY).map((c) => c.entry.id), [3])
  assert.equal(morningDue(back, null), false)
})

test('the morning step is shown once a day, and only while yesterday can still be asked about', () => {
  const unwritten = { ...BODY, days: [DAYS[0], DAYS[2]] }
  assert.equal(morningDue(unwritten, null), true)
  assert.equal(morningDue(unwritten, { date: '2027-01-11', state: 'done' }), true)
  assert.equal(morningDue(unwritten, { date: TODAY, state: 'done' }), false)
  assert.equal(morningDue(unwritten, { date: TODAY, state: 'skipped' }), false)
  // yesterday is written for both records
  assert.equal(morningDue(BODY, null), false)
  // nothing is open, or the only record began today
  assert.equal(morningDue({ ...unwritten, open: [] }, null), false)
  assert.equal(morningDue({ ...unwritten, open: [card(3, TODAY)] }, null), false)
  assert.equal(morningDue(null, null), false)
})

test("today's check-in is missing until today's block holds one, whatever else the day or the days before hold", () => {
  assert.equal(morningMissing(BODY), false)
  // no block for today at all, though yesterday's morning is in
  assert.equal(morningMissing({ today: TODAY, days: [DAYS[1], DAYS[2]] }), true)
  // today has rows of its own but no morning
  assert.equal(morningMissing({ today: TODAY, days: [{ date: TODAY, checkin: null, items: [entryItem(TODAY, 'note')] }, DAYS[1]] }), true)
  assert.equal(morningMissing({ today: TODAY, days: [] }), true)
  // nothing is said before the page has loaded
  assert.equal(morningMissing(null), false)
})
