import { reactive } from 'vue'

/**
 * What a logger holds that is not written yet: the numbers typed over rows not logged, by the
 * row's index among last time's sets, and how many rows "+ Serija" added under them.
 * Kept here, by the movement's row, and not in the logger itself: a look at the exercise's history
 * is another screen, and the rows must be as they were left on the way back. A session screen
 * forgets its own rows when it is really left, and only its own: another session may be opened
 * and left on the way (an earlier one, from the exercise's history). Memory only: a reload starts
 * clean.
 */
export interface Draft {
  typed: Record<number, { kg?: number | null; reps?: number | null }>
  extra: number
}

const drafts = new Map<string, Draft>()

export function draftOf(row: string): Draft {
  let draft = drafts.get(row)
  if (!draft) {
    draft = reactive<Draft>({ typed: {}, extra: 0 })
    drafts.set(row, draft)
  }
  return draft
}

export function forgetDrafts(rows: ReadonlyArray<string>): void {
  for (const row of rows) drafts.delete(row)
}
