<script setup lang="ts">
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { MpAlert, MpBignum, MpCard, MpField, MpInfoSheet, MpInput, MpInputGroup, MpOption, MpSegmented, MpSheet } from '../../components/ui'
import { kcal, kg, num } from '../../lib/format'
import type { GoalKind, PaceKey } from '../../lib/goal'
import type { GoalForm } from './goalForm'

/**
 * The fields of the nutrition goal, given the form (`useGoalForm`): what the athlete wants, the
 * pace of losing or gaining or a number of their own to eat, and what that comes to in a day.
 * Where the number comes from is behind its "i"; under it there is only a warning when it is
 * below the energy spent at rest. While the profile is too empty for the estimate one line says
 * what is missing, and the own number, which is stored as a distance from the estimate, is closed.
 * The button that saves belongs to whoever shows these fields.
 */
const props = defineProps<{ form: GoalForm }>()
const { t, te } = useI18n()
const info = ref(false)

const KINDS: GoalKind[] = ['lose', 'keep', 'gain', 'own']
const state = computed(() => props.form.state)
const estimate = computed(() => props.form.payload.value.estimate)

const paces = computed(() => props.form.payload.value.paces.map((p) => ({ value: p.key, label: t(`profileSettings.goal.pace.${p.key}`) })))
const pace = computed<PaceKey | undefined>({
  get: () => state.value.pace ?? undefined,
  set: (key) => (props.form.state.pace = key ?? null),
})

const missing = computed(() => t('profileSettings.goal.missing.text', { list: estimate.value.missing.map((m) => t(`profileSettings.goal.missing.${m}`)).join(', ') }))

/** The daily number against what is spent, in one line. */
const caption = computed(() => {
  const { base, adjustment, pace: chosen } = props.form
  if (base.value === null || adjustment.value === null) return undefined
  if (adjustment.value === 0) return t('profileSettings.goal.result.keep')
  const amount = kcal(Math.abs(adjustment.value))
  if (state.value.kind === 'own' || chosen.value === null) return t(`profileSettings.goal.result.${adjustment.value < 0 ? 'less' : 'more'}`, { kcal: amount })
  return t(`profileSettings.goal.result.${state.value.kind}`, { spend: kcal(base.value), kcal: amount, kg: num(chosen.value.kg_per_week, 1) })
})

/** an example of an own number: what is spent, to the nearest hundred below */
const example = computed(() => (props.form.base.value === null ? undefined : t('profileSettings.goal.own.placeholder', { n: kcal(Math.floor(props.form.base.value / 100) * 100) })))
/** an estimate, so to the nearest ten */
const resting = computed(() => (props.form.underResting.value === null ? null : kcal(Math.round(props.form.underResting.value / 10) * 10)))

// ------------------------------------------------------------------ where the number comes from
const estimated = computed(() => state.value.baseMode === 'estimate')
const how = computed(() => {
  const e = estimate.value
  if (!estimated.value || e.kcal === null) return null
  const b = e.basis
  const parts: string[] = []
  if (b.weight_kg !== null) parts.push(t('profileSettings.goal.info.basis.weight', { kg: kg(b.weight_kg) }))
  if (b.height_cm !== null) parts.push(t('profileSettings.goal.info.basis.height', { cm: num(b.height_cm) }))
  if (b.age !== null) parts.push(t('profileSettings.goal.info.basis.age', { n: b.age }))
  if (b.sex && te(`profileSettings.goal.info.basis.sex${b.sex}`)) parts.push(t(`profileSettings.goal.info.basis.sex${b.sex}`))
  return {
    range: t('profileSettings.goal.info.range', { kcal: kcal(e.kcal), low: kcal(e.low), high: kcal(e.high) }),
    formula: t('profileSettings.goal.info.formula', { factor: num(e.activity_factor, 1), list: parts.join(', ') }),
  }
})
const caveats = computed(() => [
  ...(estimated.value ? estimate.value.caveats.map((c) => t(`profileSettings.goal.info.caveats.${c}`)) : []),
  t(`profileSettings.goal.info.credit.${state.value.credit}`),
  ...(props.form.pace.value ? [t('profileSettings.goal.info.week')] : []),
  t('profileSettings.goal.info.medical'),
])
</script>

<template>
  <div class="flex flex-col gap-4 min-w-0">
    <div class="flex flex-col gap-2" role="radiogroup" :aria-label="t('profileSettings.goal.want.label')">
      <MpOption
        v-for="kind in KINDS"
        :key="kind"
        name="goal-kind"
        tone="accent"
        :value="kind"
        :title="t(`profileSettings.goal.want.${kind}`)"
        :disabled="kind === 'own' && form.needsProfile.value"
        :model-value="state.kind"
        @update:model-value="form.setKind($event as GoalKind)"
      />
    </div>

    <MpField v-if="state.kind === 'lose' || state.kind === 'gain'" id="goal-pace" label-tag="span" :label="t('profileSettings.goal.pace.label')">
      <MpSegmented v-model="pace" :label="t('profileSettings.goal.pace.label')" :options="paces" block />
    </MpField>
    <MpField v-else-if="state.kind === 'own' && !form.needsProfile.value" id="goal-own" :label="t('profileSettings.goal.own.label')" :error="form.errors.value.own">
      <MpInputGroup unit="kcal" tone="kcal">
        <MpInput v-model="form.state.own" num inputmode="numeric" autocomplete="off" :placeholder="example" @blur="form.leave('own')" />
      </MpInputGroup>
    </MpField>

    <MpAlert v-if="form.needsProfile.value" tone="info" variant="compact" :text="missing" />
    <template v-else>
      <MpCard as="div" variant="tone" tone="accent" size="sm">
        <MpBignum
          :label="t('profileSettings.goal.result.label')"
          :value="form.kcal.value === null ? null : kcal(form.kcal.value)"
          unit="kcal"
          :base="caption"
          :info="t('profileSettings.goal.about', { what: t('profileSettings.goal.result.label') })"
          :info-open="info"
          @info="info = true"
        />
      </MpCard>
      <MpAlert v-if="resting !== null" tone="watch" variant="compact" :text="t('profileSettings.goal.underResting', { kcal: resting })" />
    </template>

    <MpSheet v-model:open="info" variant="info" :title="t('profileSettings.goal.result.label')">
      <MpInfoSheet
        :term="t('profileSettings.goal.result.label')"
        icon="duotone-fork-knife"
        tone="kcal"
        :def="t(estimated ? 'profileSettings.goal.info.result' : 'profileSettings.goal.info.resultOwn')"
        :how-label="t('profileSettings.goal.info.how')"
        :caveats="caveats"
      >
        <template v-if="how" #how>{{ how.range }}<br />{{ how.formula }}</template>
      </MpInfoSheet>
    </MpSheet>
  </div>
</template>
