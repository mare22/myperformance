<script setup lang="ts">
import { computed, ref } from 'vue'
import type { PlanBlock, PlanWeekSummary } from '../../api/plans'
import { MpBadge, MpButton, MpCard, MpList, MpProgress, MpRow } from '../../components/ui'
import { dateSpan, distance, num } from '../../lib/format'
import { kindTone, plannedKm, usePlanWords } from './plan'

/**
 * The block (theme tpl-plan "Blok"): where this week sits in it, the finished weeks as a count
 * beside a count ("12 od 14 urađeno"), then every week as a compact row - its kind as a chip, its
 * dates and purpose, km done against planned (or what is planned ahead) and its counts. Each row
 * opens that week. A long plan shows the weeks around this one first; the rest is one tap away.
 */
const props = defineProps<{ block: PlanBlock; weeks: PlanWeekSummary[]; selected: number | null; title: string }>()
const w = usePlanWords()
const { t } = w

const position = computed(() => props.block.current_position)
const all = ref(false)
const WINDOW = 12
const shown = computed(() => {
  if (all.value || props.weeks.length <= WINDOW) return props.weeks
  const at = Math.max(0, props.weeks.findIndex((x) => x.state === 'current'))
  const from = Math.max(0, Math.min(at - 2, props.weeks.length - WINDOW))
  return props.weeks.slice(from, from + WINDOW)
})

const rows = computed(() =>
  shown.value.map((wk) => {
    const runM = wk.actual?.run_distance_m ?? null
    const planM = wk.planned.run_distance_max_m
    const started = wk.actual !== null
    return {
      key: wk.week_index,
      title: t('plan.weekShort', { n: wk.week_index }),
      kind: w.kind(wk.kind),
      tone: kindTone(wk.kind),
      sub: [dateSpan(wk.start_date, wk.end_date), wk.purpose].filter(Boolean).join(' · '),
      trailing: started ? (runM !== null ? distance(runM) : null) : planM !== null ? plannedKm(planM) : null,
      trailingUnit: started ? (planM !== null ? `/ ${plannedKm(planM)} km` : 'km') : t('plan.kmPlanned'),
      trailingSub: started ? t('plan.counts', { done: num(wk.counts.done), of: num(wk.counts.training) }) : t('plan.sessionsPlanned', { n: wk.counts.training }, wk.counts.training),
      current: wk.state === 'current',
      selected: wk.week_index === props.selected,
    }
  }),
)
const done = computed(() =>
  props.block.completed_training ? t('plan.block.done', { done: num(props.block.completed_done ?? 0), of: num(props.block.completed_training) }) : t('plan.block.noneDone'),
)
const window = computed(() => (position.value ? t('plan.block.position', { n: position.value, of: props.block.weeks_total }) : t('plan.block.weeks', { n: props.block.weeks_total }, props.block.weeks_total)))
</script>

<template>
  <MpCard :title="title" :window="window" icon="duotone-stairs" tone="fitness">
    <div class="flex flex-col gap-3">
      <MpProgress
        tone="fitness"
        :label="t('plan.block.finished')"
        :value="block.weeks_total ? block.weeks_done / block.weeks_total : null"
        :display="num(block.weeks_done)"
        :display-unit="t('plan.block.ofWeeks', { n: block.weeks_total })"
      >
        <template #foot-start>{{ done }}</template>
        <template #foot-end>{{ block.days_to_end > 0 ? t('plan.block.daysLeft', { n: block.days_to_end }, block.days_to_end) : t('plan.block.over') }}</template>
      </MpProgress>
      <MpList variant="plain">
        <MpRow
          v-for="r in rows"
          :key="r.key"
          :title="r.title"
          :sub="r.sub"
          :trailing="r.trailing"
          :trailing-unit="r.trailingUnit"
          :trailing-sub="r.trailingSub"
          :state="r.current ? 'today' : undefined"
          :selected="r.selected"
          :to="{ name: 'plan-week', params: { n: r.key } }"
        >
          <template #title>{{ r.title }} <MpBadge v-if="r.kind" size="sm" :tone="r.tone">{{ r.kind }}</MpBadge></template>
        </MpRow>
      </MpList>
      <div v-if="weeks.length > shown.length || all" class="flex">
        <MpButton variant="ghost" size="sm" :icon="all ? 'regular-caret-down' : 'regular-list-bullets'" @click="all = !all">
          {{ all ? t('plan.block.fewer') : t('plan.block.all', { n: weeks.length }) }}
        </MpButton>
      </div>
    </div>
  </MpCard>
</template>
