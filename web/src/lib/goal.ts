import type { GoalPace, NutritionGoalPayload, Range } from '../api/profile/types'

/**
 * The arithmetic of the nutrition goal's form: what the athlete wants (lose, keep, gain, or a
 * number of their own) to and from the adjustment the API stores, and the grams a macro goal comes
 * to. No numbers of its own: paces, limits and the energy of a gram come from the API's payload.
 */

export type GoalKind = 'lose' | 'keep' | 'gain' | 'own'
export type PaceKey = GoalPace['key']

/** What an adjustment on file is read as: none = keep, exactly a pace = lose or gain at it, anything else = an own number. */
export function readAdjustment(adjustment: number, paces: GoalPace[]): { kind: GoalKind; pace: PaceKey | null } {
  if (adjustment === 0) return { kind: 'keep', pace: null }
  const pace = paces.find((p) => p.kcal === Math.abs(adjustment))
  if (!pace) return { kind: 'own', pace: null }
  return { kind: adjustment < 0 ? 'lose' : 'gain', pace: pace.key }
}

/** The pace a direction starts on: gaining on the slowest, losing on the moderate one. */
export function startingPace(kind: 'lose' | 'gain', paces: GoalPace[]): PaceKey | null {
  const slowest = paces[0]?.key ?? null
  return kind === 'gain' ? slowest : (paces.find((p) => p.key === 'moderate')?.key ?? slowest)
}

/** The own numbers that can be stored over a base: within the limits of a day's energy and of the adjustment. */
export function ownRange(base: number, day: Range, adjustment: Range): Range {
  return [Math.max(day[0], base + adjustment[0]), Math.min(day[1], base + adjustment[1])]
}

/** Rounds a tie to the even number, as the API rounds grams. */
export function roundEven(value: number): number {
  const floor = Math.floor(value)
  if (value - floor !== 0.5) return Math.round(value)
  return floor % 2 === 0 ? floor : floor + 1
}

export interface Grams {
  protein: number | null
  fat: number | null
  carbs: number | null
  /** protein and fat alone are more energy than the goal has */
  over: boolean
}

/** Grams per kilogram: carbohydrate is what is left of the goal. A number that is missing leaves its grams null. */
export function gramsPerKg(kcal: number | null, weightKg: number | null, protein: number | null, fat: number | null, energy: NutritionGoalPayload['kcal_per_g']): Grams {
  const p = weightKg === null || protein === null ? null : roundEven(weightKg * protein)
  const f = weightKg === null || fat === null ? null : roundEven(weightKg * fat)
  if (kcal === null || p === null || f === null) return { protein: p, fat: f, carbs: null, over: false }
  const rest = kcal - p * energy.protein_g - f * energy.fat_g
  return { protein: p, fat: f, carbs: rest < 0 ? null : roundEven(rest / energy.carb_g), over: rest < 0 }
}

/** Shares of the goal's energy, in percent. */
export function gramsOfShares(kcal: number | null, protein: number | null, fat: number | null, carbs: number | null, energy: NutritionGoalPayload['kcal_per_g']): Grams {
  const of = (share: number | null, perGram: number) => (kcal === null || share === null ? null : roundEven((kcal * share) / 100 / perGram))
  return { protein: of(protein, energy.protein_g), fat: of(fat, energy.fat_g), carbs: of(carbs, energy.carb_g), over: false }
}
