<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import {
  MpAlert,
  MpCalendar,
  MpCard,
  MpEmpty,
  MpInfoSheet,
  MpKpi,
  MpKpiGrid,
  MpList,
  MpRow,
  MpSheet,
  MpSkeleton,
  type SportTone,
  type Tone,
} from '../../../components/ui'
import { useActivityCalendarQuery } from '../../../api/training/queries'
import type { TrainingFilters } from '../../../api/training/filters'
import type { CalendarDay } from '../../../api/training/types'
import { WEEK_START_ISO, monthOf } from '../../../lib/calendar'
import { dateWeekday, distance, duration, hoursMinutes, num } from '../../../lib/format'
import { sportIcon, sportTone } from '../../../lib/sport'
import { useTrainingWords } from '../shared'

/**
 * The month view of the feed (theme tpl-training's calendar card): sport dots per day, the day
 * tinted by its load against the user's own quartiles (the server's `heat`), the month's numbers,
 * and the chosen day's sessions as rows. The same filters as the list, minus the window. A
 * future or before-the-data day has no numbers; a rest day is a real zero.
 */
const props = defineProps<{ filters: TrainingFilters; weekStart?: string }>()
const month = defineModel<string | null>('month', { default: null })
const { t } = useI18n()
const words = useTrainingWords()

const shown = computed({
  get: () => month.value ?? monthOf(),
  set: (m: string) => (month.value = m === monthOf() ? null : m),
})
const params = computed(() => {
  const { range: _r, start: _s, end: _e, ...rest } = props.filters
  return { ...rest, month: shown.value }
})
const query = useActivityCalendarQuery(params)
const data = computed(() => query.data.value)
const selected = ref<string | null>(null)
watch(shown, () => (selected.value = null))

const days = computed(() => {
  const out: Record<string, { dots?: Tone[]; load?: number; state?: 'future' }> = {}
  const d = data.value
  if (!d) return out
  const levels = Math.max(d.heat.levels - 1, 1)
  for (const day of d.days) {
    const tones = [...new Set(day.sports.map((s) => sportTone(s)))] as SportTone[]
    out[day.date] = {
      dots: tones.slice(0, 3),
      load: day.heat !== null && day.heat > 0 ? day.heat / levels : undefined,
      state: day.state === 'future' ? 'future' : undefined,
    }
  }
  return out
})
const legend = computed(() => {
  const d = data.value
  const tones = new Map<string, string>()
  for (const day of d?.days ?? []) for (const s of day.sports) if (!tones.has(sportTone(s))) tones.set(sportTone(s), words.sport(s))
  return [...[...tones].map(([tone, label]) => ({ label, tone: tone as Tone })), { label: t('screens.feed.calendar.legendLoad'), load: true }]
})
const weekStart = computed(() => WEEK_START_ISO[props.weekStart ?? data.value?.week_start ?? 'monday'] ?? 1)

const day = computed<CalendarDay | undefined>(() => data.value?.days.find((d) => d.date === selected.value))
const totals = computed(() => data.value?.totals)
const heatOpen = ref(false)
</script>

<template>
  <MpCard :title="t('screens.feed.calendar.title')" icon="duotone-calendar-dots" tone="fatigue" :info="t('screens.feed.calendar.heatInfo')" :info-open="heatOpen" @info="heatOpen = true">
    <MpAlert v-if="query.isError.value" tone="watch" variant="compact" :text="t('screens.feed.calendar.error')" />
    <MpCalendar v-model:month="shown" v-model:selected="selected" :week-start="weekStart" :today="data?.today" :days="days" :legend="legend" />
    <MpKpiGrid v-if="totals" :cols="2">
      <MpKpi size="sm" variant="plain" :label="t('screens.feed.calendar.sessions')" :value="num(totals.sessions)" />
      <MpKpi size="sm" variant="plain" :label="t('screens.feed.calendar.distance')" :value="totals.distance_m === null ? null : distance(totals.distance_m)" unit="km" />
      <MpKpi size="sm" variant="plain" :label="t('screens.feed.calendar.time')" :value="hoursMinutes(totals.moving_time_s)" unit="h" />
      <MpKpi
        size="sm"
        variant="plain"
        :label="t('screens.feed.calendar.load')"
        :value="totals.load === null ? null : num(totals.load)"
        :sub="totals.load_partial ? t('screens.feed.calendar.loadFloor') : undefined"
      />
    </MpKpiGrid>
    <MpSkeleton v-else-if="query.isPending.value" shape="row" />
    <MpAlert v-else-if="data?.totals_unavailable" tone="info" variant="compact" :text="t('screens.feed.calendar.monthUnavailable')" />

    <template v-if="day">
      <MpList v-if="day.activities.length" :title="dateWeekday(day.date)" :count="day.activities.length" variant="plain">
        <MpRow
          v-for="a in day.activities"
          :key="a.id"
          :to="{ name: 'activity', params: { id: a.id } }"
          :icon="sportIcon(a.sport_type)"
          :tone="sportTone(a.sport_type)"
          :title="words.title({ name: a.name, sport_type: a.sport_type })"
          :sub="[words.sport(a.sport_type), a.distance_m === null ? '' : `${distance(a.distance_m)}\u00a0km`].filter(Boolean).join(' · ')"
          :trailing="a.moving_time_s === null ? null : duration(a.moving_time_s)"
        />
      </MpList>
      <MpEmpty
        v-else
        size="sm"
        variant="dashed"
        :title="dateWeekday(day.date)"
        :text="day.state === 'future' ? t('screens.feed.calendar.futureDay') : day.state === 'before_data' ? t('screens.feed.calendar.beforeData') : t('screens.feed.calendar.noneDay')"
      />
    </template>
  </MpCard>
  <MpSheet v-model:open="heatOpen" :title="t('screens.feed.calendar.heatTerm')" variant="info">
    <MpInfoSheet :term="t('screens.feed.calendar.heatTerm')" icon="duotone-calendar-dots" tone="fatigue" :def="t('screens.feed.calendar.heatDef')" />
  </MpSheet>
</template>
