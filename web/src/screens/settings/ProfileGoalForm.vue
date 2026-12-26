<script setup lang="ts">
import { computed, reactive, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import type { NutritionGoalPayload } from '../../api/profile'
import { MpAlert, MpAmount, MpButton, MpCard, MpField, MpFold, MpInfoSheet, MpInput, MpInputGroup, MpList, MpOption, MpSegmented, MpSheet } from '../../components/ui'
import { DASH, dateLong, grams as gramsText, kcal } from '../../lib/format'
import GoalFields from './GoalFields.vue'
import { useGoalForm, type GoalField } from './goalForm'

/**
 * The card "Nutrition goal": what the athlete wants and what it comes to (GoalFields), and under
 * "More options" the settings few people change, each a row that says what it is set to and opens in
 * place: the macro goal, how training is credited, what a day without training takes, and until
 * when. One button saves all of it. The server writes it to today's row, so earlier days keep the
 * goal they had.
 */
const props = defineProps<{ goal: NutritionGoalPayload }>()
const { t } = useI18n()
const form = useGoalForm(
  computed(() => props.goal),
  { more: true },
)
const { state, errors } = form

type Row = 'macros' | 'training' | 'base' | 'until'
const FIELDS: Record<Row, GoalField[]> = { macros: ['protein', 'fat', 'proteinPct', 'fatPct', 'carbPct'], training: [], base: ['base'], until: ['until'] }
const ROWS = Object.keys(FIELDS) as Row[]
const open = reactive<Record<Row, boolean>>({ macros: false, training: false, base: false, until: false })
const info = ref<Row | null>(null)

/** Closing a row leaves its fields: what is missing in them is said. */
function toggle(row: Row, on: boolean): void {
  open[row] = on
  if (!on) FIELDS[row].forEach(form.leave)
}
const faulty = (): Row[] => ROWS.filter((row) => FIELDS[row].some((field) => errors.value[field]) || (row === 'macros' && form.macroError.value !== undefined))
const show = (rows: Row[]): void => rows.forEach((row) => (open[row] = true))
// a row opens on an error in it, also on one that is already on file when the card is drawn
watch(faulty, show, { immediate: true, flush: 'post' })

/** The button stays on while something is wrong: pressing it says what, and opens a row that was closed on its error. */
async function submit(): Promise<void> {
  if (!(await form.save())) show(faulty())
}

const TITLES: Record<Row, string> = {
  macros: 'profileSettings.goal.macros.label',
  training: 'profileSettings.goal.credit.label',
  base: 'profileSettings.goal.base.label',
  until: 'profileSettings.goal.until.label',
}
const rows = computed(() => {
  const spend = form.base.value
  const values: Record<Row, string> = {
    macros: t(`profileSettings.goal.macros.value.${state.macros}`),
    training: t(`profileSettings.goal.credit.value.${state.credit}`),
    base: spend === null ? DASH : t('profileSettings.goal.base.kcal', { n: kcal(spend) }),
    until: state.until === '' ? t('profileSettings.goal.until.none') : dateLong(state.until),
  }
  return Object.fromEntries(ROWS.map((row) => [row, { title: t(TITLES[row]), value: values[row], info: t('profileSettings.goal.about', { what: t(TITLES[row]) }) }])) as Record<
    Row,
    { title: string; value: string; info: string }
  >
})

const macroOptions = computed(() => (['none', 'g_per_kg', 'percent'] as const).map((value) => ({ value, label: t(`profileSettings.goal.macros.${value}`) })))
const CREDITS = ['same_day', 'trailing_7', 'none'] as const
const estimateNote = computed(() => (props.goal.estimate.kcal === null ? undefined : t('profileSettings.goal.base.kcal', { n: kcal(props.goal.estimate.kcal) })))
const amount = (value: number | null) => (value === null ? null : t('profileSettings.goal.macros.grams', { n: gramsText(value) }))
</script>

<template>
  <MpCard :title="t('profileSettings.goal.title')" icon="duotone-fork-knife" tone="kcal" title-tag="h2">
    <form class="flex flex-col gap-4" novalidate @submit.prevent="submit">
      <MpAlert v-if="form.failure.value === 'stale'" tone="info" variant="compact" :text="t('profileSettings.goal.stale')" />
      <GoalFields :form="form" />

      <MpList variant="plain" :title="t('profileSettings.goal.more')">
        <MpFold :open="open.macros" v-bind="rows.macros" :info-open="info === 'macros'" @update:open="toggle('macros', $event)" @info="info = 'macros'">
          <MpSegmented v-model="state.macros" :label="rows.macros.title" :options="macroOptions" block />
          <template v-if="state.macros === 'g_per_kg'">
            <MpAmount id="goal-protein" :label="t('profileSettings.goal.macros.protein')" :result="amount(form.grams.value.protein)" :error="errors.protein">
              <MpInputGroup unit="g/kg" tone="protein"><MpInput v-model="state.protein" num inputmode="decimal" autocomplete="off" @blur="form.leave('protein')" /></MpInputGroup>
            </MpAmount>
            <MpAmount id="goal-fat" :label="t('profileSettings.goal.macros.fat')" :result="amount(form.grams.value.fat)" :error="errors.fat">
              <MpInputGroup unit="g/kg" tone="fat"><MpInput v-model="state.fat" num inputmode="decimal" autocomplete="off" @blur="form.leave('fat')" /></MpInputGroup>
            </MpAmount>
            <MpAmount :label="t('profileSettings.goal.macros.carbs')" :result="amount(form.grams.value.carbs)" :error="form.macroError.value" />
          </template>
          <template v-else-if="state.macros === 'percent'">
            <MpAmount id="goal-protein-pct" :label="t('profileSettings.goal.macros.protein')" :result="amount(form.grams.value.protein)" :error="errors.proteinPct">
              <MpInputGroup unit="%" tone="protein"><MpInput v-model="state.proteinPct" num inputmode="numeric" autocomplete="off" @blur="form.leave('proteinPct')" /></MpInputGroup>
            </MpAmount>
            <MpAmount id="goal-fat-pct" :label="t('profileSettings.goal.macros.fat')" :result="amount(form.grams.value.fat)" :error="errors.fatPct">
              <MpInputGroup unit="%" tone="fat"><MpInput v-model="state.fatPct" num inputmode="numeric" autocomplete="off" @blur="form.leave('fatPct')" /></MpInputGroup>
            </MpAmount>
            <MpAmount id="goal-carb-pct" :label="t('profileSettings.goal.macros.carbs')" :result="amount(form.grams.value.carbs)" :error="errors.carbPct ?? form.macroError.value">
              <MpInputGroup unit="%" tone="carbs"><MpInput v-model="state.carbPct" num inputmode="numeric" autocomplete="off" @blur="form.leave('carbPct')" /></MpInputGroup>
            </MpAmount>
          </template>
        </MpFold>

        <MpFold :open="open.training" v-bind="rows.training" :info-open="info === 'training'" @update:open="toggle('training', $event)" @info="info = 'training'">
          <div class="flex flex-col gap-2" role="radiogroup" :aria-label="rows.training.title">
            <MpOption v-for="credit in CREDITS" :key="credit" v-model="state.credit" name="goal-credit" tone="accent" :value="credit" :title="t(`profileSettings.goal.credit.${credit}`)" />
          </div>
        </MpFold>

        <MpFold :open="open.base" v-bind="rows.base" :info-open="info === 'base'" @update:open="toggle('base', $event)" @info="info = 'base'">
          <div class="flex flex-col gap-2" role="radiogroup" :aria-label="rows.base.title">
            <MpOption v-model="state.baseMode" name="goal-base-mode" tone="accent" value="estimate" :title="t('profileSettings.goal.base.estimate')" :note="estimateNote" />
            <MpOption v-model="state.baseMode" name="goal-base-mode" tone="accent" value="own" :title="t('profileSettings.goal.base.own')" />
          </div>
          <MpField v-if="state.baseMode === 'own'" id="goal-base" :label="t('profileSettings.goal.base.field')" :error="errors.base">
            <MpInputGroup unit="kcal" tone="kcal"><MpInput v-model="state.base" num inputmode="numeric" autocomplete="off" @blur="form.leave('base')" /></MpInputGroup>
          </MpField>
        </MpFold>

        <MpFold :open="open.until" v-bind="rows.until" :info-open="info === 'until'" @update:open="toggle('until', $event)" @info="info = 'until'">
          <MpField id="goal-until" :label="t('profileSettings.goal.until.field')" :error="errors.until">
            <MpInput v-model="state.until" type="date" num :min="goal.limits.held_until[0]" @blur="form.leave('until')" />
          </MpField>
        </MpFold>
      </MpList>

      <MpAlert v-if="form.failure.value === 'failed'" tone="watch" variant="compact" :text="t('profileSettings.failed')" />
      <MpAlert v-if="form.failure.value === 'invalid'" tone="watch" variant="compact" :text="t('profileSettings.invalid')" />
      <div>
        <MpButton type="submit" :variant="form.dirty.value ? 'primary' : 'secondary'" :loading="form.saving.value" :disabled="form.saving.value || !form.dirty.value">
          {{ form.saving.value ? t('profileSettings.saving') : t('profileSettings.save') }}
        </MpButton>
      </div>
    </form>

    <MpSheet v-for="row in ROWS" :key="row" :open="info === row" variant="info" :title="rows[row].title" @update:open="info = null">
      <MpInfoSheet :term="rows[row].title" icon="duotone-fork-knife" tone="kcal" :def="t(`profileSettings.goal.info.${row}`)" />
    </MpSheet>
  </MpCard>
</template>
