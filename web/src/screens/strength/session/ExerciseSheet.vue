<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import type { Metric, SessionExercise } from '../../../api/strength'
import { MpButton, MpField, MpInput, MpSegmented, MpSheet, MpToggle } from '../../../components/ui'
import { exerciseLink } from '../../stats/strengthTab'
import { liftAlt, liftName, metricIcon } from '../strength'
import { REST_CHOICES, restTarget, setRestTarget } from './rest'

/**
 * One movement's sheet (the dots on its card): how it is measured (kg × reps, bodyweight, a hold
 * in seconds, a carry in metres), per side for every set of it ("2 ×": left then right, kg the
 * total), the rest between its sets (this device), its note, move up or down, the door to its
 * screen on the Strength tab (a movement the book already holds), remove it (with undo). Saves
 * what changed when it closes with "Sačuvaj".
 */
const props = defineProps<{ ex: SessionExercise | null; canMoveUp?: boolean; canMoveDown?: boolean }>()
const open = defineModel<boolean>('open', { default: false })
const emit = defineEmits<{
  save: [changes: { metric?: Metric; note?: string | null; perSide?: boolean }]
  move: [by: -1 | 1]
  remove: []
}>()
const { t } = useI18n()

const metric = ref<Metric>('weight_reps')
const note = ref('')
const perSide = ref(false)
const rest = ref(120)
let original = { metric: 'weight_reps' as Metric, note: '', perSide: false }

watch(
  () => [open.value, props.ex] as const,
  ([isOpen, ex]) => {
    if (!isOpen || !ex) return
    metric.value = ex.metric
    note.value = ex.note ?? ''
    perSide.value = ex.sets.length ? ex.sets.every((s) => s.per_side) : (ex.previous?.sets.some((s) => s.per_side) ?? false)
    rest.value = restTarget(ex.ref)
    original = { metric: metric.value, note: note.value, perSide: perSide.value }
  },
  { immediate: true },
)

const metrics = computed(() => (['weight_reps', 'reps', 'time', 'distance'] as const).map((m) => ({ value: m, label: t(`strength.exerciseSheet.metric.${m}`) })))
const rests = computed(() => REST_CHOICES.map((s) => ({ value: s, label: `${Math.floor(s / 60)}:${String(s % 60).padStart(2, '0')}` })))
const history = computed(() => (props.ex?.user_exercise_id ? exerciseLink(props.ex.user_exercise_id) : undefined))

function save(): void {
  const changes: { metric?: Metric; note?: string | null; perSide?: boolean } = {}
  if (metric.value !== original.metric) changes.metric = metric.value
  if (note.value.trim() !== original.note.trim()) changes.note = note.value.trim() || null
  if (perSide.value !== original.perSide) changes.perSide = perSide.value
  if (props.ex) setRestTarget(props.ex.ref, rest.value)
  if (Object.keys(changes).length) emit('save', changes)
  open.value = false
}
</script>

<template>
  <MpSheet v-model:open="open" :title="ex ? liftName(ex) : ''" :subtitle="ex ? (liftAlt(ex) ?? undefined) : undefined" :icon="metricIcon(ex?.metric ?? 'weight_reps')" tone="strength">
    <div class="flex flex-col gap-4">
      <MpField :label="t('strength.exerciseSheet.metricLabel')" label-tag="span">
        <MpSegmented v-model="metric" :label="t('strength.exerciseSheet.metricLabel')" :options="metrics" size="sm" block />
      </MpField>
      <MpToggle v-model="perSide" :label="t('strength.setSheet.perSide')" :hint="t('strength.exerciseSheet.perSideHint')" layout="row" tone="strength" />
      <MpField :label="t('strength.exerciseSheet.rest')" :hint="t('strength.exerciseSheet.restHint')" label-tag="span">
        <MpSegmented v-model="rest" :label="t('strength.exerciseSheet.rest')" :options="rests" size="sm" block />
      </MpField>
      <MpField :label="t('strength.exerciseSheet.note')" optional>
        <MpInput v-model="note" multiline mono :rows="2" maxlength="500" :placeholder="t('strength.exerciseSheet.notePlaceholder')" />
      </MpField>
      <div class="grid grid-cols-2 gap-2">
        <MpButton variant="secondary" icon="regular-arrow-up" :disabled="!canMoveUp" @click="emit('move', -1); open = false">{{ t('strength.exerciseSheet.up') }}</MpButton>
        <MpButton variant="secondary" icon="regular-arrow-down" :disabled="!canMoveDown" @click="emit('move', 1); open = false">{{ t('strength.exerciseSheet.down') }}</MpButton>
      </div>
      <MpButton v-if="history" variant="ghost" icon="regular-chart-line-up" icon-end="regular-caret-right" :to="history" block>{{ t('strength.exerciseSheet.history') }}</MpButton>
    </div>
    <template #footer>
      <MpButton variant="ghost" icon="regular-trash" @click="emit('remove'); open = false">{{ t('strength.exerciseSheet.remove') }}</MpButton>
      <MpButton variant="primary" icon="bold-check" @click="save">{{ t('strength.exerciseSheet.save') }}</MpButton>
    </template>
  </MpSheet>
</template>
