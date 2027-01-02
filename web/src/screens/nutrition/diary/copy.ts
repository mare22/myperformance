import type { MealSlot } from '../../../api/nutrition/types'

/**
 * The copy sheet's words and days, pure (scripts/test-copy.mjs): the button says where the copy
 * goes ("Copy to dinner · tomorrow", "Copy 2 to lunch · Mon 4 Jan"), the toast says where it went,
 * and the day strip offers three weeks around the user's today. Yesterday, today and tomorrow are
 * words; any other day is the caller's Intl date (`formatDate`), formatted here only for display.
 */

type Translate = (key: string, named?: Record<string, unknown>) => string

/** 'YYYY-MM-DD' moved by `n` calendar days (local dates, never through UTC). */
export function shiftDay(iso: string, n: number): string {
  const [y, m, d] = iso.split('-').map(Number) as [number, number, number]
  const at = new Date(y, m - 1, d + n)
  return `${at.getFullYear()}-${String(at.getMonth() + 1).padStart(2, '0')}-${String(at.getDate()).padStart(2, '0')}`
}

export function relativeDay(date: string, today: string): 'today' | 'yesterday' | 'tomorrow' | null {
  if (date === today) return 'today'
  if (date === shiftDay(today, -1)) return 'yesterday'
  if (date === shiftDay(today, 1)) return 'tomorrow'
  return null
}

/** The strip's days: ten before the user's today to ten after, and a day picked outside them in its place. */
export function copyDays(today: string, picked?: string | null): string[] {
  const days = Array.from({ length: 21 }, (_, i) => shiftDay(today, i - 10))
  return picked && !days.includes(picked) ? [...days, picked].sort() : days
}

/** Where a copy goes, in words: "večeru · sutra", "ručak · pon 4. jan". */
export function copyWhere(slot: MealSlot, date: string, today: string, t: Translate, formatDate: (iso: string) => string): string {
  const rel = relativeDay(date, today)
  return t('nutrition.diary.copy.where', { slot: t(`nutrition.diary.slotInto.${slot}`), day: rel ? t(`nutrition.diary.copy.when.${rel}`) : formatDate(date) })
}

export interface CopyChoice {
  /** items ticked, of `total` offered */
  chosen: number
  total: number
  slot: MealSlot | null
  date: string
  today: string
}

/** The sheet's one button: where it goes, with the count only when a part of the list is ticked. */
export function copyButtonLabel(choice: CopyChoice, t: Translate, formatDate: (iso: string) => string): string {
  if (choice.chosen === 0) return t('nutrition.diary.copy.noneChosen')
  if (!choice.slot) return t('nutrition.diary.copy.pickMeal')
  const where = copyWhere(choice.slot, choice.date, choice.today, t, formatDate)
  return choice.chosen === choice.total ? t('nutrition.diary.copy.go', { where }) : t('nutrition.diary.copy.goSome', { n: choice.chosen, where })
}
