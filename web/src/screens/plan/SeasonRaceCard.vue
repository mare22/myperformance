<script setup lang="ts">
import { computed } from 'vue'
import type { SeasonRace } from '../../api/plans'
import { MpBignum, MpCard } from '../../components/ui'
import { dateFull, distance, duration, num } from '../../lib/format'
import { capital, usePlanWords } from './plan'

/**
 * A race of the season (theme tpl-plan race card): the countdown, then today's prediction with its
 * range and the goal when there is one (the models of Records; a doorway there for how it is made),
 * or, when the models cannot predict it, why - in words. A countdown is the API's and nothing else.
 */
const props = defineProps<{ race: SeasonRace; goal?: boolean }>()
const { t } = usePlanWords()

const subtitle = computed(() => {
  const when = capital(dateFull(props.race.date))
  if (props.race.is_past) return when
  return props.race.days_until > 0 ? `${when} · ${t('plan.race.in', { n: props.race.days_until }, props.race.days_until)}` : `${when} · ${t('plan.race.today')}`
})
const p = computed(() => props.race.prediction)
const predicted = computed(() => !props.race.is_past && props.race.predictable && !!p.value?.predictable && p.value.consensus_s !== null)
const facts = computed(() => {
  const parts: string[] = []
  if (props.race.distance_m) parts.push(`${distance(props.race.distance_m)} km`)
  if (props.race.elevation_gain_m) parts.push(t('plan.race.climb', { v: num(props.race.elevation_gain_m, 0) }))
  if (props.race.priority) parts.push(t('plan.race.priority', { p: props.race.priority }))
  return parts.join(' · ')
})
const base = computed(() => {
  const r = p.value?.range_s
  return [predicted.value && r ? t('plan.race.range', { lo: duration(r[0]), hi: duration(r[1]) }) : null, facts.value || null].filter(Boolean).join(' · ') || undefined
})
const reason = computed(() => {
  if (props.race.is_past || predicted.value) return null
  if (props.race.format === 'backyard') return t('plan.race.why.backyard')
  if (!props.race.distance_m) return t('plan.race.why.noDistance')
  return t('plan.race.why.generic')
})
</script>

<template>
  <MpCard :to="{ name: 'records' }" tone="prediction" icon="duotone-flag-checkered" :title="race.name" :subtitle="subtitle" :variant="goal ? 'tone' : 'interactive'">
    <MpBignum
      v-if="predicted"
      size="sm"
      variant="tone"
      :label="t('plan.race.prediction')"
      :value="duration(p!.consensus_s)"
      :goal="race.goal_time_s ? t('plan.race.goal', { t: duration(race.goal_time_s) }) : undefined"
      :base="base"
    />
    <MpBignum
      v-else-if="!race.is_past && race.days_until > 0"
      size="sm"
      variant="tone"
      :label="t('plan.race.until')"
      :value="num(race.days_until, 0)"
      :unit="t('plan.race.days', race.days_until)"
      :base="[reason, facts].filter(Boolean).join(' · ') || undefined"
    />
    <MpBignum v-else size="sm" variant="tone" :label="t('plan.race.title')" :value="race.is_past ? t('plan.race.past') : t('plan.race.today')" :base="facts || undefined" />
  </MpCard>
</template>
