<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import type { TargetRace } from '../../api/training'
import { MpBignum, MpCard } from '../../components/ui'
import { dateFull, distance, num } from '../../lib/format'
import { capital } from './today'

/** The next race as a doorway to Rekordi (its prediction and caveats live there). */
const props = defineProps<{ race: TargetRace }>()
const { t } = useI18n()

const subtitle = computed(() => {
  const when = capital(dateFull(props.race.date))
  return props.race.days_until > 0 ? `${when} · ${t('screens.today.race.in', { n: props.race.days_until }, props.race.days_until)}` : when
})
const base = computed(() => {
  const parts: string[] = []
  if (props.race.distance_m) parts.push(`${distance(props.race.distance_m)}\u00a0km`)
  if (props.race.priority) parts.push(t('screens.today.race.priority', { p: props.race.priority }))
  return parts.join(' · ') || undefined
})
</script>

<template>
  <MpCard :to="{ name: 'records' }" tone="prediction" icon="duotone-flag-checkered" :title="race.name" :subtitle="subtitle">
    <MpBignum
      v-if="race.days_until > 0"
      size="sm"
      variant="tone"
      :label="t('screens.today.race.until')"
      :value="num(race.days_until, 0)"
      :unit="t('screens.today.race.days', race.days_until)"
      :base="base"
    />
    <MpBignum v-else size="sm" variant="tone" :label="t('screens.today.race.title')" :value="t('screens.today.race.today')" :base="base" />
  </MpCard>
</template>
