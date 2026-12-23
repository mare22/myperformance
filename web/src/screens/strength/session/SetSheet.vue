<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import type { SessionExercise, SetInput, SetKind, SetPatch, StrengthSet } from '../../../api/strength'
import { MpButton, MpField, MpSegmented, MpSheet, MpStepper, MpToggle } from '../../../components/ui'
import { amountField, liftName, metricIcon } from '../strength'

/**
 * One set's sheet (the set number in the logger): its kind (working, warm-up, drop set, to
 * failure), the weight and the reps (or seconds, metres) on steppers or the keypad, "bez tega"
 * (kg empty, never 0), per side ("2 ×": left then right is one set, kg the total),
 * move up or down, delete (with undo). A logged set saves only what changed; a row not logged yet
 * is logged from here with these values.
 */
const props = defineProps<{
  ex: SessionExercise | null
  /** a logged set, or a row not logged yet with the values it would be logged with */
  target: { set: StrengthSet } | { draft: number; values: SetInput } | null
  title: string
  canMoveUp?: boolean
  canMoveDown?: boolean
}>()
const open = defineModel<boolean>('open', { default: false })
const emit = defineEmits<{ save: [patch: SetPatch]; log: [values: SetInput]; remove: []; move: [by: -1 | 1] }>()
const { t } = useI18n()

const kind = ref<SetKind>('normal')
const kg = ref<number | null>(null)
const bodyweight = ref(false)
const amount = ref<number | null>(null)
const perSide = ref(false)
let lastKg: number | null = null

const field = computed(() => amountField(props.ex?.metric ?? 'weight_reps'))
const logged = computed(() => !!props.target && 'set' in props.target)

watch(
  () => [open.value, props.target] as const,
  ([isOpen, target]) => {
    if (!isOpen || !target) return
    const v = 'set' in target ? target.set : target.values
    kind.value = v.kind ?? 'normal'
    kg.value = v.weight_kg ?? null
    bodyweight.value = kg.value === null
    lastKg = kg.value
    amount.value = (v[field.value] as number | null | undefined) ?? null
    perSide.value = v.per_side ?? false
  },
  { immediate: true },
)
watch(bodyweight, (on) => {
  if (on) {
    if (kg.value !== null) lastKg = kg.value
    kg.value = null
  } else if (kg.value === null) kg.value = lastKg ?? 20
})
watch(kg, (v) => {
  if (v === 0) bodyweight.value = true
  else if (v !== null) bodyweight.value = false
})

const kinds = computed(() =>
  (['normal', 'warmup', 'dropset', 'failure'] as const).map((k) => ({ value: k, label: t(`strength.setSheet.kind.${k}`) })),
)
const amountLabel = computed(() => t(`strength.setSheet.amount.${field.value}`))
const amountUnit = computed(() => (field.value === 'seconds' ? t('strength.units.s') : field.value === 'distance_m' ? t('strength.units.m') : undefined))
const amountStep = computed(() => (field.value === 'reps' ? 1 : 5))
const empty = computed(() => (bodyweight.value || kg.value === null) && amount.value === null)

function values(): SetInput {
  const out: SetInput = { kind: kind.value, per_side: perSide.value, weight_kg: bodyweight.value || !kg.value ? null : kg.value, reps: null, seconds: null, distance_m: null }
  out[field.value] = amount.value
  return out
}

function save(): void {
  const target = props.target
  if (!target || empty.value) return
  const next = values()
  if ('set' in target) {
    const s = target.set
    const patch: SetPatch = {}
    if (next.kind !== s.kind) patch.kind = next.kind
    if (next.per_side !== s.per_side) patch.per_side = next.per_side
    if (next.weight_kg !== s.weight_kg) patch.weight_kg = next.weight_kg
    if (next[field.value] !== s[field.value]) patch[field.value] = next[field.value]
    if (Object.keys(patch).length) emit('save', patch)
  } else emit('log', next)
  open.value = false
}
</script>

<template>
  <MpSheet v-model:open="open" :title="title" :subtitle="ex ? liftName(ex) : undefined" :icon="metricIcon(ex?.metric ?? 'weight_reps')" tone="strength">
    <div class="flex flex-col gap-4">
      <MpSegmented v-model="kind" :label="t('strength.setSheet.kindLabel')" :options="kinds" size="sm" block />
      <MpField v-if="ex?.metric !== 'reps' || !bodyweight" :label="t('strength.setSheet.kg')">
        <MpStepper v-model="kg" :label="t('strength.setSheet.kg')" :step="2.5" :min="0" :max="500" :digits="2" trim :unit="t('strength.units.kg')" tone="strength" size="lg" block :readonly="bodyweight" />
      </MpField>
      <MpToggle v-model="bodyweight" :label="t('strength.setSheet.bodyweight')" :hint="t('strength.setSheet.bodyweightHint')" layout="row" tone="strength" />
      <MpField :label="amountLabel">
        <MpStepper v-model="amount" :label="amountLabel" :step="amountStep" :min="0" :max="field === 'distance_m' ? 100000 : field === 'seconds' ? 7200 : 999" :digits="field === 'distance_m' ? 1 : 0" trim :unit="amountUnit" tone="strength" size="lg" block />
      </MpField>
      <MpToggle v-model="perSide" :label="t('strength.setSheet.perSide')" :hint="t('strength.setSheet.perSideHint')" layout="row" tone="strength" />
      <div v-if="logged" class="grid grid-cols-2 gap-2">
        <MpButton variant="secondary" icon="regular-arrow-up" :disabled="!canMoveUp" @click="emit('move', -1); open = false">{{ t('strength.setSheet.up') }}</MpButton>
        <MpButton variant="secondary" icon="regular-arrow-down" :disabled="!canMoveDown" @click="emit('move', 1); open = false">{{ t('strength.setSheet.down') }}</MpButton>
      </div>
    </div>
    <template #footer>
      <MpButton v-if="logged" variant="ghost" icon="regular-trash" @click="emit('remove'); open = false">{{ t('strength.setSheet.remove') }}</MpButton>
      <MpButton variant="primary" icon="bold-check" :disabled="empty" @click="save">{{ logged ? t('strength.setSheet.save') : t('strength.setSheet.log') }}</MpButton>
    </template>
  </MpSheet>
</template>
