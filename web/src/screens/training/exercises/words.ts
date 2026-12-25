import { useI18n } from 'vue-i18n'
import type { CardCount, ExerciseCard, Limb } from '../../../api/strength'
import type { ExerciseSet } from '../../../components/ui'
import { countedOf, COUNTS, greyLine, type EditCard } from '../../../lib/exerciseCards'
import { decimalInput, duration, num } from '../../../lib/format'
import { liftKg } from '../../strength/strength'

/**
 * An exercise card in words: its grey line, its large number, the names of its columns, and its
 * sets as MpExerciseSets takes them. Display only: a formatted number never goes back into an edit,
 * a field shows the text being typed or its number written without thousands.
 */
export function useExerciseWords() {
  const { t } = useI18n()

  /** Metres as they are on file: 40, 12,5. */
  const metres = (value: number) => num(value, Number.isInteger(value) ? 0 : Number.isInteger(value * 10) ? 1 : 2)

  /** "7 sets · 40 reps", "2 sets · 20 reps per leg", "4 sets · Body weight", "3 sets". */
  function grey(card: ExerciseCard): string {
    const line = greyLine(card)
    const sets = t('strength.count.sets', { n: num(line.sets) }, line.sets)
    if (line.load) return `${sets} · ${t(`strength.card.load.${line.load}`)}`
    if (!line.total) return sets
    const { unit, value, limb } = line.total
    const total = unit === 's' ? duration(value) : unit === 'reps' ? t('strength.card.reps', { n: num(value) }, value) : `${metres(value)} ${t('strength.units.m')}`
    return `${sets} · ${limb ? t(`strength.card.per.${limb}`, { what: total }) : total}`
  }

  /** The number of the head and its unit; null = the dash. A time says itself. */
  function headline(card: ExerciseCard): { value: string | null; unit?: string } {
    const { unit, value } = card.headline
    if (value === null) return { value: null }
    if (unit === 'kg') return { value: `${card.added_load ? '+' : ''}${liftKg(value)}`, unit: t('strength.units.kg') }
    if (unit === 's') return { value: duration(value) }
    if (unit === 'm') return { value: metres(value), unit: t('strength.units.m') }
    return { value: num(value), unit: t('strength.card.repsUnit', value) }
  }

  /** "Reps per leg": the row of the menu that turns it on. */
  const perLimb = (count: CardCount, limb: Limb) => t(`strength.card.per.${limb}`, { what: t(`strength.card.count.${count}`) })

  /** The names of the three columns; the counted one says "per leg" beside a word short enough for it. */
  const columns = (card: { count: CardCount; per_side: boolean }, limb: Limb | null) => ({
    set: t('strength.card.set'),
    count: card.per_side && limb ? t(`strength.card.per.${limb}`, { what: t(`strength.card.countShort.${card.count}`) }) : t(`strength.card.count.${card.count}`),
    weight: t('strength.card.weight'),
  })

  const countUnit = (count: CardCount) => (count === 'distance' ? t('strength.units.m') : undefined)

  /** The lines of a card that is read. */
  function readSets(card: ExerciseCard): ExerciseSet[] {
    return card.sets.map((set) => {
      const value = countedOf(card, set)
      const count = value === null ? null : card.count === 'time' ? duration(value) : card.count === 'reps' ? num(value) : metres(value)
      return { count, weight: set.weight_kg === null ? null : liftKg(set.weight_kg), record: set.record }
    })
  }

  /** The lines of a card that is edited; `invalid` marks the field that cannot be saved. */
  function fieldSets(card: EditCard, invalid: { row: number; field: 'count' | 'weight' } | null): ExerciseSet[] {
    return card.sets.map((set, row) => {
      const value = set.counted[card.count]
      const count = value === null ? '' : card.count === 'time' ? duration(value) : decimalInput(value, card.count === 'reps' ? 0 : 2)
      return {
        key: set.key,
        count: set.typed.count ?? count,
        weight: set.typed.weight ?? decimalInput(set.weight_kg, 2),
        invalid: invalid?.row === row ? invalid.field : undefined,
      }
    })
  }

  return { grey, headline, perLimb, columns, countUnit, readSets, fieldSets, counts: COUNTS }
}
