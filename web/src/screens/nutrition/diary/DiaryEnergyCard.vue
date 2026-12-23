<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import type { DiaryPayload } from '../../../api/nutrition'
import { MpCard, MpEnergy } from '../../../components/ui'
import { kcal } from '../../../lib/format'

/**
 * The day's energy as MyFitnessPal lays it out: Cilj − Hrana + Trening = Preostalo, with the ring
 * of what is eaten against the goal plus training. Every number is the API's (DiaryPayload.energy):
 * nothing logged is a dash (never 0 eaten), a meal still waiting makes food a floor ("≥") and what is
 * left an upper bound ("≤", the ring's open part segmented) - also below zero: "≤ −630" left is
 * "≥ 630" over -, over the goal is the same hue hatched with the words "preko cilja" - never red.
 * The goal's makings sit behind the "i".
 */
const props = defineProps<{ day: DiaryPayload; window: string; pendingSums: boolean; infoOpen?: boolean; wide?: boolean }>()
const emit = defineEmits<{ info: [] }>()
const { t } = useI18n()

const MINUS = '−'
const e = computed(() => props.day.energy)
/** food is a floor: a meal waits to be processed, or a write is still on its way (sums are the server's) */
const floor = computed(() => e.value.food_floor || props.pendingSums)

const ring = computed(() => {
  const en = e.value
  const total = en.total_goal_kcal
  const food = en.food_kcal
  if (total === null || en.goal_kcal === null) {
    return { value: null, display: '', sub: '', label: t('nutrition.diary.energy.noGoalLabel') }
  }
  if (food === null) {
    return { value: null, display: '', sub: '', label: t('nutrition.diary.energy.nothingLabel', { goal: kcal(total) }) }
  }
  const remaining = en.remaining_kcal ?? total - food
  if (en.over) {
    // with a meal still waiting the day is over by at least this much: a bound, like "left"
    return {
      value: 1,
      over: true,
      floor: floor.value,
      display: `${floor.value ? '≥ ' : ''}${kcal(Math.abs(remaining))}`,
      sub: t('nutrition.diary.energy.over'),
      label: t(floor.value ? 'nutrition.diary.energy.overAtLeastLabel' : 'nutrition.diary.energy.overLabel', { n: kcal(Math.abs(remaining)) }),
    }
  }
  return {
    value: total > 0 ? food / total : 0,
    floor: floor.value,
    display: kcal(remaining),
    sub: floor.value ? t('nutrition.diary.energy.leftAtMost') : t('nutrition.diary.energy.left'),
    label: t(floor.value ? 'nutrition.diary.energy.leftAtMostLabel' : 'nutrition.diary.energy.leftLabel', { n: kcal(remaining) }),
  }
})

const terms = computed(() => {
  const en = e.value
  const ge = '≥ '
  const le = '≤ '
  const food = en.food_kcal === null ? '—' : `${MINUS} ${floor.value ? ge : ''}${kcal(en.food_kcal)}`
  // a day still ahead: its training is not known yet (a dash, not "+ 0")
  const ex = en.exercise_kcal === null || props.day.is_future ? '—' : `+ ${kcal(en.exercise_kcal)}`
  let left = '—'
  if (en.remaining_kcal !== null) {
    const r = en.remaining_kcal
    left = `= ${floor.value ? le : ''}${r < 0 ? MINUS : ''}${kcal(Math.abs(r))}`
  }
  return [
    { value: en.goal_kcal === null ? '—' : kcal(en.goal_kcal), label: t('nutrition.diary.energy.goal') },
    { value: food, label: t('nutrition.diary.energy.food') },
    { value: ex, label: t('nutrition.diary.energy.exercise'), tone: 'volume' as const },
    { value: left, label: t('nutrition.diary.energy.remaining'), tone: 'kcal' as const },
  ]
})

/** Where the goal comes from, in one line: the user's own base, or the estimate with its range. */
const note = computed(() => {
  const en = e.value
  const g = props.day.goal
  const parts: string[] = []
  // the base before the adjustment (goal_kcal already holds it): the adjustment is named after it
  const b = g.base
  const base = b.kcal ?? en.goal_kcal
  if (en.not_computable === 'no_base' || en.goal_kcal === null) parts.push(t('nutrition.diary.energy.noteNoBase'))
  else if (en.goal_source === 'athlete') parts.push(t('nutrition.diary.energy.noteOwn', { kcal: kcal(base) }))
  else if (b.low !== null && b.high !== null && b.low !== b.high)
    parts.push(t('nutrition.diary.energy.noteEstimateRange', { kcal: kcal(base), low: kcal(b.low), high: kcal(b.high) }))
  else parts.push(t('nutrition.diary.energy.noteEstimate', { kcal: kcal(base) }))
  if (g.adjustment_kcal) parts.push(t('nutrition.diary.energy.noteAdjust', { kcal: (g.adjustment_kcal > 0 ? '+' : MINUS) + kcal(Math.abs(g.adjustment_kcal)) }))
  if (props.day.is_future) parts.push(t('nutrition.diary.energy.noteFuture'))
  else if (props.day.freshness.stale) parts.push(t('nutrition.diary.energy.noteStale', { n: props.day.freshness.activities_missing_energy }, props.day.freshness.activities_missing_energy))
  return parts.join(' · ')
})
</script>

<template>
  <MpCard :title="t('nutrition.diary.energy.title')" :window="window" icon="duotone-fire" tone="kcal" :info="t('nutrition.diary.energy.info')" :info-open="infoOpen" @info="emit('info')">
    <MpEnergy :ring="ring" :terms="terms" :note="note" :ring-size="wide ? 'lg' : 'md'" />
  </MpCard>
</template>
