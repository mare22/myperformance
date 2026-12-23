<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import { date, monthYear } from '../../lib/format'
import { monthGrid, todayIso, weekHeads } from '../../lib/calendar'
import MpButton from './MpButton.vue'
import type { Tone } from './types'

/**
 * theme: `.mp-calendar` (sport.css) - the training month. v-model:month is 'YYYY-MM'; `days` keys
 * ISO dates to their sport dots, `load` 0-1 (tints the day with the fatigue colour) and state
 * (planned · race · future). v-model:selected is the chosen day. `legend` lists what the dots mean
 * (`load` = the load tint).
 */
const props = withDefaults(
  defineProps<{
    weekStart?: number
    today?: string
    days?: Record<string, { dots?: Tone[]; load?: number; state?: 'planned' | 'race' | 'future' }>
    legend?: Array<{ label: string; tone?: Tone; load?: boolean }>
  }>(),
  { weekStart: 1 },
)
const month = defineModel<string>('month', { required: true })
const selected = defineModel<string | null>('selected', { default: null })
const { t } = useI18n()

const today = computed(() => props.today ?? todayIso())
const grid = computed(() => monthGrid(month.value, props.weekStart))
const heads = computed(() => weekHeads(props.weekStart))
const wd = computed(() => new Intl.DateTimeFormat(t('ui.intlLocale'), { weekday: 'short' }))
const title = computed(() => monthYear(`${month.value}-01`))

function shift(by: number): void {
  const [y, m] = month.value.split('-').map(Number) as [number, number]
  const d = new Date(y, m - 1 + by, 1)
  month.value = `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}`
}
function state(iso: string, outside: boolean): string | undefined {
  if (outside) return 'muted'
  return props.days?.[iso]?.state ?? (iso > today.value ? 'future' : undefined)
}
</script>

<template>
  <div class="mp-calendar">
    <div class="mp-calendar__nav">
      <MpButton variant="ghost" size="sm" icon="bold-caret-left" :label="t('ui.previousMonth')" @click="shift(-1)" />
      <span class="mp-calendar__month">{{ title }}</span>
      <MpButton variant="ghost" size="sm" icon="bold-caret-right" :label="t('ui.nextMonth')" @click="shift(1)" />
    </div>
    <div class="mp-calendar__grid" role="grid">
      <span v-for="d in heads" :key="d.getDay()" class="mp-calendar__wd">{{ wd.format(d) }}</span>
      <button
        v-for="d in grid"
        :key="d.iso"
        type="button"
        class="mp-calendar__day"
        :data-state="state(d.iso, d.outside)"
        :aria-current="d.iso === today ? 'date' : undefined"
        :aria-selected="d.iso === selected ? 'true' : undefined"
        :aria-label="date(d.iso)"
        :style="days?.[d.iso]?.load !== undefined ? { '--mp-load': days[d.iso]!.load } : undefined"
        @click="selected = d.iso"
      >
        <span class="mp-calendar__num">{{ d.day }}</span>
        <span class="mp-calendar__dots"><i v-for="(tone, i) in days?.[d.iso]?.dots ?? []" :key="i" :data-tone="tone" /></span>
      </button>
    </div>
    <div v-if="legend?.length" class="mp-calendar__legend">
      <span v-for="item in legend" :key="item.label" :data-tone="item.load ? undefined : item.tone" :data-variant="item.load ? 'load' : undefined">{{ item.label }}</span>
    </div>
  </div>
</template>
