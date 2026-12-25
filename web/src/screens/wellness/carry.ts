import type { CheckinPatch } from '../../api/wellness/types'

/**
 * Unsaved answers handed from a Za upis card to the form that continues it. A card's draft goes
 * away with the sheet, so a card that leads elsewhere leaves here what the athlete changed in it
 * and the next form takes it, once. Held in this tab's memory only: nothing is written to the
 * server until the athlete saves, and a reload starts from the server. Only changed fields are
 * carried, so an untouched one stays what the server has (or empty).
 */

/** The morning's changed fields and the local date they are about. */
export interface CarriedCheckin {
  date: string
  patch: CheckinPatch
}

let checkin: CarriedCheckin | null = null

export function carryCheckin(date: string, patch: CheckinPatch): void {
  checkin = Object.keys(patch).length ? { date, patch } : null
}

export function takeCheckin(): CarriedCheckin | null {
  const carried = checkin
  checkin = null
  return carried
}

/** A session's changed rating fields; a missing key was not touched. */
export interface CarriedRating {
  rpe?: number
  note?: string
}

/** by activity id: it waits for the next form that rates that session (the activity's own, or its card again) */
const ratings = new Map<number, CarriedRating>()

export function carryRating(activityId: number, rating: CarriedRating): void {
  if (Object.keys(rating).length) ratings.set(activityId, rating)
  else ratings.delete(activityId)
}

export function takeRating(activityId: number): CarriedRating | null {
  const carried = ratings.get(activityId) ?? null
  ratings.delete(activityId)
  return carried
}
