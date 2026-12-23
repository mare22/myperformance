<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { useCreateMaxMutation, type Movement } from '../../api/strength'
import { MpButton, MpDatepicker, MpField, MpInput, MpSelect, MpSheet, MpStepper } from '../../components/ui'
import { WEEK_START_ISO } from '../../lib/calendar'
import { dateFull, dateLong, isoDay } from '../../lib/format'
import { OutboxRejected } from '../../lib/outbox'
import { outbox } from '../../lib/useOutbox'
import { toast } from '../../lib/toast'
import { useAuthStore } from '../../stores/auth'
import { liftAlt, liftName } from './strength'

/**
 * "Upiši testirani maksimum": a lift tested on a day (not in the future), its weight and its reps
 * (1 by default - only a single is a one-rep max; a heavier test of more reps is kept as what it
 * is), a note. The card it belongs to answers with the new max at once. The day is the theme's
 * datepicker (the user's week start, today at most), opened from a button that names the day.
 */
const props = defineProps<{
  /** the lifts to choose from (trained, tested or in the book) */
  exercises: Movement[]
  /** a lift already chosen (its card, its history page) */
  fixed?: Movement | null
  /** the lift the picker starts on */
  initial?: string | null
}>()
const open = defineModel<boolean>('open', { default: false })
const { t, te } = useI18n()

const today = isoDay(new Date())
const ref_ = ref<string>('')
const day = ref<string | null>(today)
const dayOpen = ref(false)
const auth = useAuthStore()
const weekStart = computed(() => WEEK_START_ISO[auth.user?.week_start ?? 'monday'] ?? 1)
/** "danas · petak, 13. novembar" / "12. okt 2026." (another year names it) */
const dayText = computed(() => {
  const d = day.value
  if (!d) return t('strength.maxSheet.pickDay')
  const text = d.slice(0, 4) === today.slice(0, 4) ? dateFull(d) : dateLong(d)
  return d === today ? `${t('strength.maxSheet.today')} · ${text}` : text
})
// a day picked closes the calendar
watch(day, () => (dayOpen.value = false))
const kg = ref<number | null>(null)
const reps = ref<number | null>(1)
const note = ref('')
const error = ref<string | null>(null)

const choices = computed(() => props.exercises.filter((m) => m.user_exercise_id || m.exercise_id))
const options = computed(() => choices.value.map((m) => ({ value: m.ref, label: liftAlt(m) ? `${liftName(m)} · ${m.name}` : m.name })))
const chosen = computed(() => props.fixed ?? choices.value.find((m) => m.ref === ref_.value) ?? null)

watch(open, (isOpen) => {
  if (!isOpen) return
  ref_.value = props.fixed?.ref ?? props.initial ?? choices.value[0]?.ref ?? ''
  day.value = today
  dayOpen.value = false
  kg.value = null
  reps.value = 1
  note.value = ''
  error.value = null
})

const create = useCreateMaxMutation()
const ready = computed(() => !!chosen.value && !!kg.value && kg.value > 0 && !!reps.value && reps.value >= 1 && !!day.value && day.value <= today)

async function save(): Promise<void> {
  const m = chosen.value
  if (!m || !ready.value) return
  error.value = null
  try {
    const answer = await create.mutateAsync({
      ...(m.user_exercise_id ? { user_exercise_id: m.user_exercise_id } : { exercise: m.exercise_id! }),
      local_date: day.value!,
      weight_kg: kg.value!,
      reps: reps.value ?? 1,
      note: note.value.trim() || null,
    })
    toast({ title: answer ? t('strength.maxSheet.saved') : t('strength.maxSheet.queued'), tone: answer ? 'ok' : 'info' })
    open.value = false
  } catch (err) {
    let code = ''
    if (err instanceof OutboxRejected) {
      const data = err.error.data as { code?: string; errors?: Record<string, string[]> } | undefined
      code = (data?.errors ? Object.values(data.errors)[0]?.[0] : undefined) ?? data?.code ?? ''
      void outbox().discard(err.entry.id)
    }
    error.value = code && te(`strength.errors.${code}`) ? t(`strength.errors.${code}`) : t('strength.logger.writeFailed')
  }
}
</script>

<template>
  <MpSheet v-model:open="open" :title="t('strength.maxSheet.title')" :subtitle="fixed ? liftName(fixed) : t('strength.maxSheet.subtitle')" icon="duotone-trophy" tone="strength">
    <div class="flex flex-col gap-4">
      <MpField v-if="!fixed" :label="t('strength.maxSheet.exercise')">
        <MpSelect v-model="ref_" :options="options" />
      </MpField>
      <MpField :label="t('strength.maxSheet.day')">
        <MpButton variant="secondary" block icon="regular-calendar-dots" :icon-end="dayOpen ? 'bold-caret-up' : 'bold-caret-down'" :aria-expanded="dayOpen ? 'true' : 'false'" @click="dayOpen = !dayOpen">{{ dayText }}</MpButton>
      </MpField>
      <MpDatepicker v-if="dayOpen" v-model="day" variant="inline" :week-start="weekStart" :today="today" :max="today" :footer="false" />
      <MpField :label="t('strength.maxSheet.kg')" :error="error ?? undefined">
        <MpStepper v-model="kg" :label="t('strength.maxSheet.kg')" :step="2.5" :min="0" :max="500" :digits="2" trim :unit="t('strength.units.kg')" tone="strength" size="lg" block />
      </MpField>
      <MpField :label="t('strength.maxSheet.reps')" :hint="reps && reps > 1 ? t('strength.maxSheet.repsHint') : undefined">
        <MpStepper v-model="reps" :label="t('strength.maxSheet.reps')" :step="1" :min="1" :max="20" tone="strength" size="lg" block />
      </MpField>
      <MpField :label="t('strength.maxSheet.note')" optional>
        <MpInput v-model="note" maxlength="500" :placeholder="t('strength.maxSheet.notePlaceholder')" />
      </MpField>
    </div>
    <template #footer>
      <MpButton variant="ghost" @click="open = false">{{ t('strength.maxSheet.cancel') }}</MpButton>
      <MpButton variant="primary" icon="bold-check" :disabled="!ready" :loading="create.isPending.value" @click="save">{{ t('strength.maxSheet.save') }}</MpButton>
    </template>
  </MpSheet>
</template>
