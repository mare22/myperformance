import { useI18n } from 'vue-i18n'
import type { RouteLocationRaw } from 'vue-router'
import type { Direction, IsoDate, LiftSet, LiftUnit, Muscle } from '../../api/strength'
import { num } from '../../lib/format'
import { ageText, setShape } from '../../lib/strengthPage'
import { liftDate, liftKg } from '../strength/strength'

/**
 * What the Strength page and the exercise screen share: where their links go and how a set, an
 * age and a direction are written. Display only: every bound a word depends on is the API's.
 */

/** From this width the page stands in a column and the open exercise beside it. */
export const PANES = '(min-width: 1280px)'
/** From this width the exercise pane holds its last session and its records side by side. */
export const PANE_ROW = '(min-width: 1400px)'

export const STRENGTH_TAB: RouteLocationRaw = { name: 'stats', params: { tab: 'snaga' } }

/**
 * An exercise's screen. Beside the list (`beside`) the link carries the list's muscle filter and
 * asks the router to leave the scroll alone: only the pane changes.
 */
export function exerciseLink(id: number, beside = false, muscle: Muscle | null = null): RouteLocationRaw {
  const to = { name: 'strength-exercise', params: { id: String(id) } }
  return beside ? { ...to, query: muscle ? { muscle } : {}, state: { keepScroll: true } } : to
}

export const sessionLink = (id: number): RouteLocationRaw => ({ name: 'strength-session', params: { id: String(id) } })

/** A set as a screen draws it: the number large, its unit, and what it was done for beside or under it. */
export interface SetParts {
  value: string | null
  unit?: string
  sub?: string
}

export interface SetStyle {
  /** the weight sits on top of body mass: "+10" */
  added?: boolean
  /** how a set done on each side says so: in words (a list row) or as "8/8" (a tile among others); left out where the card says it once */
  side?: 'words' | 'slash'
  /** the short word for repetitions (a narrow tile, a pill) */
  shortReps?: boolean
}

export function useLiftWords() {
  const { t } = useI18n()

  const unit = (u: LiftUnit) => t(`strength.units.${u}`)
  const kg = (value: number, added?: boolean) => (added && value > 0 ? `+${liftKg(value)}` : liftKg(value))
  const perSide = () => t('strength.set.perSide')

  /** "× 5", "× 8/8" where there is no room for words, "× 8 po strani" where there is. */
  function times(set: LiftSet, style: SetStyle): string {
    const reps = num(set.reps)
    if (!set.per_side || !style.side) return `× ${reps}`
    return style.side === 'slash' ? `× ${reps}/${reps}` : `× ${reps} ${perSide()}`
  }

  /**
   * The weight is the large number whenever there is one and the set is counted in repetitions or
   * metres; a hold is its seconds with the weight beside them; without a weight the count, the
   * seconds or the metres stand alone.
   */
  function setParts(set: LiftSet | null | undefined, style: SetStyle = {}): SetParts {
    if (!set) return { value: null }
    switch (setShape(set)) {
      case 'weight_reps':
        return { value: kg(set.weight_kg!, style.added), unit: unit('kg'), sub: times(set, style) }
      case 'weight_distance':
        return { value: kg(set.weight_kg!, style.added), unit: unit('kg'), sub: `${num(set.distance_m)} ${unit('m')}` }
      case 'weight_time':
        return { value: num(set.seconds), unit: unit('s'), sub: `${kg(set.weight_kg!, style.added)} ${unit('kg')}` }
      case 'weight':
        return { value: kg(set.weight_kg!, style.added), unit: unit('kg') }
      case 'reps': {
        const word = style.shortReps ? unit('reps') : t('screens.stats.strengthTab.reps', set.reps!)
        const each = set.per_side ? style.side : undefined
        return { value: each === 'slash' ? `${num(set.reps)}/${num(set.reps)}` : num(set.reps), sub: each === 'words' ? `${word} ${perSide()}` : word }
      }
      case 'time':
        return { value: num(set.seconds), unit: unit('s') }
      case 'distance':
        return { value: num(set.distance_m), unit: unit('m') }
      default:
        return { value: null }
    }
  }

  /** A set in one line, for an accessible name: "105 kg × 5". */
  function setLine(set: LiftSet | null | undefined, style: SetStyle = {}): string {
    const parts = setParts(set, style)
    return [parts.value === null ? null : parts.unit ? `${parts.value} ${parts.unit}` : parts.value, parts.sub].filter(Boolean).join(' ')
  }

  /** A chart or bar value in the exercise's unit: kilograms as a lifter writes them, the rest whole. */
  const inUnit = (value: number, u: LiftUnit) => (u === 'kg' ? liftKg(value) : num(value, Number.isInteger(value) ? 0 : 1))

  const agoWords = () => ({
    today: t('screens.stats.strengthTab.age.today'),
    yesterday: t('screens.stats.strengthTab.age.yesterday'),
    days: (n: number) => t('screens.stats.strengthTab.age.days', { n: num(n) }, n),
  })

  /** "danas", "juče", "pre 5 dana". */
  const ago = (days: number) => ageText(days, '', Number.POSITIVE_INFINITY, { ...agoWords(), date: () => '' })

  /** The same, and the date once the API's bound of days is passed. */
  const age = (days: number, lastDate: IsoDate, today: IsoDate, dateAfterDays: number) => ageText(days, lastDate, dateAfterDays, { ...agoWords(), date: (day) => liftDate(day, today) })

  const direction = (d: Direction | null) => (d ? t(`screens.stats.strengthTab.direction.${d}`) : undefined)

  return { unit, setParts, setLine, inUnit, ago, age, direction }
}
