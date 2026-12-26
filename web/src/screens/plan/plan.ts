import { useI18n } from 'vue-i18n'
import type { PlanActivity, PlanDay, PlanDayActivity, PlanSession, PlanWeek, SessionStatus, WeekKind } from '../../api/plans'
import type { IconName, Tone, WeekDay } from '../../components/ui'
import { OutboxRejected } from '../../lib/outbox'
import { date, dateWeekday, distance, duration, num, pace, toDate, weekday } from '../../lib/format'
import { planDayLook, type DayActivity } from '../../lib/planDay'
import { isFoot, sportIcon, sportName, sportTone } from '../../lib/sport'

/**
 * Pure helpers of Plan and Season. Nothing here makes a number up: a dose the
 * plan does not give is null (the dash), a dash load is never a zero, and no function returns an
 * adherence percentage - plan against actual is counts, plus a session's own figures beside what
 * was planned, with the direction said in words. `unknown` (the watch has not synced past the day)
 * is never drawn as missed, and "missed" is said neutrally ("not done").
 */

/** A week's kind as a tone (the season chart's bands, the kind chips): the theme holds no kind of its own. */
const KIND_TONE: Record<WeekKind, Tone> = {
  build: 'fitness',
  deload: 'recovery',
  peak: 'fatigue',
  taper: 'form',
  race: 'prediction',
  recovery: 'recovery',
  ceiling: 'time',
}
export function kindTone(kind: string | null | undefined): Tone | undefined {
  return kind && kind in KIND_TONE ? KIND_TONE[kind as WeekKind] : undefined
}

export function capital(text: string): string {
  return text ? text.charAt(0).toLocaleUpperCase() + text.slice(1) : text
}

export function shiftDays(iso: string, by: number): string {
  const at = toDate(iso)
  if (!at) return iso
  at.setDate(at.getDate() + by)
  return `${at.getFullYear()}-${String(at.getMonth() + 1).padStart(2, '0')}-${String(at.getDate()).padStart(2, '0')}`
}

/** Whole days from a to b (local dates). */
function daysBetween(a: string, b: string): number {
  const x = toDate(a)
  const y = toDate(b)
  if (!x || !y) return 0
  return Math.round((y.getTime() - x.getTime()) / 86_400_000)
}

/** "Mon" for a strip or a day column (the short weekday without its full stop). */
export function shortDay(iso: string): string {
  return capital(weekday(iso)).replace(/\.$/, '')
}

/** A write the server refused: the 422 codes by field, or 409 stale. */
export function refusal(error: unknown): { codes: string[]; fields: Record<string, string[]>; stale: boolean } {
  if (!(error instanceof OutboxRejected)) return { codes: [], fields: {}, stale: false }
  const data = (error.error.data ?? {}) as { errors?: Record<string, string[]> }
  const fields = data.errors && typeof data.errors === 'object' ? data.errors : {}
  return { codes: Object.values(fields).flat(), fields, stale: error.error.status === 409 }
}

const isRest = (s: Pick<PlanSession, 'is_rest' | 'sport_type'>) => s.is_rest || s.sport_type === 'Rest'
export { isRest }

/** Planned km the same way on every plan screen: whole when whole, else one decimal ("45", "41.5"). */
export function plannedKm(m: number): string {
  return distance(m, m % 1000 === 0 ? 0 : 1)
}

/** The words every plan screen uses. */
export function usePlanWords() {
  const { t, te, locale } = useI18n()
  const sport = (s: string | null | undefined) => sportName(t, te, s)

  /** "8–10 km", "do 8 km" (a ceiling), "60–90 min" - the plan's own dose, null when it gives none. */
  function dose(s: Pick<PlanSession, 'distance_min_m' | 'distance_max_m' | 'duration_min_s' | 'duration_max_s' | 'is_ceiling' | 'dose_text'>): string | null {
    const km = plannedKm
    const lo = s.distance_min_m
    const hi = s.distance_max_m
    if (lo !== null || hi !== null) {
      if (s.is_ceiling || lo === null) return t('plan.dose.ceiling', { v: `${km((hi ?? lo)!)} km` })
      if (hi === null || hi === lo) return `${km(lo)} km`
      return `${km(lo)}–${km(hi)} km`
    }
    const dlo = s.duration_min_s
    const dhi = s.duration_max_s
    if (dlo !== null || dhi !== null) {
      const m = (x: number) => num(x / 60, 0)
      if (s.is_ceiling || dlo === null) return t('plan.dose.ceiling', { v: `${m((dhi ?? dlo)!)} min` })
      if (dhi === null || dhi === dlo) return `${m(dlo)} min`
      return `${m(dlo)}–${m(dhi)} min`
    }
    return null
  }

  /**
   * The session's short name from the server ("Tempo 3 × 12 min", API "Workout"), else its title
   * without Markdown or the closing full stop; a rest day without either says rest.
   */
  function title(s: Pick<PlanSession, 'title' | 'dose_text' | 'sport_type' | 'is_rest'> & { name?: string | null }): string {
    const text = (s.name ?? plainMarkdown(s.title ?? s.dose_text ?? '')).trim().replace(/\.$/, '')
    if (text) return text
    return isRest(s) ? t('plan.rest') : sport(s.sport_type)
  }

  function status(s: SessionStatus | null | undefined): string {
    return t(`plan.status.${s ?? 'pending'}`)
  }

  function kind(k: string | null | undefined): string | null {
    return k && te(`plan.kind.${k}`) ? t(`plan.kind.${k}`) : null
  }

  /** When a day is, in words: Today, Tomorrow, Yesterday, or "Sat 14 Nov". */
  function when(iso: string, today: string): string {
    const d = daysBetween(today, iso)
    if (d === 0) return t('plan.day.today')
    if (d === 1) return t('plan.day.tomorrow')
    if (d === -1) return t('plan.day.yesterday')
    return capital(dateWeekday(iso))
  }

  /** One activity's figures on one line: 11.6 km · 5:16 /km · 1:01:30. */
  function figures(a: Pick<PlanActivity, 'sport_type' | 'distance_m' | 'moving_time_s' | 'load'>, withLoad = false): string {
    const parts: string[] = []
    if (a.distance_m !== null) parts.push(`${distance(a.distance_m)} km`)
    if (isFoot(a.sport_type) && a.distance_m && a.moving_time_s) parts.push(`${pace(a.moving_time_s / (a.distance_m / 1000))} /km`)
    if (a.moving_time_s !== null) parts.push(duration(a.moving_time_s))
    if (withLoad && a.load !== null) parts.push(t('plan.figure.load', { v: num(a.load, 0) }))
    return parts.join(' · ')
  }

  /**
   * What happened against what was asked, in words and the session's own numbers (never a
   * percentage): "11.6 km of 10 km planned · more than planned", "78 min · inside 60–90 min".
   */
  function comparison(s: PlanSession): string | null {
    const a = s.actual
    if (!a || s.basis === 'none') return null
    const asked = dose(s)
    let got: string | null = null
    if (s.basis === 'distance' && a.distance_m !== null) got = `${distance(a.distance_m)} km`
    if (s.basis === 'duration' && a.moving_time_s !== null) got = `${num(a.moving_time_s / 60, 0)} min`
    if (s.basis === 'load' && a.load !== null) got = t('plan.figure.load', { v: num(a.load, 0) })
    if (!got) return null
    const plannedLoad = s.load_planned !== null ? num(s.load_planned, 0) : null
    const of = s.basis === 'load' ? (plannedLoad ? t('plan.compare.ofLoad', { v: plannedLoad }) : null) : asked ? t('plan.compare.of', { v: asked }) : null
    let word: string | null = null
    if (s.range_note) word = t(`plan.compare.range.${s.range_note}`)
    else if (s.is_ceiling) word = t(`plan.compare.ceiling.${s.direction === 'over' ? 'over' : 'within'}`)
    else if (s.distance_min_m !== null && s.distance_max_m !== null && s.distance_min_m !== s.distance_max_m && s.basis === 'distance') word = t('plan.compare.inBand')
    else if (s.duration_min_s !== null && s.duration_max_s !== null && s.duration_min_s !== s.duration_max_s && s.basis === 'duration') word = t('plan.compare.inBand')
    else if (s.direction) word = t(`plan.compare.dir.${s.direction}`)
    return [got, of, word].filter(Boolean).join(' · ')
  }

  /** The lines under a session in full: what became of it, said plainly (describe, never scold). */
  function outcome(s: PlanSession, today: string): string[] {
    const out: string[] = []
    switch (s.status) {
      case 'done':
      case 'moved': {
        const c = comparison(s)
        if (c) out.push(c)
        if (s.day_offset > 0) out.push(t('plan.outcome.later', { n: s.day_offset }, s.day_offset))
        if (s.day_offset < 0) out.push(t('plan.outcome.earlier', { n: -s.day_offset }, -s.day_offset))
        if (s.estimator_mismatch) out.push(t('plan.outcome.estimator'))
        break
      }
      case 'skipped':
        out.push(s.skip_reason ? t('plan.outcome.skipped', { reason: t(`plan.skip.${s.skip_reason}`) }) : t('plan.status.skipped'))
        if (s.skip_note) out.push(s.skip_note)
        break
      case 'missed':
        out.push(t('plan.outcome.missed'))
        break
      case 'unknown':
        out.push(t('plan.outcome.unknown'))
        break
      case 'honoured':
        out.push(t('plan.outcome.honoured'))
        break
      case 'deviation':
        for (const r of s.rest_runs) out.push(t('plan.outcome.restRun', { what: figures(r) }))
        break
      default:
        if (s.open && s.window_closes) out.push(t('plan.outcome.open', { date: date(s.window_closes) }))
        else if (s.date < today && !isRest(s)) out.push(t('plan.outcome.open', { date: date(s.window_closes ?? s.date) }))
    }
    if (s.planned_date && s.planned_date !== s.date) out.push(t('plan.outcome.movedFrom', { date: capital(dateWeekday(s.planned_date)) }))
    return out
  }

  /** What was done, in the session's own measure: "did 11.6 km", "did 78 min". */
  function did(s: PlanSession): string | null {
    const a = s.actual
    if (!a || isRest(s)) return null
    if (s.basis === 'duration' && a.moving_time_s !== null) return t('plan.didMin', { v: num(a.moving_time_s / 60, 0) })
    if (a.distance_m !== null && (s.basis === 'distance' || isFoot(s.sport_type))) return t('plan.didKm', { v: num(a.distance_m / 1000, 1) })
    if (a.moving_time_s !== null) return t('plan.didMin', { v: num(a.moving_time_s / 60, 0) })
    return null
  }

  /** A day's activities done for a session planned on another day, as list rows: "For: Sun 14 Jun · 11.6 km · 1:01:30" (which day first: a phone cuts the end). */
  function elsewhere(day: PlanDay | null | undefined) {
    return countedElsewhere(day).map((a) => ({
      id: a.activity_id,
      title: a.name ?? sport(a.sport_type),
      sub: [a.counted_for ? t('plan.elsewhere.for', { date: capital(dateWeekday(a.counted_for.date)) }) : null, figures(a)].filter(Boolean).join(' · '),
      icon: sportIcon(a.sport_type),
      tone: sportTone(a.sport_type),
    }))
  }

  return { t, te, locale, sport, dose, title, status, kind, when, figures, comparison, outcome, did, elsewhere }
}

/** A session's look in `.mp-session`: the state, never a score. */
export function sessionState(s: PlanSession, today: string): 'planned' | 'today' | 'done' | 'missed' | 'moved' | 'skipped' | 'unknown' | 'rest' {
  if (isRest(s)) return 'rest'
  switch (s.status) {
    case 'done':
      return 'done'
    case 'moved':
      return 'moved'
    case 'skipped':
      return 'skipped'
    case 'missed':
      return 'missed'
    case 'unknown':
      return 'unknown'
    default:
      return s.date <= today && (s.date_end ?? s.date) >= today ? 'today' : 'planned'
  }
}

export function sessionIcon(s: Pick<PlanSession, 'sport_type' | 'is_rest'>): IconName {
  return isRest(s) ? 'duotone-moon' : sportIcon(s.sport_type)
}
export function sessionTone(s: Pick<PlanSession, 'sport_type' | 'is_rest'>): Tone {
  return isRest(s) ? 'recovery' : sportTone(s.sport_type)
}

/** The status chip's tone: a word with a quiet colour, never red. */
export function statusTone(s: SessionStatus | null | undefined): 'ok' | 'info' | undefined {
  if (s === 'done' || s === 'honoured') return 'ok'
  if (s === 'moved' || s === 'unknown') return 'info'
  return undefined
}

/** The minutes a session shows on its right: what it took, else what is planned ("~50"). */
export function sessionMinutes(s: PlanSession): string | undefined {
  if (isRest(s)) return undefined
  if (s.actual?.moving_time_s) return num(s.actual.moving_time_s / 60, 0)
  const m = s.duration_max_s ?? s.duration_min_s
  return m !== null ? num(m / 60, 0) : undefined
}

/**
 * The day strip: planned against done per day, in the theme's states, from the sessions' own
 * statuses (lib/planDay.ts, the mapping the strip on Today uses too). A session moved by hand leaves an
 * arrow on the day it was first planned, into another week too (`week.moved_out`).
 */
export function stripDays(week: PlanWeek, selected: string | null, byId: Map<number, PlanSession>): WeekDay[] {
  const movedFrom = new Map<string, string>()
  for (const s of week.sessions) if (s.planned_date && s.planned_date !== s.date) movedFrom.set(s.planned_date, s.date)
  for (const m of week.moved_out ?? []) movedFrom.set(m.planned_date, m.to_date)

  return week.days.map((day) => {
    const sessions = day.session_ids.map((id) => byId.get(id)).filter((s): s is PlanSession => !!s)
    const look = planDayLook(
      {
        date: day.date,
        isToday: day.state === 'today',
        work: sessions.filter((s) => !isRest(s)).map((s) => ({ status: s.status, dayOffset: s.day_offset, byHandDays: s.moved_by_hand_days })),
        acts: dayActivities(day),
        movedTo: movedFrom.get(day.date) ?? null,
        plannedDose: plannedShort(day),
      },
      shortDay,
    )
    return { key: day.date, name: shortDay(day.date), selected: day.date === selected, ...look }
  })
}

/**
 * Every activity that happened on a day, as the server attributes it (`day.activities`): whichever
 * session of the block took it - last week's Sunday run done here by flex included - or none. The
 * same list, with the same `session_id`, the strip on Today reads.
 */
function dayActivities(day: PlanDay): DayActivity[] {
  return day.activities.map((a) => ({ sport_type: a.sport_type, distance_m: a.distance_m, moving_time_s: a.moving_time_s, planned: a.session_id !== null }))
}

/** A day's activities that counted for a session planned on another day (by flex, or for another week's session). */
function countedElsewhere(day: PlanDay | null | undefined): PlanDayActivity[] {
  if (!day) return []
  return day.activities.filter((a) => a.session_id !== null && !day.session_ids.includes(a.session_id))
}
/** The planned dose for the strip's dot: km (the top of a range), else minutes. */
function plannedShort(day: PlanDay): string | null {
  const m = day.planned_distance_max_m ?? day.planned_distance_min_m
  if (m !== null && m > 0) return plannedKm(m)
  if (day.planned_duration_max_s !== null && day.planned_duration_max_s > 0) return `${num(day.planned_duration_max_s / 60, 0)}′`
  return null
}

/** The plan's prose as plain text (headings, emphasis and quote marks dropped; it stays prose). */
export function plainMarkdown(md: string | null | undefined): string {
  return (md ?? '')
    .split('\n')
    .map((line) => line.replace(/^\s{0,3}(#{1,6}\s+|>\s?)/, '').replace(/\*\*|__|`/g, '').replace(/^\s*[-*]\s+/, '• '))
    .join('\n')
    .replace(/\n{3,}/g, '\n\n')
    .trim()
}

/** A week's notes without the purpose line it opens with (shown on its own). */
export function weekNotes(week: Pick<PlanWeek, 'notes_md' | 'purpose'>): string {
  const text = plainMarkdown(week.notes_md)
  if (!week.purpose) return text
  const purpose = week.purpose.trim()
  return text
    .split('\n')
    .filter((line) => line.trim() !== purpose)
    .join('\n')
    .trim()
}
