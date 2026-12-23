import { useI18n } from 'vue-i18n'
import type {
  AiEffort,
  AiModel,
  AiSettingsPayload,
  MealPlanChange,
  MealPlanEntryValues,
  MessageBlock,
  PlanSessionValues,
  ChangeProposal,
  ToolBlock,
  TrainingPlanChange,
} from '../../api/ai'
import type { DiaryPayload } from '../../api/nutrition'
import type { TodayPayload } from '../../api/training'
import type { ProposalChange, ToolChip } from '../../components/ui'
import { parseDose } from '../../lib/dose'
import { dateWeekday, isoDay, num, time, toDate } from '../../lib/format'
import { plainLine } from '../../lib/markdown'
import { sportName } from '../../lib/sport'
import { usePlanWords } from '../plan/plan'

/**
 * The coach chat's words (Trener): what each tool call is called while it
 * runs and after, why a run failed in plain words and what the athlete can do about it, the model
 * picker's label, a proposal's changes as a diff, and the empty screen's questions drawn from the
 * athlete's own situation. Nothing here talks to the server.
 */

/** The app tools the coach can call (App\Domain\Ai\Tools); any other name reads as "podaci". */
const TOOLS = [
  'athlete_profile', 'training_today', 'activities', 'activity', 'stats', 'readiness_load', 'zone_time', 'wellness_journal',
  'season', 'inbox', 'plan', 'food_day', 'food_week', 'pantry_search', 'strength',
  'propose_plan_change', 'propose_meal_plan_change', 'propose_training_plan', 'plan_draft', 'ask_athlete',
  'meal_to_cost', 'cost_meal', 'session_to_parse', 'parse_strength_session',
] as const
const isKnown = (name: string | null): boolean => (TOOLS as readonly string[]).includes(name ?? '')
/** The tools that make something the answer shows itself (a proposal, a form): not "read". */
const MAKES = new Set(['propose_plan_change', 'propose_meal_plan_change', 'propose_training_plan', 'ask_athlete'])

/** Error kinds whose fix is in Podešavanja -> AI (the credential, the budget, the switch). */
const SETTINGS_KINDS = new Set(['ai_not_configured', 'auth_failed', 'budget', 'budget_exceeded', 'confinement'])
/** Error kinds a second try can fix. */
const RETRY_KINDS = new Set(['rate_limited', 'timeout', 'internal', 'agent_unreachable', 'agent_refused', 'not_started', 'max_turns', 'network', 'stream', 'cancelled', 'refused'])
const KNOWN_ERRORS = new Set([
  'ai_not_configured', 'auth_failed', 'budget', 'budget_exceeded', 'confinement', 'rate_limited', 'rate_limited_app', 'timeout', 'refused',
  'max_turns', 'run_in_progress', 'thread_archived', 'proposal_accepted', 'questions_closed', 'nothing_to_regenerate', 'cancelled',
  'network', 'stream',
])

export interface ErrorWords {
  title: string
  text: string
  settings: boolean
  retry: boolean
}

export function useCoachWords() {
  const { t, te } = useI18n()
  const planWords = usePlanWords()

  // ---- tools
  function toolLabel(b: ToolBlock, running: boolean): string {
    if (!b.allowed) return t('coach.toolRefused', { name: b.name ?? b.tool ?? '?' })
    const known = isKnown(b.tool) ? b.tool : null
    return known ? t(`coach.tools.${known}.${running ? 'run' : 'done'}`) : t(running ? 'coach.toolAny.run' : 'coach.toolAny.done')
  }
  function seconds(ms: number | null): string | undefined {
    if (ms === null || ms === undefined) return undefined
    return t('coach.seconds', { s: num(ms / 1000, ms < 10_000 ? 1 : 0) })
  }
  /**
   * One chip per tool call; `live` while the answer is still being written (a call without an end
   * is running). An app tool the model first called by its short name was refused and then called
   * properly: that says nothing to the athlete and is left out.
   */
  function chips(blocks: MessageBlock[], live: boolean): ToolChip[] {
    return blocks
      .filter((b): b is ToolBlock => b.type === 'tool' && (b.allowed || !isKnown(b.name)))
      .map((b, i) => {
        const running = live && b.allowed && b.ok === null
        const state: ToolChip['state'] = !b.allowed ? 'refused' : running ? 'running' : b.ok === false ? 'error' : 'ok'
        return { key: b.id ?? i, label: toolLabel(b, running), state, meta: state === 'error' ? t('coach.toolFailed') : state === 'ok' ? seconds(b.ms) : undefined }
      })
  }
  /**
   * What the coach read, as one line ("Pročitano: Plan, Statistika"). When it read nothing: how many
   * tools it used if one of them did not work, else null - what it made stands in the answer itself.
   */
  function read(blocks: MessageBlock[]): string | null {
    const tools = blocks.filter((b): b is ToolBlock => b.type === 'tool' && b.allowed && b.ok === true && !MAKES.has(b.tool ?? ''))
    const names = [...new Set(tools.map((b) => toolLabel(b, false)))]
    if (!names.length) {
      const all = chips(blocks, true).filter((c) => c.state !== 'running')
      return all.some((c) => c.state !== 'ok') ? t('coach.toolsUsed', { n: all.length }, all.length) : null
    }
    const shown = names.slice(0, 4).join(', ')
    return names.length > 4 ? t('coach.readMore', { list: shown, n: names.length - 4 }) : t('coach.read', { list: shown })
  }
  /** What the coach is doing right now, for the typing line. */
  function doing(blocks: MessageBlock[]): string {
    const running = [...blocks].reverse().find((b): b is ToolBlock => b.type === 'tool' && b.allowed && b.ok === null)
    return running ? toolLabel(running, true) : t('coach.thinking')
  }

  // ---- errors
  function error(kind: string | null | undefined, extra: { minutes?: number; spent?: number | null; budget?: number | null } = {}): ErrorWords {
    const k = kind && KNOWN_ERRORS.has(kind) ? kind : 'other'
    const usd = (v: number | null | undefined) => (v === null || v === undefined ? '—' : `${num(v, 2)} USD`)
    return {
      title: t(`coach.errors.${k}.title`),
      text: t(`coach.errors.${k}.text`, { minutes: num(extra.minutes ?? 1), spent: usd(extra.spent), budget: usd(extra.budget) }),
      settings: SETTINGS_KINDS.has(kind ?? ''),
      retry: RETRY_KINDS.has(kind ?? '') || k === 'other',
    }
  }

  // ---- model and effort
  function modelName(alias: AiModel | string, id?: string | null): string {
    const name = te(`coach.model.models.${alias}`) ? t(`coach.model.models.${alias}`) : alias
    const v = /-(\d+)-(\d+)$/.exec(id ?? '')
    return v ? `${name} ${v[1]}.${v[2]}` : name
  }
  function effortName(e: AiEffort | string): string {
    return te(`coach.model.efforts.${e}`) ? t(`coach.model.efforts.${e}`) : e
  }
  function picker(s: AiSettingsPayload | undefined): string | undefined {
    if (!s) return undefined
    const id = s.options.models.find((m) => m.alias === s.model)?.model_id ?? s.model_id
    return `${modelName(s.model, id)} · ${effortName(s.effort)}`
  }

  // ---- when
  function when(at: string | null | undefined, today: string): string | undefined {
    const d = toDate(at ?? null)
    if (!d) return undefined
    const day = isoDay(d)
    if (day === today) return time(d)
    const y = new Date(`${today}T12:00:00`)
    y.setDate(y.getDate() - 1)
    if (day === isoDay(y)) return t('coach.yesterday')
    return dateWeekday(d)
  }
  function dayLabel(day: string, today: string): string {
    const y = new Date(`${today}T12:00:00`)
    y.setDate(y.getDate() - 1)
    return day === today ? t('coach.today') : day === isoDay(y) ? t('coach.yesterday') : dateWeekday(`${day}T12:00:00`)
  }

  // ---- proposals
  const day = (d: string | null | undefined) => (d ? dateWeekday(`${d}T12:00:00`) : '—')
  const sport = (s: string | null | undefined) => sportName(t, te, s)
  /** A session's title is a cell of the plan's Markdown ("**Tempo 2 × 12 min**, …"): one plain line here, without the closing full stop, as the plan screen shows it. */
  const plainTitle = (s: string | null | undefined) => plainLine(s ?? '').replace(/\.$/, '')
  function sessionName(v: Partial<PlanSessionValues> | null | undefined): string {
    if (!v) return t('coach.proposal.session')
    return plainTitle(v.title) || sport(v.sport_type) || t('coach.proposal.session')
  }
  /** A dose as the plan screens print it ("8 km", "9,5 km", "6–8 km", "60–90 min"); a text the plan file would not read stays as written. */
  function dose(v: string | null | undefined): string | undefined {
    if (!v) return undefined
    const parts = parseDose(v)
    return (parts && planWords.dose(parts)) || v
  }
  function load(v: number | null | undefined): string {
    return v === null || v === undefined ? t('coach.proposal.notCosted') : t('coach.proposal.load', { v: num(v) })
  }
  function sessionDiff(b: Partial<PlanSessionValues>, a: Partial<PlanSessionValues>): { from: string[]; to: string[] } {
    const from: string[] = []
    const to: string[] = []
    const pair = (x: string, y: string) => {
      from.push(x)
      to.push(y)
    }
    if ('dose' in a && a.dose !== b.dose) pair(dose(b.dose) ?? '—', dose(a.dose) ?? '—')
    if ('load_planned' in a && a.load_planned !== b.load_planned) pair(load(b.load_planned), load(a.load_planned))
    if ('title' in a && a.title !== b.title) pair(plainTitle(b.title) || '—', plainTitle(a.title) || '—')
    if ('sport_type' in a && a.sport_type !== b.sport_type) pair(sport(b.sport_type) || '—', sport(a.sport_type) || '—')
    if ('is_key' in a && a.is_key !== b.is_key) pair(t(b.is_key ? 'coach.proposal.key' : 'coach.proposal.notKey'), t(a.is_key ? 'coach.proposal.key' : 'coach.proposal.notKey'))
    if ('prescription_md' in a && a.prescription_md !== b.prescription_md) pair(t('coach.proposal.oldText'), t('coach.proposal.newText'))
    return { from, to }
  }
  function trainingChange(c: TrainingPlanChange, i: number): ProposalChange {
    const key = `${i}`
    const op = t(`coach.proposal.op.${c.op}`)
    const b = c.before ?? ({} as Partial<PlanSessionValues>)
    const a = c.after ?? {}
    const name = sessionName(c.before ?? c.after)
    switch (c.op) {
      case 'move':
        return { key, op, subject: [name, dose(b.dose)].filter(Boolean).join(' · '), from: day(b.date), to: day(a.date) }
      case 'add':
        return { key, op, to: [day(a.date), name, dose(a.dose)].filter(Boolean).join(' · ') }
      case 'remove':
        return { key, op, from: [day(b.date), name, dose(b.dose)].filter(Boolean).join(' · ') }
      case 'skip':
        return { key, op, subject: `${day(b.date)} · ${name}`, to: a.skip_reason ? t('coach.proposal.skippedFor', { reason: te(`coach.proposal.reason.${a.skip_reason}`) ? t(`coach.proposal.reason.${a.skip_reason}`) : a.skip_reason }) : t('coach.proposal.skipped') }
      default: {
        const d = sessionDiff(b, a)
        return { key, op, subject: `${day(b.date)} · ${name}`, from: d.from.join(' · ') || undefined, to: d.to.join(' · ') || undefined }
      }
    }
  }
  function slot(s: string | null | undefined): string {
    return s && te(`nutrition.diary.slot.${s}`) ? t(`nutrition.diary.slot.${s}`) : t('nutrition.diary.slot.none')
  }
  function dish(v: Partial<MealPlanEntryValues> | null | undefined): string {
    return v?.title?.trim() || v?.sentence?.trim() || t('coach.proposal.dish')
  }
  function servings(n: number | null | undefined): string {
    return n === null || n === undefined ? '—' : t('coach.proposal.servings', { n: num(n, Number.isInteger(n) ? 0 : 1) })
  }
  function mealChange(c: MealPlanChange, i: number): ProposalChange {
    const key = `${i}`
    const op = t(`coach.proposal.op.${c.op}`)
    const b = c.before
    const a = c.after ?? {}
    const where = (v: Partial<MealPlanEntryValues> | null | undefined) => `${day(v?.date)}, ${slot(v?.slot).toLowerCase()}`
    switch (c.op) {
      case 'add':
        return { key, op, to: `${where(a)} · ${dish(a)} · ${servings(a.servings)}` }
      case 'remove':
        return { key, op, from: `${where(b)} · ${dish(b)}` }
      case 'skip':
        return { key, op, subject: `${where(b)} · ${dish(b)}`, to: t('coach.proposal.skipped') }
      default: {
        const from: string[] = []
        const to: string[] = []
        if (('title' in a || 'recipe_id' in a || 'sentence' in a) && dish(a) !== dish(b)) {
          from.push(dish(b))
          to.push(dish(a))
        }
        if ('servings' in a && a.servings !== b?.servings) {
          from.push(servings(b?.servings))
          to.push(servings(a.servings))
        }
        if (('slot' in a && a.slot !== b?.slot) || ('date' in a && a.date !== b?.date)) {
          from.push(where(b))
          to.push(where({ ...b, ...a }))
        }
        if ('time' in a && a.time !== b?.time) {
          from.push(b?.time ?? '—')
          to.push(a.time ?? '—')
        }
        return { key, op, subject: `${where(b)} · ${dish(b)}`, from: from.join(' · ') || undefined, to: to.join(' · ') || undefined }
      }
    }
  }
  function changes(p: ChangeProposal): ProposalChange[] {
    const list = p.kind === 'training_plan' ? p.payload.changes.map(trainingChange) : p.payload.changes.map(mealChange)
    for (const problem of p.problems) {
      const at = problem.index === null ? -1 : problem.index
      const text = t(`coach.proposal.problem.${problem.problem}`, {
        fields: (problem.fields ?? []).map((f) => (te(`coach.proposal.field.${f}`) ? t(`coach.proposal.field.${f}`) : f)).join(', '),
      })
      const row = list[at]
      if (row) row.problem = row.problem ? `${row.problem} ${text}` : text
    }
    return list
  }
  function applied(counts: Record<string, number>): string {
    return Object.entries(counts)
      .filter(([, n]) => n > 0)
      .map(([k, n]) => (te(`coach.proposal.applied.${k}`) ? t(`coach.proposal.applied.${k}`, { n: num(n) }) : `${k} ${num(n)}`))
      .join(', ')
  }

  // ---- suggestions
  /** 3-4 questions from the athlete's own situation: a race ahead, the week, the last session, food. */
  function suggestions(today: TodayPayload | undefined, diary: DiaryPayload | undefined, hour: number): string[] {
    const out: string[] = []
    if (!today?.last_activity) {
      out.push(t('coach.suggest.start'), t('coach.suggest.what'))
    } else {
      const race = today.next_race
      if (race && race.days_until >= 0 && race.days_until <= 180) out.push(t('coach.suggest.race', { race: race.name }))
      out.push(t('coach.suggest.load'))
      const last = today.last_activity
      const lastDay = last.local_date ?? null
      const ago = lastDay ? Math.round((Date.parse(`${today.today}T12:00:00`) - Date.parse(`${lastDay}T12:00:00`)) / 86_400_000) : null
      if (ago !== null && ago <= 2) out.push(ago === 0 ? t('coach.suggest.lastToday') : t('coach.suggest.last'))
      else out.push(t('coach.suggest.week'))
    }
    if (hour >= 16) out.push(t('coach.suggest.dinner'))
    else if (diary?.logged) out.push(t('coach.suggest.protein'))
    else out.push(t('coach.suggest.breakfast'))
    return out.slice(0, 4)
  }

  return { chips, read, doing, error, modelName, effortName, picker, when, dayLabel, changes, applied, suggestions }
}
