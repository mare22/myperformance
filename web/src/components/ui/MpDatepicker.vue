<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { date, monthYear, toDate } from '../../lib/format'
import { monthGrid, monthOf, shiftMonth, todayIso, weekHeads } from '../../lib/calendar'
import MpButton from './MpButton.vue'
import type { Tone } from './types'

/**
 * theme: `.mp-datepicker` (forms.css) - picking a day (log backdating). v-model is 'YYYY-MM-DD' or
 * null; `dots` puts a sport dot on a day; `confirm` is emitted by the footer's primary button.
 * `variant="inline"` drops the surface when embedded in a sheet.
 */
const props = withDefaults(
  defineProps<{
    /** 1 = Monday ... 7 = Sunday (the user's week_start) */
    weekStart?: number
    today?: string
    min?: string
    max?: string
    dots?: Record<string, Tone>
    variant?: 'inline'
    footer?: boolean
  }>(),
  { weekStart: 1, footer: true },
)
const emit = defineEmits<{ confirm: [value: string] }>()
const model = defineModel<string | null>({ default: null })
const { t } = useI18n()

const today = computed(() => props.today ?? todayIso())
const month = ref(monthOf(model.value ?? today.value))
watch(model, (value) => {
  if (value) month.value = monthOf(value)
})

const days = computed(() => monthGrid(month.value, props.weekStart))
const heads = computed(() => weekHeads(props.weekStart))
const title = computed(() => monthYear(`${month.value}-01`))
const dowFormat = computed(() => new Intl.DateTimeFormat(t('ui.intlLocale'), { weekday: 'short' }))

function disabled(iso: string): boolean {
  return (props.min !== undefined && iso < props.min) || (props.max !== undefined && iso > props.max)
}
function pickToday(): void {
  month.value = monthOf(today.value)
  model.value = today.value
}
function weekend(d: Date): boolean {
  return d.getDay() === 0 || d.getDay() === 6
}
</script>

<template>
  <div class="mp-datepicker" role="dialog" :aria-label="t('ui.pickDate')" :data-variant="variant">
    <div class="mp-datepicker__head">
      <MpButton variant="ghost" size="sm" icon="bold-caret-left" :label="t('ui.previousMonth')" @click="month = shiftMonth(month, -1)" />
      <span class="mp-datepicker__month">{{ title }}</span>
      <MpButton variant="ghost" size="sm" icon="bold-caret-right" :label="t('ui.nextMonth')" @click="month = shiftMonth(month, 1)" />
    </div>
    <div class="mp-datepicker__grid" role="grid">
      <span v-for="d in heads" :key="d.getDay()" class="mp-datepicker__dow" :data-weekend="weekend(d) ? '' : undefined">{{ dowFormat.format(d).slice(0, 2) }}</span>
      <button
        v-for="d in days"
        :key="d.iso"
        type="button"
        class="mp-datepicker__day"
        :data-outside="d.outside ? '' : undefined"
        :data-state="d.iso === today ? 'today' : undefined"
        :aria-selected="d.iso === model ? 'true' : undefined"
        :data-dot="dots?.[d.iso] ? '' : undefined"
        :data-tone="dots?.[d.iso]"
        :disabled="disabled(d.iso)"
        :aria-label="date(toDate(d.iso))"
        @click="model = d.iso"
      >
        {{ d.day }}
      </button>
    </div>
    <div v-if="footer" class="mp-datepicker__foot">
      <slot name="footer">
        <MpButton variant="ghost" size="sm" @click="pickToday">{{ t('ui.today') }}</MpButton>
        <MpButton variant="primary" size="sm" :disabled="!model" @click="model && emit('confirm', model)">
          {{ model ? t('ui.pickThis', { date: date(model) }) : t('ui.pick') }}
        </MpButton>
      </slot>
    </div>
  </div>
</template>
