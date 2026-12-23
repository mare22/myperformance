<script setup lang="ts">
import { useQueryClient } from '@tanstack/vue-query'
import { computed, reactive, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { toApiError } from '../../api/errors'
import {
  profileKeys,
  staleCurrent,
  useNutritionGoalQuery,
  usePutNutritionGoalMutation,
  type MacroMode,
  type NutritionGoalField,
  type NutritionGoalPatch,
  type NutritionGoalPayload,
  type Range,
  type TrainingCredit,
} from '../../api/profile'
import { MpAlert, MpButton, MpCard, MpCardNote, MpEmpty, MpField, MpFieldRow, MpInput, MpInputGroup, MpSegmented, MpSelect, MpSkeleton } from '../../components/ui'
import { dateLong, grams, kcal, kg, num, parseDecimal } from '../../lib/format'
import { toast } from '../../lib/toast'
import { errorText, numberText } from './profileForm'

/**
 * Profil i zone -> Cilj ishrane (GET/PUT /api/v1/profile/nutrition-goal). The base of a day
 * without training is the athlete's own number or the estimate from the profile ("Proceni":
 * `base_kcal` null, shown with its range and what it was computed from, or what it lacks); the
 * adjustment is a deficit or a surplus with an optional end date; the macro goal is grams per
 * kilogram, shares of the energy, or none; training calories are credited the same day, as a
 * seven-day mean, or not at all. A save sends only what differs from the goal in force; the
 * server writes it to today's row, so earlier days keep the goal they had.
 */
const { t, te } = useI18n()
const qc = useQueryClient()
const query = useNutritionGoalQuery()
const put = usePutNutritionGoalMutation()
const p = computed(() => query.data.value)

type Field = 'base' | 'adjust' | 'until' | 'protein' | 'fat' | 'proteinPct' | 'fatPct' | 'carbPct'
const SERVER: Partial<Record<NutritionGoalField, Field>> = {
  base_kcal: 'base',
  adjustment_kcal: 'adjust',
  held_until: 'until',
  protein_g_per_kg: 'protein',
  fat_g_per_kg: 'fat',
  protein_pct: 'proteinPct',
  fat_pct: 'fatPct',
  carb_pct: 'carbPct',
}

const baseMode = ref<'own' | 'estimate'>('estimate')
const adjustKind = ref<'deficit' | 'none' | 'surplus'>('none')
const macroKind = ref<MacroMode | 'none'>('none')
const credit = ref<TrainingCredit>('same_day')
const text = reactive<Record<Field, string>>({ base: '', adjust: '', until: '', protein: '', fat: '', proteinPct: '', fatPct: '', carbPct: '' })
const errors = reactive<Partial<Record<Field, string>>>({})
const failure = ref<'stale' | 'failed' | 'invalid' | null>(null)

/** What the goal in force says, with what a goal that does not exist yet would be read as. */
const current = computed(() => {
  const g = p.value?.goal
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
})

// the form follows the goal in force: filled when it loads and again whenever it changes on the server
watch(
  () => [p.value?.goal?.updated_at ?? null, p.value?.goal?.valid_from ?? null, p.value !== undefined] as const,
  () => {
    if (!p.value) return
    const c = current.value
    baseMode.value = c.base_kcal === null ? 'estimate' : 'own'
    text.base = c.base_kcal === null ? '' : String(c.base_kcal)
    adjustKind.value = c.adjustment_kcal < 0 ? 'deficit' : c.adjustment_kcal > 0 ? 'surplus' : 'none'
    text.adjust = c.adjustment_kcal === 0 ? '' : String(Math.abs(c.adjustment_kcal))
    text.until = c.held_until ?? ''
    const shares = [c.protein_pct, c.fat_pct, c.carb_pct]
    const perKg = [c.protein_g_per_kg, c.fat_g_per_kg]
    macroKind.value = c.macro_mode === 'percent' ? (shares.some((v) => v !== null) ? 'percent' : 'none') : perKg.some((v) => v !== null) ? 'g_per_kg' : 'none'
    text.protein = numberText(c.protein_g_per_kg)
    text.fat = numberText(c.fat_g_per_kg)
    text.proteinPct = c.protein_pct === null ? '' : String(c.protein_pct)
    text.fatPct = c.fat_pct === null ? '' : String(c.fat_pct)
    text.carbPct = c.carb_pct === null ? '' : String(c.carb_pct)
    credit.value = c.training_credit
    for (const key of Object.keys(errors) as Field[]) errors[key] = undefined
  },
  { immediate: true },
)

const number = (field: Field) => parseDecimal(text[field])
const shareSum = computed(() => (['proteinPct', 'fatPct', 'carbPct'] as const).reduce((sum, f) => sum + (number(f) ?? 0), 0))

/**
 * What the form asks for, as the API's fields. Only the fields of the macro mode in view are
 * named ("Bez cilja" clears those of the goal's own mode), so the other mode's numbers stay.
 */
const desired = computed<NutritionGoalPatch>(() => {
  const amount = number('adjust') ?? 0
  const out: NutritionGoalPatch = {
    base_kcal: baseMode.value === 'own' ? number('base') : null,
    adjustment_kcal: adjustKind.value === 'none' ? 0 : adjustKind.value === 'deficit' ? -amount : amount,
    held_until: adjustKind.value === 'none' || text.until === '' ? null : text.until,
    training_credit: credit.value,
  }
  const kind = macroKind.value === 'none' ? current.value.macro_mode : macroKind.value
  const value = (field: Field) => (macroKind.value === 'none' ? null : number(field))
  out.macro_mode = kind
  if (kind === 'percent') Object.assign(out, { protein_pct: value('proteinPct'), fat_pct: value('fatPct'), carb_pct: value('carbPct') })
  else Object.assign(out, { protein_g_per_kg: value('protein'), fat_g_per_kg: value('fat') })
  return out
})
const patch = computed<NutritionGoalPatch>(() => {
  const out: Record<string, unknown> = {}
  const now = current.value as Record<string, unknown>
  for (const [key, value] of Object.entries(desired.value)) {
    if (!Object.is(value, now[key])) out[key] = value
  }
  return out as NutritionGoalPatch
})
/** a goal that does not exist yet is saved even as it stands: saving is what sets it */
const dirty = computed(() => p.value !== undefined && (p.value.goal === null || Object.keys(patch.value).length > 0))

function check(): boolean {
  const limits = p.value?.limits
  if (!limits) return false
  for (const key of Object.keys(errors) as Field[]) errors[key] = undefined
  const need = (field: Field, range: Range, whole: boolean): void => {
    const value = number(field)
    if (value === null) errors[field] = t('profileSettings.errors.required')
    else if (Number.isNaN(value)) errors[field] = t('profileSettings.errors.numeric')
    else if (whole && !Number.isInteger(value)) errors[field] = t('profileSettings.errors.integer')
    else if (value < range[0] || value > range[1]) errors[field] = errorText(t, te, 'between', range)
  }
  if (baseMode.value === 'own') need('base', limits.base_kcal, true)
  if (adjustKind.value !== 'none') {
    need('adjust', [1, limits.adjustment_kcal[1]], true)
    if (text.until !== '' && text.until !== current.value.held_until && text.until < limits.held_until[0]) errors.until = t('profileSettings.errors.after_or_equal')
  }
  if (macroKind.value === 'g_per_kg') {
    need('protein', limits.protein_g_per_kg, false)
    need('fat', limits.fat_g_per_kg, false)
  } else if (macroKind.value === 'percent') {
    need('proteinPct', limits.protein_pct, true)
    need('fatPct', limits.fat_pct, true)
    need('carbPct', limits.carb_pct, true)
    if (!errors.proteinPct && !errors.fatPct && !errors.carbPct && shareSum.value !== 100) errors.carbPct = t('profileSettings.goal.macros.sumError', { n: num(shareSum.value) })
  }
  return Object.values(errors).every((e) => e === undefined)
}

async function save(): Promise<void> {
  if (!p.value || put.isPending.value || !dirty.value) return
  failure.value = null
  if (!check()) {
    failure.value = 'invalid'
    return
  }
  try {
    await put.mutateAsync({ ...patch.value, updated_at: p.value.goal?.updated_at ?? null })
    toast({ title: t('profileSettings.goal.saved'), tone: 'ok' })
  } catch (error) {
    const stale = staleCurrent<NutritionGoalPayload>(error)
    const api = toApiError(error)
    if (stale) {
      qc.setQueryData(profileKeys.nutritionGoal(), stale)
      failure.value = 'stale'
    } else if (api.status === 422) {
      for (const [field, codes] of Object.entries(api.fields)) {
        const key = SERVER[field as NutritionGoalField]
        const range = (p.value.limits as unknown as Record<string, Range | undefined>)[field]
        if (key && codes[0]) errors[key] = errorText(t, te, codes[0], range && typeof range[1] === 'number' ? range : undefined)
      }
      failure.value = 'invalid'
    } else {
      failure.value = 'failed'
    }
  }
}

// ------------------------------------------------------------------ the estimate, in words
const missing = computed(() => (p.value?.estimate.missing ?? []).map((m) => t(`profileSettings.goal.base.missing.${m}`)).join(', '))
const estimateRange = computed(() => {
  const e = p.value?.estimate
  return e && e.kcal !== null ? { kcal: kcal(e.kcal), low: kcal(e.low), high: kcal(e.high) } : null
})
const estimateHow = computed(() => {
  const e = p.value?.estimate
  if (!e || e.kcal === null) return ''
  const b = e.basis
  const parts: string[] = []
  if (b.weight_kg !== null) parts.push(t('profileSettings.goal.base.basis.weight', { kg: kg(b.weight_kg) }))
  if (b.height_cm !== null) parts.push(t('profileSettings.goal.base.basis.height', { cm: num(b.height_cm) }))
  if (b.age !== null) parts.push(t('profileSettings.goal.base.basis.age', { n: b.age }))
  if (b.sex && te(`profileSettings.goal.base.basis.sex${b.sex}`)) parts.push(t(`profileSettings.goal.base.basis.sex${b.sex}`))
  return t('profileSettings.goal.base.estimateHow', { factor: num(e.activity_factor, 1), list: parts.join(', ') })
})
const ownHint = computed(() => (estimateRange.value ? t('profileSettings.goal.base.ownHint', estimateRange.value) : t('profileSettings.goal.base.ownHintNone', { list: missing.value })))

const day = computed(() => {
  const d = p.value?.day
  if (!d || d.kcal === null) return null
  const m = d.macros
  const macros = m.protein_g !== null && m.carb_g !== null && m.fat_g !== null ? t('profileSettings.goal.dayMacros', { p: grams(m.protein_g), c: grams(m.carb_g), f: grams(m.fat_g) }) : null
  return [t('profileSettings.goal.day', { kcal: kcal(d.kcal) }), macros].filter(Boolean).join(' · ')
})

const baseOptions = computed(() => [
  { value: 'own' as const, label: t('profileSettings.goal.base.own') },
  { value: 'estimate' as const, label: t('profileSettings.goal.base.estimate') },
])
const adjustOptions = computed(() => [
  { value: 'deficit' as const, label: t('profileSettings.goal.adjust.deficit') },
  { value: 'none' as const, label: t('profileSettings.goal.adjust.none') },
  { value: 'surplus' as const, label: t('profileSettings.goal.adjust.surplus') },
])
const macroOptions = computed(() => [
  { value: 'g_per_kg' as const, label: t('profileSettings.goal.macros.perKg') },
  { value: 'percent' as const, label: t('profileSettings.goal.macros.percent') },
  { value: 'none' as const, label: t('profileSettings.goal.macros.none') },
])
const creditOptions = computed(() => (['same_day', 'trailing_7', 'none'] as const).map((value) => ({ value, label: t(`profileSettings.goal.credit.${value}`) })))
</script>

<template>
  <MpSkeleton v-if="!p && query.isPending.value" shape="card" />
  <MpEmpty v-else-if="!p" variant="card" tone="kcal" icon="duotone-wifi-slash" :title="t('profileSettings.goal.error.title')" :text="t('profileSettings.goal.error.text')">
    <template #actions><MpButton variant="secondary" icon="regular-arrow-clockwise" @click="query.refetch()">{{ t('common.retry') }}</MpButton></template>
  </MpEmpty>
  <MpCard
    v-else
    :title="t('profileSettings.goal.title')"
    icon="duotone-fork-knife"
    tone="kcal"
    title-tag="h2"
    :window="p.goal ? t('profileSettings.goal.validFrom', { date: dateLong(p.goal.valid_from) }) : undefined"
  >
    <form class="flex flex-col gap-4" novalidate @submit.prevent="save">
      <MpAlert v-if="failure === 'stale'" tone="info" variant="compact" :text="t('profileSettings.goal.stale')" />
      <MpAlert v-if="!p.goal" tone="info" variant="compact" :text="t('profileSettings.goal.none')" />

      <!-- the base: my number, or the estimate from the profile -->
      <MpSegmented v-model="baseMode" :label="t('profileSettings.goal.base.label')" :options="baseOptions" block />
      <MpField v-if="baseMode === 'own'" id="goal-base" :label="t('profileSettings.goal.base.field')" :hint="ownHint" :error="errors.base">
        <MpInputGroup unit="kcal" tone="kcal">
          <MpInput v-model="text.base" num inputmode="numeric" autocomplete="off" />
        </MpInputGroup>
      </MpField>
      <template v-else-if="estimateRange">
        <MpCardNote>{{ t('profileSettings.goal.base.estimateText', estimateRange) }} {{ estimateHow }}</MpCardNote>
        <MpAlert v-for="c in p.estimate.caveats" :key="c" tone="info" variant="compact" :text="t(`profileSettings.goal.base.caveats.${c}`)" />
      </template>
      <MpAlert v-else tone="watch" variant="compact" :text="t('profileSettings.goal.base.estimateMissing', { list: missing })" />

      <!-- the adjustment: the only deficit knob -->
      <MpSegmented v-model="adjustKind" :label="t('profileSettings.goal.adjust.label')" :options="adjustOptions" block />
      <MpFieldRow v-if="adjustKind !== 'none'">
        <MpField id="goal-adjust" :label="t('profileSettings.goal.adjust.amount')" :error="errors.adjust">
          <MpInputGroup unit="kcal" tone="kcal">
            <MpInput v-model="text.adjust" num inputmode="numeric" autocomplete="off" />
          </MpInputGroup>
        </MpField>
        <MpField id="goal-until" :label="t('profileSettings.goal.adjust.until')" optional :hint="t('profileSettings.goal.adjust.untilHint')" :error="errors.until">
          <MpInput v-model="text.until" type="date" num :min="p.limits.held_until[0]" />
        </MpField>
      </MpFieldRow>

      <!-- the macro goal -->
      <MpSegmented v-model="macroKind" :label="t('profileSettings.goal.macros.label')" :options="macroOptions" block />
      <template v-if="macroKind === 'g_per_kg'">
        <MpFieldRow>
          <MpField id="goal-protein" :label="t('profileSettings.goal.macros.protein')" :error="errors.protein">
            <MpInputGroup unit="g/kg" tone="protein">
              <MpInput v-model="text.protein" num inputmode="decimal" autocomplete="off" />
            </MpInputGroup>
          </MpField>
          <MpField id="goal-fat" :label="t('profileSettings.goal.macros.fat')" :error="errors.fat">
            <MpInputGroup unit="g/kg" tone="fat">
              <MpInput v-model="text.fat" num inputmode="decimal" autocomplete="off" />
            </MpInputGroup>
          </MpField>
        </MpFieldRow>
        <MpCardNote>{{ t('profileSettings.goal.macros.perKgHint') }}</MpCardNote>
      </template>
      <template v-else-if="macroKind === 'percent'">
        <MpFieldRow>
          <MpField id="goal-protein-pct" :label="t('profileSettings.goal.macros.protein')" :error="errors.proteinPct">
            <MpInputGroup unit="%" tone="protein">
              <MpInput v-model="text.proteinPct" num inputmode="numeric" autocomplete="off" />
            </MpInputGroup>
          </MpField>
          <MpField id="goal-fat-pct" :label="t('profileSettings.goal.macros.fat')" :error="errors.fatPct">
            <MpInputGroup unit="%" tone="fat">
              <MpInput v-model="text.fatPct" num inputmode="numeric" autocomplete="off" />
            </MpInputGroup>
          </MpField>
          <MpField id="goal-carb-pct" :label="t('profileSettings.goal.macros.carbs')" :hint="t('profileSettings.goal.macros.sum', { n: num(shareSum) })" :error="errors.carbPct">
            <MpInputGroup unit="%" tone="carbs">
              <MpInput v-model="text.carbPct" num inputmode="numeric" autocomplete="off" />
            </MpInputGroup>
          </MpField>
        </MpFieldRow>
      </template>
      <MpCardNote v-else>{{ t('profileSettings.goal.macros.noneText') }}</MpCardNote>

      <MpField id="goal-credit" :label="t('profileSettings.goal.credit.label')">
        <MpSelect v-model="credit" :options="creditOptions" />
      </MpField>

      <MpCardNote v-if="day">{{ day }}</MpCardNote>
      <MpCardNote v-if="p.goal && p.goal.valid_from !== p.today">{{ t('profileSettings.goal.history') }}</MpCardNote>
      <MpAlert v-if="failure === 'failed'" tone="watch" variant="compact" :text="t('profileSettings.failed')" />
      <MpAlert v-if="failure === 'invalid'" tone="watch" variant="compact" :text="t('profileSettings.invalid')" />
      <div>
        <MpButton type="submit" :variant="dirty ? 'primary' : 'secondary'" :loading="put.isPending.value" :disabled="put.isPending.value || !dirty">
          {{ put.isPending.value ? t('profileSettings.saving') : t('profileSettings.save') }}
        </MpButton>
      </div>
    </form>
  </MpCard>
</template>
