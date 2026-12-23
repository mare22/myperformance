/**
 * The training filter contract as the web sends it (Domain\Training\Payloads\Filters on the
 * server). One spelling everywhere: the keys below are the query-string keys, the same ones a
 * payload reports back in `filters.active[].key` and `filters.unreadable`.
 *
 * Values are raw numbers in the units the key names (km, m of climb, minutes, bpm, load, IF, %)
 * and go out through String(), never through a formatter: a formatted number is display text,
 * never a value. Ranges, aliases and defaults are decided by the server; nothing here restates
 * them.
 */

import type { ActivitySort, CompareMode, VolumeBucket, ZoneModel } from './types'

/** Range presets the server reads (or 'Nd' / 'Nw' / 'Nm' / 'Ny', e.g. '30d', '12w'). */
export type RangePreset =
  | 'this-week'
  | 'last-week'
  | 'this-month'
  | 'last-month'
  | 'ytd'
  | 'this-year'
  | 'all'
  | `${number}d`
  | `${number}w`
  | `${number}m`
  | `${number}y`

export interface TrainingFilters {
  range?: RangePreset
  /** Explicit local dates; either one replaces `range`. */
  start?: string
  end?: string
  /** Strava sport_type verbatim, comma separated, or an alias: runs, foot, strength, all. */
  sport?: string
  /** Strava's integer; 0 also matches activities stored with none. */
  workout_type?: number
  include_commute?: boolean
  min_km?: number
  max_km?: number
  min_up?: number
  max_up?: number
  min_min?: number
  max_min?: number
  min_hr?: number
  max_hr?: number
  min_load?: number
  max_load?: number
  min_if?: number
  max_if?: number
  min_dcpl?: number
  max_dcpl?: number
  has_gps?: boolean
  has_rpe?: boolean
  /** Text search on the activity name (diacritics folded). */
  q?: string
}

export interface ActivityListParams extends TrainingFilters {
  sort?: ActivitySort
  dir?: 'asc' | 'desc'
  limit?: number
  offset?: number
  /** Card route shapes; the server leaves them out above 60 rows and says so. */
  shapes?: boolean
}

export interface CalendarParams extends Omit<TrainingFilters, 'range' | 'start' | 'end'> {
  /** 'YYYY-MM'; the server defaults to this month. */
  month?: string
}

export interface VolumeParams extends TrainingFilters {
  bucket?: VolumeBucket
  compare?: CompareMode
  align?: 'weekday' | 'date'
  cumulative?: 'none' | 'year' | 'month'
}

export interface LoadParams {
  range?: RangePreset
  start?: string
  end?: string
}

export interface ZonesParams extends TrainingFilters {
  model?: ZoneModel
  bucket?: 'auto' | VolumeBucket
}

export interface EfficiencyParams {
  months?: number
  /** A zone index (0-based) of the set in force today; default the second zone. */
  band_zone?: number
  /** An explicit band in bpm instead of a zone. */
  band_lo?: number
  band_hi?: number
}

export interface RecordsParams {
  form_days?: number
}

export interface StreamsParams {
  points?: number
}

type ParamValue = string | number | boolean | null | undefined

/**
 * Params into a query object: empties dropped, booleans as 1/0, numbers as their plain
 * JavaScript spelling, keys sorted - so the same filter is always the same query key and URL.
 */
export function toQuery(params: object | null | undefined): Record<string, string> {
  const out: Record<string, string> = {}
  if (!params) return out
  const entries = Object.entries(params as Record<string, ParamValue>)
  entries.sort(([a], [b]) => (a < b ? -1 : a > b ? 1 : 0))
  for (const [key, value] of entries) {
    if (value === undefined || value === null || value === '') continue
    if (typeof value === 'boolean') {
      out[key] = value ? '1' : '0'
    } else if (typeof value === 'number') {
      if (!Number.isFinite(value)) continue
      out[key] = String(value)
    } else {
      out[key] = value
    }
  }
  return out
}
