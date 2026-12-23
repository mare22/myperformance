import type { IconName } from '../components/ui/icons'
import type { SportTone } from '../components/ui/types'

/**
 * Strava's `sport_type` is the activity dimension, verbatim (no mapping layer on the server). This
 * file only decides how a sport LOOKS: its icon, its tone (the theme's sport colours) and the i18n
 * key of its name (`sport.<sport_type>`, falling back to the verbatim value). The aliases mirror the
 * API's: runs = Run, TrailRun, VirtualRun; foot = runs + Walk + Hike. Pace, GAP and decoupling
 * exist only on foot - the API says so per row (`not_applicable`); `isFoot` is for layout only.
 */

const RUNS = ['Run', 'TrailRun', 'VirtualRun'] as const
const FOOT = [...RUNS, 'Walk', 'Hike'] as const
const RIDES = ['Ride', 'VirtualRide', 'GravelRide', 'MountainBikeRide', 'EBikeRide', 'EMountainBikeRide', 'Velomobile', 'Handcycle']
const GYM = ['WeightTraining', 'Workout', 'Crossfit', 'HighIntensityIntervalTraining', 'StairStepper', 'Elliptical', 'Rowing', 'VirtualRow']

export function isRun(sport: string | null | undefined): boolean {
  return !!sport && (RUNS as readonly string[]).includes(sport)
}
export function isFoot(sport: string | null | undefined): boolean {
  return !!sport && (FOOT as readonly string[]).includes(sport)
}
export function isGym(sport: string | null | undefined): boolean {
  return !!sport && GYM.includes(sport)
}

export function sportTone(sport: string | null | undefined): SportTone {
  if (isRun(sport)) return 'run'
  if (sport === 'Hike') return 'hike'
  if (sport === 'Walk') return 'walk'
  if (sport && RIDES.includes(sport)) return 'ride'
  if (isGym(sport)) return 'strength'
  return 'other'
}

/** The duotone icon for a sport's tile (run person-simple-run, strength barbell). */
export function sportIcon(sport: string | null | undefined): IconName {
  switch (sportTone(sport)) {
    case 'run':
      return 'duotone-person-simple-run'
    case 'hike':
      return 'duotone-person-simple-hike'
    case 'walk':
      return 'duotone-person-simple-walk'
    case 'ride':
      return 'duotone-bicycle'
    case 'strength':
      return 'duotone-barbell'
    default:
      return 'duotone-person-simple-tai-chi'
  }
}

/**
 * A sport's display name: `sport.<sport_type>` when the catalog has it, else the verbatim value.
 * Use `sportName(t, te, s)` from a screen.
 */
export function sportName(t: (key: string) => string, te: (key: string) => boolean, sport: string | null | undefined): string {
  if (!sport) return ''
  const key = `sport.${sport}`
  return te(key) ? t(key) : sport
}

/**
 * Strava's best-effort names are verbatim in the API ('5K', '1/2 mile', 'Half-Marathon'); the
 * catalog `bestEffort.*` (keys folded: `5k`, `1_2_mile`, `half_marathon`) says them in the user's
 * language; the raw name when the catalog has none.
 */
export function effortKey(name: string): string {
  return name.trim().toLowerCase().replace(/[^a-z0-9]+/g, '_').replace(/^_|_$/g, '')
}

export function bestEffortName(t: (key: string) => string, te: (key: string) => boolean, name: string | null | undefined): string {
  if (!name) return ''
  const key = `bestEffort.${effortKey(name)}`
  return te(key) ? t(key) : name
}
