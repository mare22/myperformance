<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import type { DiaryPayload } from '../../../api/nutrition'
import { MpBars, MpCard, MpCardNote } from '../../../components/ui'
import { dateRange, kcal, weekday } from '../../../lib/format'

/**
 * The day's week beside it (desktop side column): one bar per day, eaten against that day's goal
 * (the tick), from DiaryPayload.week. A day with nothing logged is a dash - a gap, never 0; a day with
 * a meal still waiting prints "≥"; a day ahead has no goal. Counts only, no average here (Statistics
 * -> Nutrition keeps the means over whole days).
 */
const props = defineProps<{ day: DiaryPayload }>()
const { t } = useI18n()

const days = computed(() => props.day.week.days)
const scale = computed(() => {
  const values = days.value.flatMap((d) => [d.kcal ?? 0, d.goal_kcal ?? 0])
  return Math.max(1, ...values) * 1.08
})
const rows = computed(() =>
  days.value.map((d) => ({
    key: d.date,
    label: weekday(d.date),
    value: d.logged && d.kcal !== null ? d.kcal / scale.value : null,
    text: d.logged && d.kcal !== null ? (d.floor ? '≥ ' : '') + kcal(d.kcal) : null,
    unit: 'kcal',
    goal: d.goal_kcal !== null ? d.goal_kcal / scale.value : undefined,
    today: d.date === props.day.date,
  })),
)
const logged = computed(() => days.value.filter((d) => d.logged).length)
const past = computed(() => days.value.filter((d) => !d.is_future).length)
</script>

<template>
  <MpCard :title="t('nutrition.diary.week.title')" :window="dateRange(day.week.start, day.week.end)" icon="duotone-chart-bar-horizontal" tone="kcal">
    <MpBars :rows="rows" :label="t('nutrition.diary.week.label')" tone="kcal" />
    <MpCardNote>{{ t('nutrition.diary.week.note', { n: logged, of: past }, past) }}</MpCardNote>
  </MpCard>
</template>
