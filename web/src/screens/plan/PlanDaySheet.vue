<script setup lang="ts">
import { computed } from 'vue'
import type { PlanDay, PlanSession } from '../../api/plans'
import { MpEmpty, MpList, MpRow, MpSheet } from '../../components/ui'
import { sportIcon, sportTone } from '../../lib/sport'
import PlanSessionFull from './PlanSessionFull.vue'
import { usePlanWords } from './plan'

/**
 * One day of the plan (`?day=` on Plan): every session on it in full with what the athlete may still
 * do by hand, what they did here for a session planned on another day (by flex, last week's Sunday
 * included), then what they did that the plan did not ask for (never counted against it).
 */
const props = defineProps<{ day: PlanDay | null; sessions: PlanSession[]; today: string }>()
const open = defineModel<boolean>('open', { default: false })
const emit = defineEmits<{ act: [kind: 'move' | 'skip' | 'unskip' | 'edit' | 'link' | 'unlink', session: PlanSession] }>()
const w = usePlanWords()
const { t } = w

const title = computed(() => (props.day ? w.when(props.day.date, props.today) : ''))
const unplanned = computed(() =>
  (props.day?.unplanned ?? []).map((a) => ({ id: a.activity_id, title: a.name ?? w.sport(a.sport_type), sub: w.figures(a, true), icon: sportIcon(a.sport_type), tone: sportTone(a.sport_type) })),
)
const elsewhere = computed(() => w.elsewhere(props.day))
</script>

<template>
  <MpSheet v-model:open="open" :title="title" icon="duotone-calendar-dots" tone="volume">
    <div v-if="day" class="flex flex-col gap-3">
      <PlanSessionFull
        v-for="s in sessions"
        :key="s.id"
        :session="s"
        :today="today"
        @move="emit('act', 'move', s)"
        @skip="emit('act', 'skip', s)"
        @unskip="emit('act', 'unskip', s)"
        @edit="emit('act', 'edit', s)"
        @link="emit('act', 'link', s)"
        @unlink="emit('act', 'unlink', s)"
      />
      <MpEmpty v-if="!sessions.length && !unplanned.length && !elsewhere.length" size="sm" variant="dashed" icon="duotone-moon" tone="recovery" :title="t('plan.day.nothing')" />
      <MpList v-if="elsewhere.length" :title="t('plan.elsewhere.title')">
        <MpRow v-for="a in elsewhere" :key="a.id" :title="a.title" :sub="a.sub" :icon="a.icon" :tone="a.tone" :to="{ name: 'activity', params: { id: a.id } }" />
      </MpList>
      <MpList v-if="unplanned.length" :title="t('plan.unplanned.title')">
        <MpRow v-for="a in unplanned" :key="a.id" :title="a.title" :sub="a.sub" :icon="a.icon" :tone="a.tone" :to="{ name: 'activity', params: { id: a.id } }" />
      </MpList>
    </div>
  </MpSheet>
</template>
