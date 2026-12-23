<script setup lang="ts">
import { computed } from 'vue'
import type { RouteLocationRaw } from 'vue-router'
import type { MealSlot, PlanDay } from '../../../api/nutrition'
import { MpCard, MpCardNote, MpList, MpRow } from '../../../components/ui'
import { dateFull } from '../../../lib/format'
import { capital, dayPlannedText, plannedText, usePlanWords } from './plan'

/**
 * The next day's meals in a few lines at the foot of the day, so "what is tomorrow" never needs a
 * tap away from today. A tap opens that day.
 */
const props = defineProps<{ day: PlanDay; slots: MealSlot[]; to: RouteLocationRaw; tomorrow: boolean }>()
const { t, slotName } = usePlanWords()

const lines = computed(() =>
  props.slots
    .map((slot) => {
      const es = props.day.entries.filter((e) => e.slot === slot)
      if (!es.length) return null
      const block = props.day.slots.find((b) => b.slot === slot)
      return { slot, title: es.map((e) => e.title).join(' + '), kcal: plannedText(block?.planned) }
    })
    .filter((l): l is { slot: MealSlot; title: string; kcal: string } => l !== null),
)
const heading = computed(() => (props.tomorrow ? t('nutrition.plan.tomorrow.title') : capital(dateFull(props.day.date))))
const sum = computed(() => {
  const text = dayPlannedText(props.day)
  return text === null ? null : t('nutrition.plan.tomorrow.sum', { kcal: text })
})
</script>

<template>
  <MpCard :title="heading" :subtitle="tomorrow ? capital(dateFull(day.date)) : undefined" :window="day.context ?? undefined" icon="duotone-calendar-check" tone="kcal" :to="to">
    <MpList variant="plain">
      <MpRow v-for="l in lines" :key="l.slot" size="sm" :title="l.title" :sub="slotName(l.slot)" :trailing="l.kcal" trailing-unit="kcal" />
    </MpList>
    <MpCardNote v-if="sum">{{ sum }}</MpCardNote>
  </MpCard>
</template>
