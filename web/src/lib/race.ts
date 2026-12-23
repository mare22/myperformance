/**
 * The race form's logic (screens/plan/RaceSheet.vue), kept pure so it is unit-tested
 * (scripts/test-race.mjs): the text of each field from a race, the request body from the texts
 * (kilometres and h:mm:ss in, metres and seconds out; an empty field is null, never zero), and
 * the fields an edit changed. The numbers are read here, by what each field holds (a point in
 * kilometres is a decimal point, in metres of climb it may group thousands); printing them for a
 * field is the caller's (lib/format.ts `decimalInput`).
 */

import type { Race, RaceBody, RaceFormat, RacePatch, RacePriority, RaceStatus } from '../api/plans/types'

/** The form as typed: every field a string, '' where nothing is entered. */
export interface RaceForm {
  name: string
  date: string
  startTime: string
  sport: string
  format: '' | RaceFormat
  distanceKm: string
  climbM: string
  lapKm: string
  goalLaps: string
  goalTime: string
  goalNote: string
  priority: '' | RacePriority
  status: RaceStatus
  notes: string
}

export type RaceField = keyof RaceForm
/** Why a field cannot be sent: nothing typed where something must be, or text that is not what the field holds. */
export type RaceFieldError = 'required' | 'invalid'

/** A number as the user would type it back, with at most `digits` decimals. */
export type PrintDecimal = (value: number, digits: number) => string

const DAY = /^\d{4}-\d{2}-\d{2}$/
const CLOCK = /^([01]\d|2[0-3]):[0-5]\d$/

/**
 * A goal time as typed: "1:37:30" (h:mm:ss) or "47:12" (m:ss, as the app prints a time under an
 * hour). Seconds; null for an empty text; NaN for anything else, a bare number included ("90"
 * could be minutes or seconds).
 */
export function parseGoalTime(text: string): number | null {
  const s = text.trim()
  if (s === '') return null
  const hms = /^(\d{1,3}):([0-5]\d):([0-5]\d)$/.exec(s)
  if (hms) return Number(hms[1]) * 3600 + Number(hms[2]) * 60 + Number(hms[3])
  const ms = /^(\d{1,3}):([0-5]\d)$/.exec(s)
  if (ms) return Number(ms[1]) * 60 + Number(ms[2])
  return Number.NaN
}

const clean = (text: string): string => text.trim().replace(/[\s\u00a0]/g, '')

/**
 * Kilometres as typed. A lone point or a lone comma is the decimal separator, whatever follows
 * it: "42.195" and "42,195" are both a marathon, never forty-two thousand kilometres. With both
 * marks the first groups thousands and the last is the decimal one ("1.234,5", "1,234.5"). Null
 * for an empty text; NaN for anything else (several marks of one kind, a sign, letters).
 */
export function parseKm(text: string): number | null {
  const s = clean(text)
  if (s === '') return null
  if (/^\d+([.,]\d+)?$/.test(s)) return Number(s.replace(',', '.'))
  if (/^\d{1,3}(\.\d{3})+,\d+$/.test(s)) return Number(s.replace(/\./g, '').replace(',', '.'))
  if (/^\d{1,3}(,\d{3})+\.\d+$/.test(s)) return Number(s.replace(/,/g, ''))
  return Number.NaN
}

/**
 * Metres of climb as typed. A mark followed by exactly three digits groups thousands ("1.250"
 * and "1,250" are 1250 m: nobody enters a climb to the millimetre); any other lone mark is the
 * decimal separator ("350,5"). Null for an empty text; NaN for anything else.
 */
export function parseClimb(text: string): number | null {
  const s = clean(text)
  if (s === '') return null
  if (/^\d{1,3}(\.\d{3})+$/.test(s) || /^\d{1,3}(,\d{3})+$/.test(s)) return Number(s.replace(/[.,]/g, ''))
  if (/^\d+([.,]\d+)?$/.test(s)) return Number(s.replace(',', '.'))
  return Number.NaN
}

/** A whole count as typed (goal laps): digits only. Null for an empty text; NaN for anything else. */
export function parseCount(text: string): number | null {
  const s = clean(text)
  if (s === '') return null
  return /^\d+$/.test(s) ? Number(s) : Number.NaN
}

/** A goal time for the field, always with its hours ("0:47:12"), so it reads back as the same time. */
export function goalTimeText(seconds: number | null): string {
  if (seconds === null || !Number.isFinite(seconds) || seconds < 0) return ''
  const { h, m, s } = clockParts(seconds)
  return `${h}:${String(m).padStart(2, '0')}:${String(s).padStart(2, '0')}`
}

/** Whole hours, minutes and seconds of a duration. */
export function clockParts(seconds: number): { h: number; m: number; s: number } {
  const total = Math.round(seconds)
  return { h: Math.floor(total / 3600), m: Math.floor((total % 3600) / 60), s: total % 60 }
}

/** Kilometres as typed to metres, to the decimetre (21,0975 km is 21097,5 m, without float noise). */
export function kmToMetres(km: number): number {
  return Math.round(km * 10000) / 10
}

/** The sports the form offers; a race on file with another one keeps it. */
export const RACE_SPORTS = ['Run', 'TrailRun', 'Walk', 'Hike', 'Ride', 'GravelRide', 'MountainBikeRide', 'Swim', 'NordicSki'] as const

/** The form's texts for a race; for a new one every field is empty (the date too: it is chosen, never assumed). */
export function raceForm(race: Race | null, print: PrintDecimal): RaceForm {
  if (!race) {
    return { name: '', date: '', startTime: '', sport: '', format: '', distanceKm: '', climbM: '', lapKm: '', goalLaps: '', goalTime: '', goalNote: '', priority: '', status: 'planned', notes: '' }
  }
  return {
    name: race.name,
    date: race.date,
    startTime: race.start_time ?? '',
    sport: race.sport_type ?? '',
    format: race.format ?? '',
    distanceKm: race.distance_m === null ? '' : print(race.distance_m / 1000, 4),
    climbM: race.elevation_gain_m === null ? '' : print(race.elevation_gain_m, 0),
    lapKm: race.lap_distance_m === null ? '' : print(race.lap_distance_m / 1000, 4),
    goalLaps: race.goal_laps === null ? '' : String(race.goal_laps),
    goalTime: goalTimeText(race.goal_time_s),
    goalNote: race.goal_note ?? '',
    priority: race.priority ?? '',
    status: race.status,
    notes: race.notes ?? '',
  }
}

/**
 * The request body the form stands for, and the fields that cannot be sent. Only the fields the
 * format shows are read: lap distance and goal laps exist for a backyard race, a goal time for
 * a normal one; the others are null whatever their text still holds.
 */
export function readRaceForm(form: RaceForm): { body: RaceBody; errors: Partial<Record<RaceField, RaceFieldError>> } {
  const errors: Partial<Record<RaceField, RaceFieldError>> = {}
  const backyard = form.format === 'backyard'

  const name = form.name.trim()
  if (name === '') errors.name = 'required'
  if (form.date === '') errors.date = 'required'
  else if (!DAY.test(form.date)) errors.date = 'invalid'
  const startTime = form.startTime.trim().slice(0, 5)
  if (startTime !== '' && !CLOCK.test(startTime)) errors.startTime = 'invalid'

  const number = (field: RaceField, parse: (text: string) => number | null, check: (v: number) => boolean): number | null => {
    const v = parse(form[field])
    if (v === null) return null
    if (Number.isNaN(v) || !check(v)) {
      errors[field] = 'invalid'
      return null
    }
    return v
  }
  // a distance is at least a metre: nothing typed may round to zero
  const metres = (field: RaceField): number | null => {
    const km = number(field, parseKm, (v) => kmToMetres(v) >= 1)
    return km === null ? null : kmToMetres(km)
  }
  const distance = metres('distanceKm')
  const climb = number('climbM', parseClimb, (v) => v >= 0)
  const lap = backyard ? metres('lapKm') : null
  const laps = backyard ? number('goalLaps', parseCount, (v) => v >= 1) : null
  const goal = backyard ? null : number('goalTime', parseGoalTime, (v) => v > 0)

  return {
    errors,
    body: {
      name,
      date: form.date,
      start_time: startTime || null,
      sport_type: form.sport || null,
      format: form.format || null,
      distance_m: distance,
      elevation_gain_m: climb,
      lap_distance_m: lap,
      goal_laps: laps,
      goal_time_s: goal,
      goal_note: form.goalNote.trim() || null,
      priority: form.priority || null,
      status: form.status,
      notes: form.notes.trim() || null,
    },
  }
}

/** Which body fields each form field writes. */
const WRITES: Record<RaceField, (keyof RaceBody)[]> = {
  name: ['name'],
  date: ['date'],
  startTime: ['start_time'],
  sport: ['sport_type'],
  // a normal race keeps no laps and a backyard no goal time: the API clears them with the
  // format, and the body says what the new format's fields hold
  format: ['format', 'lap_distance_m', 'goal_laps', 'goal_time_s'],
  distanceKm: ['distance_m'],
  climbM: ['elevation_gain_m'],
  lapKm: ['lap_distance_m'],
  goalLaps: ['goal_laps'],
  goalTime: ['goal_time_s'],
  goalNote: ['goal_note'],
  priority: ['priority'],
  status: ['status'],
  notes: ['notes'],
}

/**
 * An edit's patch: the body fields of the form fields whose text changed since the form was
 * filled. A field that was not touched is never sent, so a value the form prints rounded (a
 * distance to the decimetre) is not rewritten, and another device's edit of it survives.
 */
export function raceChanges(form: RaceForm, initial: RaceForm, body: RaceBody): RacePatch {
  const out: Record<string, unknown> = {}
  for (const field of Object.keys(WRITES) as RaceField[]) {
    if (form[field].trim() === initial[field].trim()) continue
    for (const key of WRITES[field]) {
      // a field the format does not show (laps of a normal race, a backyard's goal time) is not part of the edit
      const hidden = form.format === 'backyard' ? key === 'goal_time_s' : key === 'lap_distance_m' || key === 'goal_laps'
      if (hidden && field !== 'format') continue
      out[key] = body[key]
    }
  }
  return out as RacePatch
}

/** The form field an API field's refusal belongs to. */
export const RACE_FIELD_OF: Record<string, RaceField> = {
  name: 'name',
  date: 'date',
  start_time: 'startTime',
  sport_type: 'sport',
  format: 'format',
  distance_m: 'distanceKm',
  elevation_gain_m: 'climbM',
  lap_distance_m: 'lapKm',
  goal_laps: 'goalLaps',
  goal_time_s: 'goalTime',
  goal_note: 'goalNote',
  priority: 'priority',
  status: 'status',
  notes: 'notes',
}
