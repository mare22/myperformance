<script setup lang="ts">
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { MpCardNote, MpDatepicker, MpField, MpSegmented } from '../../../components/ui'
import { shiftDay } from '../../../lib/body'
import { WEEK_START_ISO } from '../../../lib/calendar'
import { dateLong, dateWeekdayLong } from '../../../lib/format'
import { useAuthStore } from '../../../stores/auth'

/**
 * The day a form is about, the same control in every form of the Body page: Today | Yesterday |
 * Another day, with the chosen day spelled out under it. "Another day" shows a month to pick from:
 * never after today, never before `min` (the day a record began). The month is on screen whenever
 * "Another day" is the chosen one, so also from the start in a form that opens on an older day, where
 * it is the only way to another day. "Today" is the API's (`today`: the user's local date), not the
 * browser's. With `label` it is a labelled field ("Since when?"); without, the control alone at the
 * top of a form.
 */
const props = defineProps<{
  today: string
  /** the earliest day that may be chosen */
  min?: string | null
  /** the latest, when that is before today (a record's date cannot pass its first row) */
  max?: string | null
  label?: string
  /** said after the spelled-out day */
  hint?: string
  error?: string
  /** inside a sheet: the month has no surface of its own */
  inline?: boolean
}>()
const model = defineModel<string>({ required: true })
const { t } = useI18n()
const auth = useAuthStore()
const weekStart = computed(() => WEEK_START_ISO[auth.user?.week_start ?? 'monday'] ?? 1)

type Mode = 'today' | 'yesterday' | 'other'
const yesterday = computed(() => shiftDay(props.today, -1))
const last = computed(() => (props.max && props.max < props.today ? props.max : props.today))
/** "Another day" was tapped: it stays the chosen one while the day picked in the month is today or yesterday */
const asked = ref(false)
const mode = computed<Mode | undefined>({
  get: () => (asked.value ? 'other' : model.value === props.today ? 'today' : model.value === yesterday.value ? 'yesterday' : 'other'),
  set: (next) => {
    if (!next) return
    asked.value = next === 'other'
    if (next !== 'other') model.value = next === 'today' ? props.today : yesterday.value
  },
})
/** the month is shown with "Another day", however that came to be the chosen one */
const picking = computed(() => mode.value === 'other')
const allowed = (day: string) => day <= last.value && (!props.min || day >= props.min)
const options = computed(() => [
  { value: 'today' as Mode, label: t('wellness.body.day.today'), disabled: !allowed(props.today) },
  { value: 'yesterday' as Mode, label: t('wellness.body.day.yesterday'), disabled: !allowed(yesterday.value) },
  // nothing to pick when the first day that may be chosen is yesterday or today
  { value: 'other' as Mode, label: t('wellness.body.day.other'), disabled: !!props.min && props.min >= yesterday.value },
])
const picked = computed<string | null>({
  get: () => model.value,
  set: (value) => {
    if (value) model.value = value
  },
})
/** "Monday 11 Jan"; a day of another year carries the year instead of the weekday */
const spelled = computed(() => (model.value.slice(0, 4) === props.today.slice(0, 4) ? dateWeekdayLong(model.value) : dateLong(model.value)))
const caption = computed(() => (props.hint ? `${spelled.value} · ${props.hint}` : spelled.value))
const name = computed(() => props.label ?? t('wellness.body.day.label'))
</script>

<template>
  <MpField v-if="label" :label="label" label-tag="span" :hint="caption" :error="error">
    <MpSegmented v-model="mode" :label="name" :options="options" block />
    <template v-if="picking" #after>
      <MpDatepicker v-model="picked" :variant="inline ? 'inline' : undefined" :footer="false" :today="today" :min="min ?? undefined" :max="last" :week-start="weekStart" />
    </template>
  </MpField>
  <div v-else class="flex flex-col gap-2">
    <MpSegmented v-model="mode" :label="name" :options="options" block />
    <MpCardNote class="self-center">{{ caption }}</MpCardNote>
    <MpDatepicker v-if="picking" v-model="picked" :variant="inline ? 'inline' : undefined" :footer="false" :today="today" :min="min ?? undefined" :max="last" :week-start="weekStart" />
  </div>
</template>
