// The synthetic story behind the Body page mocks (preview.mjs --mocks scripts/preview-mocks/body*.mjs):
// one invented runner with a knee that hurt for two weeks, a cold, a tight hamstring, an old
// calf, an Achilles that was over and came back, two notes and a morning check-in every day.
// Nothing here is anybody's data.
//
// It is a small stand-in for the API, not a list of canned answers: rows are kept in memory and
// every answer is built from them the way the contract says (src/api/wellness/types.ts), so one
// story serves every state of the screens (`today` cuts it at a day) and a write changes what
// the next read answers. Reads: GET /wellness/body, /wellness/journal/{id},
// /wellness/journal/closed, /wellness/checkin[/{date}], /wellness/inbox.
// Writes: the journal's entries and rows, the check-in, the inbox marks. A PATCH with a `version`
// that is not the row's answers 409 `stale`; a note that contains "409" forces one, so a screen's
// stale state can be shot without a second device. Anything else is left unmocked on purpose (the
// harness reports it).
//
// The numbers of the rules (scale 0-10, asked after 7 quiet days or 2 rated days at 0, a snooze of
// 7 days, 14 and 28 days of bars) are the specification's; the screens must read them from the
// answers, never from here. So are the rules of time: `day` counts the stretch a record is in
// (since it last came back), the days it stood closed are no empty days, silence is counted from
// the day a row was written when that is later than the day it is about, and a closing stands
// neither before what is written nor out of order with the record's other events.

const SCALE = { min: 0, max: 10 }
const ASK = { silent_days: 7, painfree_days: 2, snooze_days: 7 }
const TRAININGS = ['as_planned', 'felt_it', 'shortened', 'could_not', 'none']
const SYMPTOMS = ['fever', 'throat', 'nose', 'cough', 'stomach', 'fatigue']
const SIDES = ['left', 'right', 'both']
const SITES = ['calf', 'achilles', 'hamstring', 'quad', 'glute', 'hip', 'knee', 'shin', 'foot', 'ITB', 'back']
const COMPOSITE = ['sleep_quality', 'fatigue', 'soreness', 'stress', 'mood']

const utc = (iso) => Date.UTC(Number(iso.slice(0, 4)), Number(iso.slice(5, 7)) - 1, Number(iso.slice(8, 10)))
const shift = (iso, days) => new Date(utc(iso) + days * 86_400_000).toISOString().slice(0, 10)
const apart = (from, to) => Math.round((utc(to) - utc(from)) / 86_400_000)
const stamp = (iso, hour = 7) => `${iso}T${String(hour).padStart(2, '0')}:10:00+01:00`

/** The story, whole. A row is in the account once its day is over; `from` names the day a closing or a reopening was written. */
const STORY = {
  entries: [
    { id: 1, date: '2027-01-04', type: 'injury', area: 'knee', side: 'right', label: 'Koleno, spolja' },
    { id: 2, date: '2027-01-09', type: 'illness', label: 'Prehlada' },
    { id: 3, date: '2027-01-09', type: 'note', note: 'Naporna nedelja na poslu, legao kasno tri večeri zaredom.' },
    { id: 4, date: '2027-01-15', type: 'note', label: 'Masaža', note: 'Masaža. Noge lagane, prvi put posle dve nedelje.' },
    // from before rows existed: closed with the old fields only, no thread
    { id: 5, date: '2026-11-20', type: 'injury', area: 'calf', side: 'left', label: 'List, levi', severity: 2, note: 'Zategao na brzom treningu.', affects_running: true, resolved: true, resolved_on: '2026-12-02' },
    { id: 6, date: '2027-01-06', type: 'injury', area: 'hamstring', side: 'left', only: 'hamstring' },
    // was over after five days, came back a month later
    { id: 7, date: '2026-12-08', type: 'injury', area: 'achilles', side: 'left', only: 'reopened' },
  ],
  rows: [
    [1, '2027-01-04', 6, 'shortened', 'Zabolelo na sedmom kilometru, spolja. Skratio sam trčanje.'],
    [1, '2027-01-05', 5, 'could_not', 'Stepenice su najgore. Nisam trčao.'],
    [1, '2027-01-06', 4, 'none', 'Malo manje boli.'],
    [1, '2027-01-08', 4, 'felt_it', 'Lagana četiri kilometra, zateglo posle.'],
    [1, '2027-01-09', 3, 'felt_it', 'Osetim samo niz stepenice.'],
    [1, '2027-01-10', 2, 'none', 'Skoro ništa. Osetim tek kad čučnem.'],
    [1, '2027-01-11', 2, 'none', 'Zabolelo na trenutak niz stepenice, posle ništa.'],
    [1, '2027-01-12', 1, 'as_planned', 'Jedva se oseti.'],
    [1, '2027-01-13', 0, 'as_planned', 'Danas ne boli.'],
    [1, '2027-01-14', 2, 'felt_it', 'Na četvrtom kilometru, pa stalo.'],
    [1, '2027-01-16', 0, 'as_planned', 'Šest kilometara bez bola.'],
    [1, '2027-01-17', 0, 'as_planned', 'Osam kilometara, ništa.'],
    [2, '2027-01-09', 5, ['throat', 'nose'], 'Grlo grebe, curi nos.'],
    [2, '2027-01-10', 6, ['fever', 'nose'], 'Najgori dan, ceo dan u krevetu. 37,8.'],
    [2, '2027-01-11', 4, ['nose'], 'Nos još curi, bez temperature.'],
    [2, '2027-01-12', 1, [], 'Još malo curi nos.'],
    [2, '2027-01-13', 0, [], null],
    [6, '2027-01-06', 4, 'shortened', 'Zateglo na poslednjem ubrzanju.'],
    [6, '2027-01-07', 4, 'none', null],
    [6, '2027-01-08', 3, 'felt_it', 'Bolje, ali osetim pri istezanju.'],
    [6, '2027-01-09', 3, 'none', null],
    [6, '2027-01-10', 3, 'felt_it', 'Isto kao juče.'],
    [7, '2026-12-08', 4, 'shortened', 'Zateže pri odrazu, skratio sam.'],
    [7, '2026-12-09', 3, 'none', null],
    [7, '2026-12-10', 2, 'felt_it', 'Bolje posle istezanja.'],
    [7, '2026-12-11', 1, 'as_planned', null],
    [7, '2027-01-13', 3, 'none', 'Ukočeno ujutru, popusti kad se razhodam.'],
    [7, '2027-01-14', 2, 'felt_it', 'Lagano, osetim je na uzbrdici.'],
    [7, '2027-01-15', 1, 'as_planned', null],
    [7, '2027-01-16', 0, 'as_planned', 'Ništa.'],
  ],
  events: [
    { entry: 7, kind: 'closed', date: '2026-12-12', from: '2026-12-13', note: 'Tri dana bez trčanja.' },
    { entry: 7, kind: 'reopened', date: '2027-01-12', from: '2027-01-12', rating: 3, training: 'felt_it', note: 'Vratilo se posle dugog trčanja u nedelju.' },
    { entry: 7, kind: 'closed', date: '2027-01-16', from: '2027-01-17', note: 'Led i dva dana odmora.' },
    { entry: 1, kind: 'closed', date: '2027-01-17', from: '2027-01-19', note: 'Pomogla pauza i kraće nizbrdice.' },
    { entry: 2, kind: 'closed', date: '2027-01-13', from: '2027-01-15', note: null },
  ],
}

/** A morning for every day: plausible, fixed numbers (no clock, no random). */
function morning(date, i) {
  const sick = date === '2027-01-10' || date === '2027-01-11'
  const likert = (k) => (sick ? [2, 2, 3, 3, 2 + (i % 2)][k] : [4 - (i % 4 === 3 ? 1 : 0), 3 + (i % 3 === 0 ? 1 : 0), 3 + (i % 2), 4, 4 - (i % 5 === 2 ? 1 : 0)][k])
  const values = Object.fromEntries(COMPOSITE.map((key, k) => [key, likert(k)]))
  return {
    date,
    sleep_s: (sick ? 6 * 60 + 5 + (i % 2) * 35 : 6 * 60 + 50 + ((i * 7) % 4) * 10) * 60,
    ...values,
    motivation: null,
    resting_hr: sick ? 55 + (i % 3) : 51 + (i % 3),
    hrv_rmssd_ms: null,
    weight_kg: Math.round((72.4 + ((i * 3) % 5) / 10 - 0.2) * 10) / 10,
    flags: sick ? { sick: true } : null,
    soreness_sites: null,
    note: null,
    measured: [],
    version: 1,
    updated_at: stamp(date),
  }
}

/**
 * The account as of `today`. `state`: 'story' (everything the story has by then), 'empty' (a new
 * account: this morning's check-in and nothing else). `hamstring` adds the injury nobody wrote
 * about for a week, `reopened` the one that was over and came back. `unwritten`: how many days
 * before today have no rows yet (1 = nothing was written about yesterday, which is what the step
 * after the morning check-in asks about). `morning: false` leaves today's check-in unwritten, so
 * the inbox has its card waiting.
 */
export function createBodyStory({ today = '2027-01-14', state = 'story', hamstring = false, reopened = false, unwritten = 0, morning: checkedIn = true } = {}) {
  const db = { entries: [], rows: [], checkins: new Map(), marks: new Map(), nextEntry: 100, nextRow: 1000 }

  const blankEntry = { area: null, label: null, severity: null, note: null, value: null, resolved: false, resolved_on: null, affects_running: null, imported: false, side: null, ask_after: null }
  if (state === 'story') {
    const wanted = { hamstring, reopened }
    for (const e of STORY.entries) {
      if (e.date > today || (e.only && !wanted[e.only])) continue
      const { only: _only, ...fields } = e
      db.entries.push({ ...blankEntry, client_id: `story-entry-${e.id}`, version: 1, written: e.date, updated_at: stamp(e.date, 20), ...fields })
    }
    // every row is written on the evening of the day it is about
    for (const [entry_id, date, rating, taps, note] of STORY.rows) {
      if (date >= shift(today, -unwritten) || !db.entries.some((e) => e.id === entry_id)) continue
      const illness = Array.isArray(taps)
      db.rows.push({ id: db.nextRow++, entry_id, client_id: `story-row-${entry_id}-${date}`, version: 1, date, kind: 'log', rating, training: illness ? null : taps, symptoms: illness ? taps : [], note, written: date, updated_at: stamp(date, 21) })
    }
    for (const c of STORY.events) {
      const entry = db.entries.find((e) => e.id === c.entry)
      if (!entry || c.from > today) continue
      db.rows.push({ id: db.nextRow++, entry_id: c.entry, client_id: `story-${c.kind}-${c.entry}-${c.date}`, version: 1, date: c.date, kind: c.kind, rating: c.rating ?? null, training: c.training ?? null, symptoms: [], note: c.note, written: c.from, updated_at: stamp(c.from, 8) })
      Object.assign(entry, { resolved: c.kind === 'closed', resolved_on: c.kind === 'closed' ? c.date : null, version: entry.version + 1 })
    }
  }
  const firstMorning = state === 'story' ? '2026-12-20' : today
  for (let d = firstMorning, i = 0; d <= today; d = shift(d, 1), i++) if (d < today || checkedIn) db.checkins.set(d, morning(d, i))

  // ---- the views, as the contract describes them --------------------------------------------

  const tracked = (e) => e.type === 'injury' || e.type === 'illness'
  const rowsOf = (id) => db.rows.filter((r) => r.entry_id === id).sort((a, b) => (a.date === b.date ? a.id - b.id : a.date < b.date ? -1 : 1))
  const later = (a, b) => (b && b > a ? b : a)
  const earlier = (a, b) => (b && b < a ? b : a)
  /** The record's closings and reopenings, newest first. */
  const eventsOf = (id) => rowsOf(id).filter((r) => r.kind !== 'log').sort((a, b) => (a.date === b.date ? b.id - a.id : a.date < b.date ? 1 : -1))
  /** The day the record last came back, or null. */
  const reopenedOn = (id) => eventsOf(id).find((r) => r.kind === 'reopened')?.date ?? null
  /** The record's last day: today while open, the day it was resolved (never after today); null for one closed without a date. */
  const endOf = (e) => (e.resolved ? (e.resolved_on ? later(e.date, earlier(today, e.resolved_on)) : null) : later(e.date, today))
  /** The day a closed record was over, as the rules of order see it. */
  const closedOn = (e) => (e.resolved && e.resolved_on ? endOf(e) : null)
  /** The first day of the stretch the record is in: the day it last came back, else its own date. */
  function stretchStart(e) {
    const back = reopenedOn(e.id)
    const end = endOf(e)
    return back && end && back >= e.date && back <= end ? back : e.date
  }

  function entryView(e) {
    const rows = rowsOf(e.id)
    const rated = rows.filter((r) => r.rating !== null)
    const last = rated.length ? rated[rated.length - 1] : null
    const end = endOf(e)
    return {
      id: e.id, client_id: e.client_id, version: e.version, date: e.date, type: e.type, area: e.area, label: e.label, severity: e.severity, note: e.note, value: e.value,
      resolved: e.resolved, resolved_on: e.resolved_on, affects_running: e.affects_running, imported: e.imported, updated_at: e.updated_at, side: e.side, ask_after: e.ask_after,
      followups: rows.length,
      last: last ? { date: last.date, rating: last.rating } : null,
      day: tracked(e) && end ? Math.max(1, apart(stretchStart(e), end) + 1) : null,
    }
  }
  const refOf = (e) => ({ id: e.id, type: e.type, area: e.area, side: e.side, label: e.label, resolved: e.resolved })

  function rowView(r) {
    const entry = db.entries.find((e) => e.id === r.entry_id)
    const first = rowsOf(r.entry_id)[0]
    return { id: r.id, entry_id: r.entry_id, client_id: r.client_id, version: r.version, date: r.date, kind: r.kind, rating: r.rating, training: r.training, symptoms: [...r.symptoms], note: r.note, opens: r.kind === 'log' && first.id === r.id && r.date === entry.date, updated_at: r.updated_at }
  }

  /** The worst rating of each day, oldest first; a day nobody rated is null. */
  function series(e, days) {
    const end = endOf(e)
    if (!end) return []
    const rows = rowsOf(e.id)
    const start = apart(e.date, end) + 1 > days ? shift(end, -(days - 1)) : e.date
    const out = []
    for (let d = start; d <= end; d = shift(d, 1)) {
      const rated = rows.filter((r) => r.date === d && r.rating !== null).map((r) => r.rating)
      out.push({ date: d, rating: rated.length ? Math.max(...rated) : null })
    }
    return out
  }

  /** Days of silence: since the newest row (or the entry), but never from before the day that was written. */
  function quietDays(e) {
    const rows = rowsOf(e.id)
    const newest = rows[rows.length - 1]
    const about = newest ? later(e.date, newest.date) : e.date
    return Math.max(0, apart(later(about, (newest ?? e).written), today))
  }

  function askOf(e) {
    if (e.resolved || (e.ask_after && e.ask_after > today)) return null
    // the newest rated days, counted from the last reopening on
    const since = reopenedOn(e.id)
    const rated = series(e, 100_000).filter((d) => d.rating !== null && (!since || d.date >= since))
    if (rated.length >= ASK.painfree_days && rated.slice(-ASK.painfree_days).every((d) => d.rating === 0)) return 'painfree'
    return quietDays(e) >= ASK.silent_days ? 'silent' : null
  }

  const offers = () => ({ scale: SCALE, trainings: TRAININGS, symptoms: SYMPTOMS, sides: SIDES })

  function body(from, to) {
    to = to && to <= today ? to : today
    from = from && from <= to ? from : shift(to, -13)
    if (apart(from, to) > 399) from = shift(to, -399)
    const open = db.entries
      .filter((e) => tracked(e) && !e.resolved)
      .map((e) => ({ e, newest: rowsOf(e.id).slice(-1)[0]?.date ?? e.date }))
      .sort((a, b) => (a.newest === b.newest ? b.e.id - a.e.id : a.newest < b.newest ? 1 : -1))
      .map(({ e }) => ({ entry: entryView(e), series: series(e, 14), ask: askOf(e), quiet_days: quietDays(e) }))
    const days = []
    for (let d = to; d >= from; d = shift(d, -1)) {
      const items = []
      for (const r of db.rows.filter((x) => x.date === d).sort((a, b) => a.id - b.id)) {
        items.push({ kind: 'followup', followup: rowView(r), entry: refOf(db.entries.find((e) => e.id === r.entry_id)) })
      }
      for (const e of db.entries.filter((x) => x.date === d).sort((a, b) => a.id - b.id)) {
        if (e.type === 'note' || (tracked(e) && !rowsOf(e.id).some((r) => rowView(r).opens))) items.push({ kind: 'entry', entry: entryView(e) })
      }
      const checkin = db.checkins.get(d)
      if (checkin || items.length) days.push({ date: d, checkin: checkin ? checkinView(checkin) : null, items })
    }
    const older = [...db.checkins.keys()].some((d) => d < from) || db.entries.some((e) => e.date < from) || db.rows.some((r) => r.date < from)
    return { today, from, to, open, days, closed: { count: db.entries.filter((e) => tracked(e) && e.resolved).length }, older, ...offers(), ask: ASK }
  }

  /** The days the record stood closed before it came back: strictly between a closing and the reopening after it. */
  function closedDays(e) {
    const out = new Set()
    let from = null
    for (const r of rowsOf(e.id)) {
      if (r.kind === 'closed') from = r.date
      else if (r.kind === 'reopened' && from !== null) {
        for (let d = shift(from, 1); d < r.date; d = shift(d, 1)) out.add(d)
        from = null
      }
    }
    return out
  }

  function detail(e) {
    const rows = rowsOf(e.id)
    const life = series(e, 100_000)
    const written = new Set(rows.map((r) => r.date))
    const apartDays = closedDays(e)
    const rated = life.filter((d) => d.rating !== null)
    return {
      today,
      entry: entryView(e),
      thread: [...rows].reverse().map(rowView),
      series: series(e, 28),
      stats: {
        // as the API: every log, and a reopening that also says how the day was
        logs: rows.filter((r) => r.kind === 'log' || (r.kind === 'reopened' && (r.rating !== null || r.training !== null || !!r.note || (r.symptoms ?? []).length > 0))).length,
        rated_days: rated.length,
        // days of the record that have no row at all; while it is open, today is still to be
        // written, and the days it stood closed are not days nobody wrote about
        empty_days: life.filter((d) => (e.resolved || d.date < today) && !written.has(d.date) && !apartDays.has(d.date)).length,
        peak: rated.length ? Math.max(...rated.map((d) => d.rating)) : null,
      },
      ask: askOf(e),
      ...offers(),
    }
  }

  function closed() {
    const entries = db.entries
      .filter((e) => tracked(e) && e.resolved)
      .sort((a, b) => (a.resolved_on === b.resolved_on ? b.id - a.id : a.resolved_on === null ? 1 : b.resolved_on === null ? -1 : a.resolved_on < b.resolved_on ? 1 : -1))
    return { today, entries: entries.map(entryView) }
  }

  function checkinView(c) {
    const answered = COMPOSITE.filter((k) => c[k] !== null && c[k] !== undefined).length
    return { ...c, composite: answered === COMPOSITE.length ? COMPOSITE.reduce((sum, k) => sum + c[k], 0) : null, answered, of: COMPOSITE.length, hrv_score: c.hrv_rmssd_ms ? Math.round(20 * Math.log(c.hrv_rmssd_ms) * 10) / 10 : null }
  }

  function registry() {
    const likert = (key, composite, active = true) => ({ key, type: 'likert', min: 1, max: 5, step: 1, unit: null, control: 'segmented', polarity: 'higher_is_better', group: 'wellness', active, in_composite: composite })
    return {
      fields: [
        { key: 'sleep_s', type: 'duration', min: 60, max: 86400, step: 60, unit: 's', control: 'duration', polarity: 'higher_is_better', group: 'wellness', active: true, in_composite: false },
        likert('sleep_quality', true), likert('fatigue', true), likert('soreness', true), likert('stress', true), likert('mood', true), likert('motivation', false, false),
        { key: 'resting_hr', type: 'int', min: 30, max: 110, step: 1, unit: 'bpm', control: 'stepper', polarity: 'lower_is_better', group: 'physiology', active: true, in_composite: false },
        { key: 'hrv_rmssd_ms', type: 'float', min: 5, max: 200, step: 0.1, unit: 'ms', control: 'number', polarity: 'higher_is_better', group: 'physiology', active: true, in_composite: false },
        { key: 'weight_kg', type: 'float', min: 30, max: 250, step: 0.1, unit: 'kg', control: 'number', polarity: null, group: 'physiology', active: true, in_composite: false },
      ],
      flags: ['sick', 'injured', 'travel', 'alcohol', 'altitude', 'heat'],
      soreness_sites: SITES,
      composite: { keys: COMPOSITE, min: 5, max: 25, polarity: 'higher_is_better' },
      rpe: { scale: 'cr10', min: 0, max: 10, anchors: [0, 2, 3, 4, 5, 7, 10] },
      baseline: { days: 30, min_n: 14 },
    }
  }

  function baselines(date) {
    const from = shift(date, -30)
    const to = shift(date, -1)
    const rows = [...db.checkins.values()].filter((c) => c.date >= from && c.date <= to).map(checkinView)
    const out = {}
    for (const key of ['sleep_s', ...COMPOSITE, 'motivation', 'resting_hr', 'hrv_rmssd_ms', 'weight_kg', 'composite']) {
      const values = rows.map((r) => r[key]).filter((v) => v !== null && v !== undefined)
      const n = values.length
      const mean = n ? values.reduce((a, b) => a + b, 0) / n : null
      const sd = n < 2 ? null : Math.sqrt(values.reduce((a, v) => a + (v - mean) ** 2, 0) / n)
      out[key] = { mean: mean === null ? null : Math.round(mean * 100) / 100, sd: sd === null ? null : Math.round(sd * 100) / 100, n, from, to }
    }
    return out
  }

  function checkinDay(date) {
    const c = db.checkins.get(date)
    const view = c ? checkinView(c) : null
    return { date, today, is_today: date === today, is_future: date > today, timezone: 'Europe/Belgrade', prev_date: shift(date, -1), next_date: date >= today ? null : shift(date, 1), registry: registry(), logged: !!view && view.answered > 0, record: view, version: view?.version ?? null, baseline: baselines(date) }
  }

  function inbox() {
    const c = db.checkins.get(today)
    const view = c ? checkinView(c) : null
    const mark = db.marks.get(`checkin/${today}`) ?? null
    const logged = !!view && view.answered > 0
    const checkin = { date: today, logged, answered: view?.answered ?? 0, of: COMPOSITE.length, composite: view?.composite ?? null, sleep_s: view?.sleep_s ?? null, version: view?.version ?? null, done: mark, done_at: mark ? stamp(today, 8) : null, due: !logged && !mark, window: { from: stamp(today, 4), until: stamp(today, 14), open: true, passed: false } }
    const item = { key: `checkin/${today}`, kind: 'checkin', at: checkin.window.from, date: today, needs: logged ? [] : ['checkin'], done: mark, have: { answered: checkin.answered, of: checkin.of } }
    const items = checkin.due ? [{ ...item, done: null }] : []
    return {
      generated_at: stamp(today, 8), date: today, timezone: 'Europe/Belgrade',
      rules: { window_hours: 48, min_moving_s: 600, exclude_commute: true, checkin_hours: [4, 14], cap: 3, backlog_days: 14, figures: ['distance', 'moving_time', 'pace', 'elevation', 'average_heartrate', 'max_heartrate'], figures_shown: 3, sync_behind_hours: 24, window_from: 'activity_start' },
      rpe: registry().rpe, checkin, items, pending: items.length,
      counts: { activities: 0, checkin: items.length, rpe: 0, strength: 0, over_cap: 0 },
      settled: checkin.due ? [] : [{ ...item, done_at: mark ? stamp(today, 8) : null }],
      backlog: { count: 0, days: 14, since: shift(today, -14), sessions: [] },
      freshness: { today, timezone: 'Europe/Belgrade', last_sync_at: stamp(today, 6), last_sync_source: 'garmin', sync_age_days: 0, sync_age_hours: 2, last_activity_date: shift(today, -1), last_activity_age_days: 1, derived_at: stamp(today, 6), metrics_through: today, metrics_age_days: 0, stale: false, reasons: [] },
      caveats: [],
    }
  }

  // ---- writes ----------------------------------------------------------------------------------

  const refuse = (field, code) => ({ status: 422, body: { code: 'invalid', message: 'The given data was invalid.', errors: { [field]: [code] } } })
  const stale = (row, view) => ({ status: 409, body: { code: 'stale', message: 'This row was changed meanwhile.', version: row.version, current: view(row) } })
  const isStale = (row, b) => (b.version !== undefined && b.version !== row.version) || (typeof b.note === 'string' && b.note.includes('409'))
  const text = (v) => (typeof v === 'string' && v.trim() !== '' ? v.trim() : null)

  function addRow(entry, b, clientId) {
    const row = { id: db.nextRow++, entry_id: entry.id, client_id: clientId, version: 1, date: b.date, kind: b.kind ?? 'log', rating: b.rating ?? null, training: b.training ?? null, symptoms: entry.type === 'illness' ? [...(b.symptoms ?? [])] : [], note: text(b.note), written: today, updated_at: stamp(today, 9) }
    db.rows.push(row)
    return row
  }

  /** What a row of this kind may say under this entry; the refusal, or null. */
  function says(entry, kind, f) {
    if (!tracked(entry)) return refuse('entry', 'no_thread')
    const symptoms = (f.symptoms ?? []).length ? f.symptoms : null
    if (kind === 'closed') for (const field of ['rating', 'training']) if (f[field] != null) return refuse(field, 'prohibited')
    if (kind === 'closed' && symptoms) return refuse('symptoms', 'prohibited')
    if (symptoms && entry.type !== 'illness') return refuse('symptoms', 'illness_only')
    if (kind === 'log' && f.rating == null && f.training == null && !symptoms && !text(f.note)) return refuse('followup', 'empty')
    return null
  }

  /** Where a row may stand in time (`row` is the one being moved, null for a new one); the refusal, or null. */
  function dated(entry, kind, date, row) {
    if (date > today) return refuse('date', 'future_date')
    if (date < entry.date) return refuse('date', 'before_start')
    const over = closedOn(entry)
    if (kind === 'log') return over && date > over ? refuse('date', 'after_closed') : null
    if (!row && kind === 'reopened' && over && date < over) return refuse('date', 'before_closed')
    const events = eventsOf(entry.id)
    const at = row ? events.findIndex((e) => e.id === row.id) : -1
    if (kind === 'closed') {
      // the closing the record stands on comes after everything written; an older one after what stands on or before it
      const standing = !row || (at === 0 && entry.resolved)
      const written = rowsOf(entry.id).filter((r) => r.kind !== 'closed' && (standing || r.date <= row.date)).map((r) => r.date).sort().pop()
      if (written && date < written) return refuse('date', 'before_logs')
    }
    const before = events[at + 1]
    const after = at > 0 ? events[at - 1] : null
    if ((before && date < before.date) || (after && date > after.date)) return refuse('date', 'out_of_order')
    return null
  }

  /**
   * An entry's state after one of its closings or reopenings was written, moved or removed: closed
   * by its newest closing unless a reopening came after it. A day's row changes nothing here (a
   * record closed by its own fields has no events and stays closed).
   */
  function settle(entry, row) {
    if (row.kind === 'log') return
    const newest = eventsOf(entry.id)[0]
    const closedNow = newest?.kind === 'closed'
    if (entry.resolved !== closedNow || (closedNow && entry.resolved_on !== newest.date)) {
      Object.assign(entry, { resolved: closedNow, resolved_on: closedNow ? newest.date : null, ask_after: null, version: entry.version + 1, updated_at: stamp(today, 9) })
    }
  }

  function storeEntry(b) {
    const again = db.entries.find((e) => e.client_id === b.client_id)
    if (again) return { status: 200, body: { entry: entryView(again), replayed: true } }
    const date = b.date ?? today
    if (date > today) return refuse('date', 'future_date')
    if (b.resolved_on && b.resolved_on < date) return refuse('resolved_on', 'before_start')
    if (b.resolved_on && b.resolved_on > today) return refuse('resolved_on', 'future_date')
    const entry = { ...blankEntry, id: db.nextEntry++, client_id: b.client_id ?? null, version: 1, date, type: b.type, area: text(b.area), label: text(b.label), note: text(b.note), side: b.side ?? null, severity: b.severity ?? null, affects_running: b.affects_running ?? null, resolved: b.resolved === true, resolved_on: b.resolved === true ? (b.resolved_on ?? null) : null, written: today, updated_at: stamp(today, 9) }
    const first = b.first ?? {}
    const holds = first.rating != null || first.training != null || (first.symptoms ?? []).length > 0 || text(first.note) !== null
    if (holds && !tracked(entry)) return refuse('first', 'no_thread')
    if (holds && (first.symptoms ?? []).length && entry.type !== 'illness') return refuse('first.symptoms', 'illness_only')
    db.entries.push(entry)
    if (holds) addRow(entry, { ...first, date }, `${b.client_id}:1`)
    return { status: 201, body: { entry: entryView(entry), replayed: false } }
  }

  function updateEntry(entry, b) {
    if (isStale(entry, b)) return stale(entry, entryView)
    if (b.type !== undefined && b.type !== entry.type && rowsOf(entry.id).length) return refuse('type', 'has_followups')
    if (b.date !== undefined && b.date > today) return refuse('date', 'future_date')
    const resolvedOn = b.resolved_on !== undefined ? b.resolved_on : entry.resolved_on
    if (resolvedOn && resolvedOn < (b.date ?? entry.date)) return refuse('resolved_on', 'before_start')
    // only a date that is being changed is judged against today and the last reopening
    if (b.resolved_on && b.resolved_on !== entry.resolved_on) {
      if (b.resolved_on > today) return refuse('resolved_on', 'future_date')
      const back = reopenedOn(entry.id)
      if (back && b.resolved_on < back) return refuse('resolved_on', 'before_reopened')
    }
    if (b.ask_after && b.ask_after < today) return refuse('ask_after', 'past_date')
    if (b.date !== undefined && rowsOf(entry.id).some((r) => r.date < b.date)) return refuse('date', 'after_followups')
    for (const key of ['date', 'type', 'side', 'ask_after', 'severity', 'affects_running', 'resolved', 'resolved_on']) if (b[key] !== undefined) entry[key] = b[key]
    for (const key of ['area', 'label', 'note']) if (b[key] !== undefined) entry[key] = text(b[key])
    Object.assign(entry, { version: entry.version + 1, updated_at: stamp(today, 9) })
    return { entry: entryView(entry), replayed: false }
  }

  function storeRow(entry, b) {
    // a key is the user's, not the entry's: one that made a row under another entry makes none here
    const again = db.rows.find((r) => r.client_id === b.client_id)
    if (again && again.entry_id !== entry.id) return refuse('client_id', 'taken')
    if (again) return { status: 200, body: { followup: rowView(again), entry: entryView(entry), replayed: true } }
    const kind = b.kind ?? 'log'
    const refused = says(entry, kind, b) ?? (kind === 'closed' && entry.resolved ? refuse('kind', 'already_closed') : null) ?? (kind === 'reopened' && !entry.resolved ? refuse('kind', 'not_closed') : null) ?? dated(entry, kind, b.date ?? '', null)
    if (refused) return refused
    // a record closed by its own fields gets the closing it never had, so the thread shows it was over before it came back
    const over = closedOn(entry)
    if (kind === 'reopened' && over && eventsOf(entry.id)[0]?.kind !== 'closed') addRow(entry, { kind: 'closed', date: over }, null)
    const row = addRow(entry, b, b.client_id)
    settle(entry, row)
    return { status: 201, body: { followup: rowView(row), entry: entryView(entry), replayed: false } }
  }

  function updateRow(entry, row, b) {
    if (isStale(row, b)) return stale(row, rowView)
    if (b.kind !== undefined && b.kind !== row.kind) return refuse('kind', 'immutable')
    const refused = says(entry, row.kind, { ...row, ...b }) ?? (b.date !== undefined && b.date !== row.date ? dated(entry, row.kind, b.date, row) : null)
    if (refused) return refused
    for (const key of ['date', 'rating', 'training']) if (b[key] !== undefined) row[key] = b[key]
    if (b.symptoms !== undefined) row.symptoms = [...b.symptoms]
    if (b.note !== undefined) row.note = text(b.note)
    Object.assign(row, { version: row.version + 1, updated_at: stamp(today, 9) })
    settle(entry, row)
    return { followup: rowView(row), entry: entryView(entry) }
  }

  function destroyRow(entry, row) {
    const events = rowsOf(entry.id).filter((r) => r.kind !== 'log')
    if (row.kind !== 'log' && events[events.length - 1]?.id !== row.id) return refuse('followup', 'not_newest_event')
    db.rows = db.rows.filter((r) => r.id !== row.id)
    settle(entry, row)
    return { followup: null, entry: entryView(entry) }
  }

  function putCheckin(date, b) {
    if (date > today) return refuse('date', 'future_date')
    const had = db.checkins.get(date)
    const row = had ?? { date, sleep_s: null, sleep_quality: null, fatigue: null, soreness: null, stress: null, mood: null, motivation: null, resting_hr: null, hrv_rmssd_ms: null, weight_kg: null, flags: null, soreness_sites: null, note: null, measured: [], version: 0, updated_at: null }
    const number = (v) => (v === null || v === '' ? null : Number(String(v).replace(',', '.')))
    for (const key of [...COMPOSITE, 'motivation', 'sleep_s']) if (b[key] !== undefined) row[key] = b[key]
    for (const key of ['resting_hr', 'hrv_rmssd_ms', 'weight_kg']) if (b[key] !== undefined) row[key] = number(b[key])
    if (b.sleep !== undefined) {
      const m = /^(\d{1,2})[:h](\d{1,2})$/.exec(String(b.sleep ?? '').trim())
      row.sleep_s = m ? (Number(m[1]) * 60 + Number(m[2])) * 60 : b.sleep ? Math.round(number(b.sleep) * 3600) : null
    }
    if (b.flags !== undefined) row.flags = b.flags === null ? null : Object.fromEntries(Object.entries({ ...(row.flags ?? {}), ...b.flags }).filter(([, v]) => v !== null))
    if (b.note !== undefined) row.note = text(b.note)
    Object.assign(row, { version: row.version + 1, updated_at: stamp(today, 8) })
    db.checkins.set(date, row)
    return { status: had ? 200 : 201, body: { ...checkinDay(date), written: { date, version: row.version, created: !had } } }
  }

  // ---- the router ------------------------------------------------------------------------------

  return function answer(method, url, b) {
    const { pathname, searchParams } = new URL(url, 'http://preview')
    const path = pathname.replace(/^\/api\/v1/, '')
    const missing = { status: 404, body: { message: 'Not found.' } }
    let m

    if (method === 'GET' && path === '/wellness/body') return body(searchParams.get('from'), searchParams.get('to'))
    if (method === 'GET' && path === '/wellness/journal/closed') return closed()
    if (method === 'GET' && path === '/wellness/inbox') return inbox()
    if (method === 'GET' && path === '/wellness/checkin') return checkinDay(today)
    if ((m = /^\/wellness\/checkin\/(\d{4}-\d{2}-\d{2})$/.exec(path))) {
      if (method === 'GET') return checkinDay(m[1])
      if (method === 'PUT') return putCheckin(m[1], b ?? {})
    }
    if ((m = /^\/wellness\/inbox\/(checkin|activity)\/([^/]+)$/.exec(path))) {
      const key = `${m[1]}/${m[2]}`
      if (method === 'PUT') {
        db.marks.set(key, b?.state ?? 'saved')
        return { mark: { key, state: db.marks.get(key), closed_at: stamp(today, 8) }, inbox: inbox() }
      }
      if (method === 'DELETE') {
        db.marks.delete(key)
        return { reopened: true, key, inbox: inbox() }
      }
    }
    if (path === '/wellness/journal') {
      if (method === 'POST') return storeEntry(b ?? {})
    }
    if ((m = /^\/wellness\/journal\/(\d+)$/.exec(path))) {
      const entry = db.entries.find((e) => e.id === Number(m[1]))
      if (!entry) return missing
      if (method === 'GET') return detail(entry)
      if (method === 'PATCH') return updateEntry(entry, b ?? {})
      if (method === 'DELETE') {
        db.entries = db.entries.filter((e) => e.id !== entry.id)
        db.rows = db.rows.filter((r) => r.entry_id !== entry.id)
        return { deleted: entry.id }
      }
    }
    if ((m = /^\/wellness\/journal\/(\d+)\/followups(?:\/(\d+))?$/.exec(path))) {
      const entry = db.entries.find((e) => e.id === Number(m[1]))
      if (!entry) return missing
      if (method === 'POST' && !m[2]) return storeRow(entry, b ?? {})
      const row = db.rows.find((r) => r.id === Number(m[2]) && r.entry_id === entry.id)
      if (!row) return missing
      if (method === 'PATCH') return updateRow(entry, row, b ?? {})
      if (method === 'DELETE') return destroyRow(entry, row)
    }
    return undefined
  }
}
