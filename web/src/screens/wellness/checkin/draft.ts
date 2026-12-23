import type { CheckinPatch, LikertKey, WellnessFlag } from '../../../api/wellness/types'

/**
 * The morning form's draft as plain data (no Vue, no formatting): what is on screen, the PUT body
 * that turns one draft into another, and that body laid back over a draft. `useCheckinForm` holds
 * the state and seeds it.
 */

export type NumberKey = 'resting_hr' | 'hrv_rmssd_ms' | 'weight_kg'
export const NUMBER_KEYS: NumberKey[] = ['resting_hr', 'hrv_rmssd_ms', 'weight_kg']

export interface Draft {
  /** a key per scale the registry has; null: not answered */
  likert: Partial<Record<LikertKey, number | null>>
  sleep: string
  resting_hr: string
  hrv_rmssd_ms: string
  weight_kg: string
  flags: Partial<Record<WellnessFlag, boolean>>
  note: string
}

export const EMPTY: Draft = { likert: {}, sleep: '', resting_hr: '', hrv_rmssd_ms: '', weight_kg: '', flags: {}, note: '' }

export function clone(d: Draft): Draft {
  return { ...d, likert: { ...d.likert }, flags: { ...d.flags } }
}

function flagsOn(flags: Draft['flags']): string[] {
  return Object.keys(flags)
    .filter((k) => flags[k as WellnessFlag])
    .sort()
}

/** The PUT body that turns `base` into `now`: only the fields that differ (null clears). */
export function changesFrom(base: Draft, now: Draft): CheckinPatch {
  const body: CheckinPatch = {}
  for (const key of new Set([...Object.keys(base.likert), ...Object.keys(now.likert)]) as Set<LikertKey>) {
    const value = now.likert[key] ?? null
    if (value !== (base.likert[key] ?? null)) body[key] = value
  }
  if (now.sleep.trim() !== base.sleep.trim()) body.sleep = now.sleep.trim() || null
  for (const k of NUMBER_KEYS) {
    if (now[k].trim() !== base[k].trim()) body[k] = now[k].trim() || null
  }
  const was = flagsOn(base.flags)
  const is = flagsOn(now.flags)
  if (was.join() !== is.join()) {
    const flags: Partial<Record<WellnessFlag, boolean | null>> = {}
    for (const f of is) if (!was.includes(f)) flags[f as WellnessFlag] = true
    for (const f of was) if (!is.includes(f)) flags[f as WellnessFlag] = null
    body.flags = flags
  }
  if (now.note.trim() !== base.note.trim()) body.note = now.note.trim() || null
  return body
}

/** `body` (a PUT body) laid over `draft` in place; a field it does not name stays as it is. */
export function applyChanges(draft: Draft, body: Record<string, unknown>, sleepText: (seconds: number) => string): void {
  for (const [key, value] of Object.entries(body)) {
    if (key === 'sleep') draft.sleep = value === null ? '' : String(value)
    else if (key === 'sleep_s') draft.sleep = typeof value === 'number' ? sleepText(value) : ''
    else if (key === 'note') draft.note = typeof value === 'string' ? value : ''
    else if (key === 'flags') {
      if (value === null) draft.flags = {}
      else
        for (const [flag, on] of Object.entries(value as Record<string, boolean | null>)) {
          if (on) draft.flags[flag as WellnessFlag] = true
          else delete draft.flags[flag as WellnessFlag]
        }
    } else if ((NUMBER_KEYS as string[]).includes(key)) draft[key as NumberKey] = value === null ? '' : String(value)
    else if (key in draft.likert) draft.likert[key as LikertKey] = typeof value === 'number' ? value : null
  }
}
