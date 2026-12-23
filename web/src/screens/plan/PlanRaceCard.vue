<script setup lang="ts">
import { computed } from 'vue'
import type { PlanGoalRace } from '../../api/plans'
import { MpBignum, MpCard } from '../../components/ui'
import { dateFull, distance, num } from '../../lib/format'
import { capital, usePlanWords } from './plan'

/** The race the plan leads to: its countdown (the API's and nothing else), a doorway to Sezona. */
const props = defineProps<{ race: PlanGoalRace }>()
const { t } = usePlanWords()

const subtitle = computed(() => {
  const when = capital(dateFull(props.race.date))
  return props.race.days_until > 0 ? `${when} · ${t('plan.race.in', { n: props.race.days_until }, props.race.days_until)}` : when
})
const base = computed(() => {
  const parts: string[] = []
  if (props.race.distance_m) parts.push(`${distance(props.race.distance_m)} km`)
  if (props.race.priority) parts.push(t('plan.race.priority', { p: props.race.priority }))
  if (props.race.week_index) parts.push(t('plan.race.week', { n: props.race.week_index }))
  return parts.join(' · ') || undefined
})
</script>

<template>
  <MpCard :to="{ name: 'plan-season' }" tone="prediction" icon="duotone-flag-checkered" :title="race.name" :subtitle="subtitle">
    <MpBignum
      v-if="!race.is_past && race.days_until > 0"
      size="sm"
      variant="tone"
      :label="t('plan.race.until')"
      :value="num(race.days_until, 0)"
      :unit="t('plan.race.days', race.days_until)"
      :base="base"
    />
    <MpBignum v-else size="sm" variant="tone" :label="t('plan.race.title')" :value="race.is_past ? t('plan.race.past') : t('plan.race.today')" :base="base" />
  </MpCard>
</template>
