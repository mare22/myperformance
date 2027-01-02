import { useI18n } from 'vue-i18n'
import type { RouteLocationRaw } from 'vue-router'
import type { Direction, IsoDate, LiftSet, LiftUnit, Limb, Muscle } from '../../api/strength'
import { num } from '../../lib/format'
import { ageText, kgText, setParts as partsOf, type SetParts, type SetStyle, type SetWords } from '../../lib/strengthPage'
import { statsLink } from '../../router/links'
import { liftDate, liftKg } from '../strength/strength'

/**
 * What the Strength page and the exercise screen share: where their links go and how a set, an
 * age and a direction are written. Display only: every bound a word depends on is the API's.
 */

export const STRENGTH_TAB: RouteLocationRaw = statsLink('strength')

/**
 * An exercise's screen. Beside the list (`beside`) the link carries the list's muscle filter and
 * asks the router to leave the scroll alone: only the pane changes.
 */
export function exerciseLink(id: number, beside = false, muscle: Muscle | null = null): RouteLocationRaw {
  const to = { name: 'strength-exercise', params: { id: String(id) } }
  return beside ? { ...to, query: muscle ? { muscle } : {}, state: { keepScroll: true } } : to
}

/** Where a session, or a record set in one, opens: the screen of its watch activity. One without an activity has no screen (no link). */
export function sessionLink(session: { activity_id: number | null }): RouteLocationRaw | undefined {
  return session.activity_id ? { name: 'activity', params: { id: session.activity_id } } : undefined
}

export function useLiftWords() {
  const { t } = useI18n()

  const unit = (u: LiftUnit) => t(`strength.units.${u}`)
  const words: SetWords = {
    num: (value) => num(value),
    kg: liftKg,
    unit,
    reps: (count) => t('screens.stats.strengthTab.reps', count),
    per: (limb: Limb) => t(`strength.set.per.${limb}`),
  }

  /** A set in the parts a screen draws: "105" "kg" "× 5". */
  const setParts = (set: LiftSet | null | undefined, style: SetStyle = {}): SetParts => partsOf(set, style, words)

  /**
   * A chart's value in the exercise's unit, as its sets are written: kilograms as a lifter writes
   * them, with the "+" of a weight that sits on top of body mass; the rest whole.
   */
  const inUnit = (value: number, u: LiftUnit, added?: boolean) => (u === 'kg' ? kgText(value, added, words) : num(value, Number.isInteger(value) ? 0 : 1))

  /** An estimated maximum wherever it is written: whole kilograms behind "≈", never a lifted weight's look. */
  const estimate = (kg: number) => num(Math.round(kg))

  const agoWords = () => ({
    today: t('screens.stats.strengthTab.age.today'),
    yesterday: t('screens.stats.strengthTab.age.yesterday'),
    days: (n: number) => t('screens.stats.strengthTab.age.days', { n: num(n) }, n),
  })

  /** "today", "yesterday", "5 days ago". */
  const ago = (days: number) => ageText(days, '', Number.POSITIVE_INFINITY, { ...agoWords(), date: () => '' })

  /** The same, and the date once the API's bound of days is passed. */
  const age = (days: number, lastDate: IsoDate, today: IsoDate, dateAfterDays: number) => ageText(days, lastDate, dateAfterDays, { ...agoWords(), date: (day) => liftDate(day, today) })

  const direction = (d: Direction | null) => (d ? t(`screens.stats.strengthTab.direction.${d}`) : undefined)

  return { unit, per: words.per, setParts, inUnit, estimate, ago, age, direction }
}
