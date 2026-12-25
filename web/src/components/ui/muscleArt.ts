import art from '@theme/src/muscles.json'

/**
 * The pictures of the muscles (theme/src/muscles.json): the body cropped to a square around one
 * muscle, as path data by what each path is. Keyed by the catalogue's own name of the muscle;
 * `none` is the body with nothing lit.
 */
export type MuscleName = Exclude<keyof typeof art, 'none'>

export interface MuscleArt {
  /** the crop, as an svg view box */
  box: string
  body: string
  hair?: string
  lit?: string
}

/** The picture of a muscle; without one, or with a name that has no picture, nothing is lit. */
export function muscleArt(muscle: MuscleName | null | undefined): MuscleArt {
  return (muscle ? (art as Partial<Record<string, MuscleArt>>)[muscle] : undefined) ?? art.none
}
