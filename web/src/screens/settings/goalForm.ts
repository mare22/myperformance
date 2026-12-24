import { computed, reactive, ref, shallowRef, watch, type ComputedRef } from 'vue'
import { useI18n } from 'vue-i18n'
import { useQueryClient } from '@tanstack/vue-query'
import { toApiError } from '../../api/errors'
import {
  profileKeys,
  staleCurrent,
  usePutNutritionGoalMutation,
  type MacroMode,
  type NutritionGoalField,
  type NutritionGoalPatch,
  type NutritionGoalPayload,
  type Range,
  type TrainingCredit,
} from '../../api/profile'
import { decimalInput, num, parseDecimal } from '../../lib/format'
import { gramsOfShares, gramsPerKg, ownRange, readAdjustment, startingPace, type GoalKind, type Grams, type PaceKey } from '../../lib/goal'
import { toast } from '../../lib/toast'
import { errorText } from './profileForm'

/** The fields that are typed; each can carry an error. */
export type GoalField = 'own' | 'base' | 'until' | 'protein' | 'fat' | 'proteinPct' | 'fatPct' | 'carbPct'

/** Everything the form holds, as typed and chosen. */
export interface GoalState {
  kind: GoalKind
  pace: PaceKey | null
  own: string
  baseMode: 'estimate' | 'own'
  base: string
  until: string
  macros: MacroMode | 'none'
  protein: string
  fat: string
  proteinPct: string
  fatPct: string
  carbPct: string
  credit: TrainingCredit
}

/** The API's field behind each typed one, for the errors it answers with. */
const SERVER: Partial<Record<NutritionGoalField, GoalField>> = {
  adjustment_kcal: 'own',
  base_kcal: 'base',
  held_until: 'until',
  protein_g_per_kg: 'protein',
  fat_g_per_kg: 'fat',
  protein_pct: 'proteinPct',
  fat_pct: 'fatPct',
  carb_pct: 'carbPct',
}
/** The stored number a typed field shows; the own number is worked out from the base, so it has none. */
const STORED = {
  base: 'base_kcal',
  protein: 'protein_g_per_kg',
  fat: 'fat_g_per_kg',
  proteinPct: 'protein_pct',
  fatPct: 'fat_pct',
  carbPct: 'carb_pct',
} as const satisfies Partial<Record<GoalField, NutritionGoalField>>

/** These three say one thing together, so they follow the goal on file together or not at all. */
const WANT = ['kind', 'pace', 'own'] as const
const REST = ['baseMode', 'base', 'until', 'macros', 'protein', 'fat', 'proteinPct', 'fatPct', 'carbPct', 'credit'] as const

/** What the goal in force says; a goal that does not exist yet reads as "keep my weight", estimated and without macros. */
function onFile(p: NutritionGoalPayload) {
  const g = p.goal
  return {
    base_kcal: g?.base_kcal ?? null,
    adjustment_kcal: g?.adjustment_kcal ?? 0,
    held_until: g?.held_until ?? null,
    macro_mode: g?.macro_mode ?? ('g_per_kg' as MacroMode),
    protein_g_per_kg: g?.protein_g_per_kg ?? null,
    fat_g_per_kg: g?.fat_g_per_kg ?? null,
    protein_pct: g?.protein_pct ?? null,
    fat_pct: g?.fat_pct ?? null,
    carb_pct: g?.carb_pct ?? null,
    training_credit: g?.training_credit ?? ('same_day' as TrainingCredit),
  }
}

/** A stored number as the text of its field, rounded for reading: an untouched field is never read back from it (`typed`). */
const numberText = (value: number | null): string => decimalInput(value, 2)

/** A payload as the state of a form nobody has touched. */
function initial(p: NutritionGoalPayload): GoalState {
  const g = onFile(p)
  const want = readAdjustment(g.adjustment_kcal, p.paces)
  const base = g.base_kcal ?? p.estimate.kcal
  const set = g.macro_mode === 'percent' ? [g.protein_pct, g.fat_pct, g.carb_pct] : [g.protein_g_per_kg, g.fat_g_per_kg]
  return {
    kind: want.kind,
    pace: want.pace,
    own: want.kind === 'own' && base !== null ? String(base + g.adjustment_kcal) : '',
    baseMode: g.base_kcal === null ? 'estimate' : 'own',
    base: g.base_kcal === null ? '' : String(g.base_kcal),
    until: g.held_until ?? '',
    macros: set.some((v) => v !== null) ? g.macro_mode : 'none',
    protein: numberText(g.protein_g_per_kg),
    fat: numberText(g.fat_g_per_kg),
    proteinPct: numberText(g.protein_pct),
    fatPct: numberText(g.fat_pct),
    carbPct: numberText(g.carb_pct),
    credit: g.training_credit,
  }
}

/**
 * The form of the nutrition goal: what the athlete wants (lose, keep, gain, or a number of
 * calories to eat) and what that comes to in a day. The Settings card and the first-run step both
 * use it with GoalFields, each with its own button.
 *
 *  - What is stored is an adjustment of the base, the energy of a day without training: minus or
 *    plus the pace, 0 to keep, and for an own number its distance from the base. When the base
 *    changes in the form the number to eat stays and the distance follows.
 *  - The base is the estimate from the profile or the athlete's own figure. While there is neither
 *    (`needsProfile`) no daily number can be told and an own number cannot be stored.
 *  - A save sends only what differs from the goal in force. A goal that does not exist yet is
 *    saved even as it stands: saving is what sets it.
 *
 * A field the athlete has not touched follows the goal when it changes under the form (a new
 * weight in the profile, a 409 that brought newer values); a touched one keeps what was typed.
 * `more`: also edit the macro goal, the training credit, the base and the end date, saved by the
 * same `save`; without it those are left as they are on file.
 */
export function useGoalForm(payload: ComputedRef<NutritionGoalPayload>, options: { more?: boolean } = {}) {
  const { t, te } = useI18n()
  const qc = useQueryClient()
  const put = usePutNutritionGoalMutation()
  const withMore = options.more === true

  const state = reactive<GoalState>(initial(payload.value))
  /** the fields that were left once: from then on what is wrong or missing in them is said */
  const left = reactive<Partial<Record<GoalField, boolean>>>({})
  /** what the server said about a field, until the form changes */
  const refused = reactive<Partial<Record<GoalField, string>>>({})
  const failure = ref<'stale' | 'failed' | 'invalid' | null>(null)

  /** the goal on file as the form last read it: a field that still equals it is untouched */
  const loaded = shallowRef(initial(payload.value))
  function fill(p: NutritionGoalPayload, all: boolean): void {
    const next = initial(p)
    const before = loaded.value
    if (all || WANT.every((key) => state[key] === before[key])) for (const key of WANT) Object.assign(state, { [key]: next[key] })
    for (const key of REST) if (all || state[key] === before[key]) Object.assign(state, { [key]: next[key] })
    loaded.value = next
  }
  function clear(marks: Partial<Record<GoalField, unknown>>): void {
    for (const key of Object.keys(marks) as GoalField[]) delete marks[key]
  }
  watch(payload, (p) => fill(p, false))
  watch(state, () => {
    clear(refused)
    if (failure.value === 'invalid') failure.value = null
  })

  const limits = computed(() => payload.value.limits)
  const file = computed(() => onFile(payload.value))

  /** The number in a field: null when empty, NaN when it cannot be read. An untouched field is the number on file, with the decimals its text does not show. */
  const typed = (field: GoalField): number | null =>
    field in STORED && state[field] === loaded.value[field] ? file.value[STORED[field as keyof typeof STORED]] : parseDecimal(state[field])
  const within = (value: number | null, range: Range, whole: boolean): value is number =>
    value !== null && !Number.isNaN(value) && (!whole || Number.isInteger(value)) && value >= range[0] && value <= range[1]

  // ------------------------------------------------------------------ the day
  /** what a day without training takes: the own figure or the estimate; null while neither is there */
  const base = computed<number | null>(() => {
    if (state.baseMode === 'estimate') return payload.value.estimate.kcal
    const value = typed('base')
    return within(value, limits.value.base_kcal, true) ? value : null
  })
  /** the estimate is what counts and the profile is too empty for it */
  const needsProfile = computed(() => state.baseMode === 'estimate' && payload.value.estimate.kcal === null)
  const pace = computed(() => payload.value.paces.find((p) => p.key === state.pace) ?? null)
  const range = computed<Range>(() => (base.value === null ? limits.value.base_kcal : ownRange(base.value, limits.value.base_kcal, limits.value.adjustment_kcal)))

  /** what would be stored; null while it cannot be told */
  const adjustment = computed<number | null>(() => {
    if (state.kind === 'keep') return 0
    if (state.kind !== 'own') return pace.value === null ? null : state.kind === 'lose' ? -pace.value.kcal : pace.value.kcal
    // an own number that cannot be read back (no base) or is as it was on file stays as it is stored
    const untouched = loaded.value.kind === 'own' && state.own === loaded.value.own
    if (untouched && (base.value === null || base.value === (file.value.base_kcal ?? payload.value.estimate.kcal))) return file.value.adjustment_kcal
    const value = typed('own')
    return base.value !== null && within(value, range.value, true) ? value - base.value : null
  })
  /** what to eat on a day without training */
  const kcal = computed(() => (base.value === null || adjustment.value === null ? null : base.value + adjustment.value))
  /** the energy spent at rest, when the goal is under it */
  const underResting = computed(() => {
    const resting = payload.value.estimate.bmr_kcal
    return resting !== null && kcal.value !== null && kcal.value < resting ? resting : null
  })

  /** Choose what the athlete wants: a direction starts on its usual pace, or on the one on file. */
  function setKind(kind: GoalKind): void {
    if (kind === state.kind) return
    state.kind = kind
    state.pace = kind === 'lose' || kind === 'gain' ? (loaded.value.kind === kind ? loaded.value.pace : startingPace(kind, payload.value.paces)) : null
  }

  // ------------------------------------------------------------------ the macro goal
  const shareSum = computed(() => (['proteinPct', 'fatPct', 'carbPct'] as const).reduce((sum, field) => sum + (typed(field) || 0), 0))
  /** the grams the macro goal comes to on a day without training */
  const grams = computed<Grams>(() => {
    const read = (field: GoalField, r: Range, whole: boolean) => {
      const value = typed(field)
      return within(value, r, whole) ? value : null
    }
    const l = limits.value
    const energy = payload.value.kcal_per_g
    if (state.macros === 'percent') return gramsOfShares(kcal.value, read('proteinPct', l.protein_pct, true), read('fatPct', l.fat_pct, true), read('carbPct', l.carb_pct, true), energy)
    return gramsPerKg(kcal.value, payload.value.estimate.basis.weight_kg, read('protein', l.protein_g_per_kg, false), read('fat', l.fat_g_per_kg, false), energy)
  })

  // ------------------------------------------------------------------ errors
  /** What is wrong with each field that counts now, said or not. */
  const problems = computed(() => {
    const out: Partial<Record<GoalField, string>> = {}
    const need = (field: GoalField, r: Range, whole: boolean): void => {
      const value = typed(field)
      if (value === null) out[field] = t('profileSettings.errors.required')
      else if (Number.isNaN(value)) out[field] = t('profileSettings.errors.numeric')
      else if (whole && !Number.isInteger(value)) out[field] = t('profileSettings.errors.integer')
      else if (!within(value, r, whole)) out[field] = errorText(t, te, 'between', r)
    }
    const l = limits.value
    if (state.kind === 'own' && adjustment.value === null) need('own', range.value, true)
    if (!withMore) return out
    if (state.baseMode === 'own') need('base', l.base_kcal, true)
    // a date on file may have passed; only a new one has to be ahead
    if (state.until !== '' && state.until !== (file.value.held_until ?? '') && state.until < l.held_until[0]) out.until = t('profileSettings.errors.after_or_equal')
    if (state.macros === 'g_per_kg') {
      need('protein', l.protein_g_per_kg, false)
      need('fat', l.fat_g_per_kg, false)
    } else if (state.macros === 'percent') {
      need('proteinPct', l.protein_pct, true)
      need('fatPct', l.fat_pct, true)
      need('carbPct', l.carb_pct, true)
    }
    return out
  })
  /** What is wrong with the macro goal as a whole: shares that are not 100 %, or more energy than the goal has. */
  const macroError = computed(() => {
    if (!withMore) return undefined
    const p = problems.value
    if (state.macros === 'percent' && !p.proteinPct && !p.fatPct && !p.carbPct && shareSum.value !== 100) return t('profileSettings.goal.macros.sumError', { n: num(shareSum.value) })
    if (state.macros === 'g_per_kg' && grams.value.over) return t('profileSettings.goal.macros.over')
    return undefined
  })
  /** The words under each field: the server's, or its own once the field was left. */
  const errors = computed(() => {
    const out: Partial<Record<GoalField, string>> = {}
    for (const [field, text] of Object.entries(problems.value) as Array<[GoalField, string]>) if (left[field]) out[field] = text
    return { ...out, ...refused }
  })
  const valid = computed(() => Object.keys(problems.value).length === 0 && macroError.value === undefined)

  // ------------------------------------------------------------------ the save
  /**
   * What the form asks for, as the API's fields. Only the fields of the macro mode in view are
   * named ("no goal" clears those of the goal's own mode), so the other mode's numbers stay.
   */
  const desired = computed(() => {
    const out: Record<string, unknown> = { adjustment_kcal: adjustment.value ?? file.value.adjustment_kcal }
    if (!withMore) return out
    out.base_kcal = state.baseMode === 'own' ? typed('base') : null
    out.held_until = state.until === '' ? null : state.until
    out.training_credit = state.credit
    const mode = state.macros === 'none' ? file.value.macro_mode : state.macros
    const value = (field: GoalField) => (state.macros === 'none' ? null : typed(field))
    out.macro_mode = mode
    if (mode === 'percent') Object.assign(out, { protein_pct: value('proteinPct'), fat_pct: value('fatPct'), carb_pct: value('carbPct') })
    else Object.assign(out, { protein_g_per_kg: value('protein'), fat_g_per_kg: value('fat') })
    return out
  })
  const patch = computed(() => {
    const now = file.value as Record<string, unknown>
    return Object.fromEntries(Object.entries(desired.value).filter(([key, value]) => !Object.is(value, now[key]))) as NutritionGoalPatch
  })
  /** an own number that is missing or wrong is a change too: it must not pass for "nothing to save" */
  const dirty = computed(() => payload.value.goal === null || Object.keys(patch.value).length > 0 || adjustment.value === null)

  /**
   * Save what changed. True when it is saved or there was nothing to save; false when a field is
   * wrong or the server refused, with the error on the field and `failure` saying which kind.
   */
  async function save(): Promise<boolean> {
    if (put.isPending.value) return false
    if (!dirty.value) return true
    failure.value = null
    if (!valid.value) {
      for (const field of Object.keys(problems.value) as GoalField[]) left[field] = true
      failure.value = 'invalid'
      return false
    }
    try {
      const saved = await put.mutateAsync({ ...patch.value, updated_at: payload.value.goal?.updated_at ?? null })
      // the fields now show what is on file, so nothing reads as changed
      fill(saved, true)
      clear(left)
      toast({ title: t('profileSettings.goal.saved'), tone: 'ok' })
      return true
    } catch (error) {
      const stale = staleCurrent<NutritionGoalPayload>(error)
      const api = toApiError(error)
      if (stale) {
        qc.setQueryData(profileKeys.nutritionGoal(), stale)
        failure.value = 'stale'
      } else if (api.status === 422) {
        for (const [field, codes] of Object.entries(api.fields)) {
          const key = SERVER[field as NutritionGoalField]
          const r = (limits.value as unknown as Record<string, Range | undefined>)[field]
          if (key && codes[0]) refused[key] = errorText(t, te, codes[0], key !== 'own' && r && typeof r[1] === 'number' ? r : undefined)
        }
        failure.value = 'invalid'
      } else {
        failure.value = 'failed'
      }
      return false
    }
  }

  return {
    payload,
    state,
    setKind,
    /** call when a field loses focus: what is wrong in it is said from then on */
    leave: (field: GoalField) => void (left[field] = true),
    base,
    needsProfile,
    pace,
    adjustment,
    kcal,
    underResting,
    grams,
    errors,
    macroError,
    failure,
    dirty,
    valid,
    saving: put.isPending,
    save,
  }
}

export type GoalForm = ReturnType<typeof useGoalForm>
