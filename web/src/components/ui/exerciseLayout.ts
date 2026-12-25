/**
 * The arithmetic of the exercise card (MpExerciseSets, MpMenu): which column carries what, where the
 * focus goes from a field, a bin or a menu row. Pure, so that each rule is tested once.
 */
import type { ExerciseSet } from './types'

/** What stands where a number is missing: in a cell, and as the placeholder of an empty field. */
export const DASH = '–'

/** The two cells of a set, in their order on the line. */
export const EXERCISE_COLUMNS = ['count', 'weight'] as const
export type ExerciseColumn = (typeof EXERCISE_COLUMNS)[number]

/** The sign before a weight that was added to the body: none before an empty field, which holds no weight. */
export function weightSign(text: string | null | undefined, added: boolean | undefined): '' | '+' {
  return added && text ? '+' : ''
}

/** The cell the medal of a record stands in: beside the weight, or beside what was counted when there is no weight. */
export function medalColumn(set: Pick<ExerciseSet, 'record' | 'weight'>): ExerciseColumn | null {
  if (!set.record) return null
  return set.weight ? 'weight' : 'count'
}

/** Position of a field among all the fields of the table, read line by line. */
export function fieldIndex(row: number, column: ExerciseColumn): number {
  return row * EXERCISE_COLUMNS.length + EXERCISE_COLUMNS.indexOf(column)
}

/** Enter goes down the column: the field of the next set, or null on the last one. */
export function fieldBelow(row: number, column: ExerciseColumn, rows: number): number | null {
  return row + 1 < rows ? fieldIndex(row + 1, column) : null
}

/** The bin that takes the focus after set `row` is gone and `left` sets remain: the one now in its place, else the last. */
export function binAfter(row: number, left: number): number | null {
  return left > 0 ? Math.min(row, left - 1) : null
}

/**
 * The arrow keys inside a group that is one tab stop (the rows of a menu, the bins of a table): the
 * next stop from `at`, round the ends and past what is disabled; Home and End; null for any other
 * key and for a group with nothing to stop at. `at` is -1 when none has the focus yet.
 */
export function rove(key: string, at: number, enabled: ReadonlyArray<boolean>): number | null {
  const stops = enabled.flatMap((on, index) => (on ? [index] : []))
  const first = stops[0]
  const last = stops[stops.length - 1]
  if (first === undefined || last === undefined) return null
  if (key === 'Home') return first
  if (key === 'End') return last
  if (key === 'ArrowDown') return stops.find((index) => index > at) ?? first
  if (key === 'ArrowUp') return stops.filter((index) => index < at).pop() ?? last
  return null
}
