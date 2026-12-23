import type { DraftSession, DraftWeek, PlanDraftProposal } from '../../api/ai'
import type { Tone } from '../../components/ui'
import { date, dateSpan, num } from '../../lib/format'
import { sportTone } from '../../lib/sport'
import { kindTone, plannedKm, shiftDays, shortDay, usePlanWords } from '../plan/plan'

/** The sport whose name stands for a tone in the table's legend: every run is one colour. */
const TONE_SPORT: Record<string, string> = { run: 'Run', hike: 'Hike', walk: 'Walk', ride: 'Ride', strength: 'WeightTraining' }

/**
 * A plan draft in words, chips and bars (CoachPlanDraft): its figures, the season, every week with
 * its days. A plan is measured the way it is written, in kilometres or in time: whichever most of
 * its sessions give. A week that gives neither is a dash and an empty bar, never zero. Nothing here
 * talks to the server.
 */
export function useDraftWords() {
  const w = usePlanWords()
  const { t } = w

  const km = (m: number): string => `${plannedKm(m)} km`
  /** "45 min", "2 h", "5 h 05": minutes up to an hour and a half, hours after that. */
  function time(s: number, hoursFrom = 100): string {
    const all = Math.round(s / 60)
    if (all < hoursFrom) return `${num(all)} min`
    return all % 60 === 0 ? `${num(all / 60)} h` : `${num(Math.floor(all / 60))} h ${String(all % 60).padStart(2, '0')}`
  }

  /** A dose as short as it is still clear: "8 km", "6–8 km", "≤ 8 km", "2 h 30". Null when none is given. */
  function dose(s: DraftSession): string | null {
    const range = (lo: number | null, hi: number | null, one: (x: number) => string, unit: string): string | null => {
      const top = hi ?? lo
      if (top === null) return null
      if (s.is_ceiling || lo === null) return `≤ ${one(top)}`
      if (lo === top) return one(top)
      const [a, b] = [one(lo), one(top)]
      return a.endsWith(unit) && b.endsWith(unit) ? `${a.slice(0, -unit.length)}–${b}` : `${a} – ${b}`
    }
    return range(s.distance_min_m, s.distance_max_m, km, ' km') ?? range(s.duration_min_s, s.duration_max_s, (x) => time(x), ' min')
  }
  const name = (s: DraftSession): string => w.title({ title: s.name, dose_text: s.dose, sport_type: s.sport_type, is_rest: false })

  function sub(p: PlanDraftProposal): string {
    const d = p.payload.draft
    const out = [t('coach.draft.weeks', { n: d.weeks.length }, d.weeks.length), dateSpan(d.start_date, d.end_date)]
    if (d.race) out.push(t('coach.draft.race', { name: d.race.name, date: date(d.race.date) }))
    return out.join(' · ')
  }

  type Draft = PlanDraftProposal['payload']['draft']
  const training = (d: Draft): DraftSession[] => d.weeks.flatMap((x) => x.sessions).filter((s) => s.date !== d.race?.date)
  /** What this plan is measured in; null when no session gives a dose. */
  function measure(d: Draft) {
    const all = training(d)
    const [far, long] = [all.filter((s) => s.distance_max_m !== null).length, all.filter((s) => s.duration_max_s !== null).length]
    if (far + long === 0) return null
    return far >= long
      ? { key: 'distance' as const, week: (x: DraftWeek) => x.distance_m, one: (s: DraftSession) => s.distance_max_m, text: km }
      : { key: 'time' as const, week: (x: DraftWeek) => x.duration_s, one: (s: DraftSession) => s.duration_max_s, text: (v: number) => time(v, 60) }
  }

  /** The plan's figures at a glance: how often, the biggest week, the longest session. */
  function facts(d: Draft) {
    const out: { key: string; label: string; value: string; sub?: string }[] = []
    // a week cut short by the plan's first or last day says nothing about the usual one
    const whole = d.weeks.filter((x) => shiftDays(x.start_date, 6) === x.end_date)
    const counts = (whole.length ? whole : d.weeks).map((x) => x.sessions.length)
    const [lo, hi] = [Math.min(...counts), Math.max(...counts)]
    out.push({ key: 'often', label: t('coach.draft.fact.often'), value: lo === hi ? num(hi) : `${num(lo)}–${num(hi)}` })
    const m = measure(d)
    if (!m) return out
    const top = d.weeks.reduce((a, b) => ((m.week(b) ?? 0) > (m.week(a) ?? 0) ? b : a))
    if (m.week(top) !== null) out.push({ key: 'top', label: t('coach.draft.fact.top'), value: m.text(m.week(top)!), sub: t('coach.draft.week', { n: top.index }) })
    const longest = training(d).reduce<DraftSession | null>((a, b) => ((m.one(b) ?? 0) > (a ? (m.one(a) ?? 0) : 0) ? b : a), null)
    if (longest) out.push({ key: 'long', label: t('coach.draft.fact.long'), value: m.text(m.one(longest)!), sub: date(longest.date) })
    return out
  }

  /** A bar a week; undefined when no week gives a figure. */
  function season(d: Draft) {
    const m = measure(d)
    const top = m ? Math.max(0, ...d.weeks.map((x) => m.week(x) ?? 0)) : 0
    if (!m || top === 0) return undefined
    const legend = new Map<string, { key: string; label: string; tone?: Tone }>()
    for (const x of d.weeks) if (x.kind && !legend.has(x.kind)) legend.set(x.kind, { key: x.kind, label: w.kind(x.kind) ?? x.kind, tone: kindTone(x.kind) })
    const label = t(`coach.draft.season.${m.key}`)
    return {
      label,
      aria: `${label}: ${d.weeks.map((x) => (m.week(x) === null ? '—' : m.text(m.week(x)!))).join(', ')}`,
      bars: d.weeks.map((x) => ({ key: String(x.index), value: m.week(x) === null ? null : m.week(x)! / top, tone: kindTone(x.kind) ?? ('volume' as const) })),
      legend: [...legend.values()],
    }
  }

  const weekTitle = (x: DraftWeek): string => x.title ?? w.kind(x.kind) ?? t('coach.draft.week', { n: x.index })

  /** The table of MpPlanWeeks: its columns, its rows and what the chips' colours are. */
  function table(d: Draft) {
    const m = measure(d)
    const week = (from: string) => [0, 1, 2, 3, 4, 5, 6].map((n) => shiftDays(from, n))
    const isRace = (s: DraftSession) => s.date === d.race?.date
    const tone = (s: DraftSession): Tone => (isRace(s) ? 'prediction' : sportTone(s.sport_type))
    const legend = new Map<string, { key: string; label: string; tone?: Tone; strong?: boolean }>()
    for (const s of d.weeks.flatMap((x) => x.sessions).filter((s) => !isRace(s))) {
      const k = tone(s)
      const sport = TONE_SPORT[k] ?? s.sport_type
      if (!legend.has(sport)) legend.set(sport, { key: sport, label: w.sport(sport), tone: k })
    }
    const key = training(d).find((s) => s.is_key)
    if (key) legend.set('key', { key: 'key', label: t('coach.draft.keyOne'), tone: tone(key), strong: true })
    if (d.race && d.weeks.some((x) => x.sessions.some(isRace))) legend.set('race', { key: 'race', label: w.kind('race') ?? d.race.name, tone: 'prediction', strong: true })

    return {
      days: week(d.weeks[0]?.first_day ?? d.start_date).map(shortDay),
      legend: [...legend.values()],
      weeks: d.weeks.map((x) => {
        const figures = [
          { key: 'distance', text: x.distance_m === null ? null : km(x.distance_m) },
          { key: 'time', text: x.duration_s === null ? null : time(x.duration_s, 60) },
        ].filter((f) => f.text !== null)
        const [first, second] = figures.sort((a, b) => Number(b.key === m?.key) - Number(a.key === m?.key))
        const span = dateSpan(x.start_date, x.end_date)
        const said = x.sessions.map((s) => [shortDay(s.date), name(s), dose(s)].filter(Boolean).join(' '))
        return {
          key: x.index,
          title: weekTitle(x),
          sub: span,
          mark: x.changed ? t('coach.draft.changed') : undefined,
          tone: kindTone(x.kind) ?? ('volume' as const),
          sum: first?.text ?? null,
          // the race is not in the sum
          note: [second?.text, x.sessions.some(isRace) ? t('coach.draft.plusRace') : null].filter(Boolean).join(' ') || undefined,
          label: [`${t('coach.draft.week', { n: x.index })}: ${weekTitle(x)}`, span, x.changed ? t('coach.draft.changed') : null, first?.text, ...said].filter(Boolean).join(', '),
          days: week(x.first_day).map((day) => ({
            key: day,
            out: day < d.start_date || day > d.end_date,
            chips: x.sessions
              .filter((s) => s.date === day)
              .map((s) => ({ key: s.key, text: dose(s) ?? w.sport(s.sport_type), tone: tone(s), strong: s.is_key || isRace(s) })),
          })),
          purpose: x.purpose ?? undefined,
          rows: x.sessions.map((s) => ({
            key: s.key,
            day: shortDay(s.date),
            name: [name(s), s.is_key && !isRace(s) ? t('coach.proposal.key') : null].filter(Boolean).join(' · '),
            detail: [s.start_time, s.detail].filter(Boolean).join(' · ') || undefined,
            dose: dose(s),
            tone: tone(s),
          })),
        }
      }),
    }
  }

  /** What accepting does to the plans already on file, said before it happens. */
  function neighbours(p: PlanDraftProposal): string[] {
    const c = p.plan_check
    if (!c) return []
    const out: string[] = []
    if (c.replaces) out.push(t('plan.import.replaces.text', { title: c.replaces.title }))
    for (const o of c.overlaps) out.push(t('coach.draft.overlap', { title: o.title, span: dateSpan(o.start_date, o.end_date) }))
    if (c.shown && !c.shown.this) out.push(t('plan.import.shown.other', { title: c.shown.title }))
    return out
  }

  return { t, sub, facts, season, table, neighbours }
}
