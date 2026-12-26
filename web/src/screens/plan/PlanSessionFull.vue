<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useWorkoutTraceQuery, type PlanSession } from '../../api/plans'
import { MpBadge, MpButton, MpCard, MpCardNote, MpList, MpMenuItem, MpRow, MpSheet, MpStatus, MpWorkout } from '../../components/ui'
import { num } from '../../lib/format'
import { isFoot, sportIcon, sportTone } from '../../lib/sport'
import { isRest, plainMarkdown, sessionIcon, sessionTone, statusTone, usePlanWords } from './plan'
import { mainStep, useWorkoutView } from './workout'

/**
 * One session in full (Plan's today block and the day sheet). It answers "what do I do today" at a
 * glance: the short name, then - when the server read the prose into parts - the workout as bars
 * you tap, the pills under them saying the chosen part's time, zone, speed and grade. Done, the
 * same bars dim under the activity's HR and two badges say how long and how many minutes were in
 * the target zone (counts, never a percentage). The rest of the prose is one note; the prescription
 * verbatim is one tap away ("Full description"). Move and edit stay on the card, the rarer actions are
 * behind "⋯". Every line describes, none scolds; "unknown" says the watch has not synced.
 */
const props = defineProps<{ session: PlanSession; today: string; hero?: boolean }>()
const emit = defineEmits<{ move: []; skip: []; unskip: []; edit: []; link: []; unlink: [] }>()
const w = usePlanWords()
const { t } = w
const wv = useWorkoutView()

const s = computed(() => props.session)
const rest = computed(() => isRest(s.value))
const title = computed(() => w.title(s.value))
const subtitle = computed(() => {
  if (rest.value) return undefined
  const parts = [w.dose(s.value), w.sport(s.value.sport_type)]
  if (s.value.is_key) parts.push(t('plan.key'))
  if (s.value.start_time) parts.push(s.value.start_time.slice(0, 5))
  return parts.filter(Boolean).join(' · ')
})
const workout = computed(() => (rest.value ? null : s.value.workout))
const finished = computed(() => ['done', 'moved', 'skipped', 'honoured', 'deviation'].includes(s.value.status ?? ''))
const happened = computed(() => s.value.status === 'done' || s.value.status === 'moved')

// the done session's HR: the first of its activities that is on foot (the plan is time on foot)
const traced = computed(() => {
  if (!workout.value || !happened.value) return null
  const a = s.value.actual_activities.find((x) => isFoot(x.sport_type)) ?? s.value.actual_activities[0]
  return a?.activity_id ?? null
})
const traceQuery = useWorkoutTraceQuery(() => (traced.value ? s.value.id : null), traced)
const trace = computed(() => (traced.value ? (traceQuery.data.value ?? null) : null))

const selected = ref(0)
watch(
  () => [s.value.id, workout.value?.steps.length],
  () => {
    selected.value = workout.value ? mainStep(workout.value) : 0
  },
  { immediate: true },
)
const view = computed(() => (workout.value ? wv.view(workout.value, selected.value, trace.value) : null))

/** Done: how long it took and the minutes in the target zone - two badges, no sentence. */
const badges = computed(() => {
  if (!happened.value || !workout.value) return []
  const out: Array<{ tone: 'better' | 'hr'; icon: 'regular-check' | 'regular-heartbeat'; text: string }> = []
  const moving = s.value.actual?.moving_time_s
  if (moving) out.push({ tone: 'better', icon: 'regular-check', text: t('plan.workout.done', { min: num(moving / 60, 0) }) })
  const tr = trace.value
  if (tr?.in_s !== null && tr?.in_s !== undefined && tr.target) {
    const min = num(tr.in_s / 60, 0)
    out.push({
      tone: 'hr',
      icon: 'regular-heartbeat',
      text: tr.target.zone_index !== null ? t('plan.workout.inZone', { min, zone: `Z${tr.target.zone_index + 1}` }) : t('plan.workout.inTarget', { min }),
    })
  }
  return out
})

const activities = computed(() =>
  s.value.actual_activities.map((a) => ({
    id: a.activity_id,
    title: a.name ?? w.sport(a.sport_type),
    sub: w.figures(a, !workout.value),
    icon: sportIcon(a.sport_type),
    tone: sportTone(a.sport_type),
  })),
)
/**
 * What became of it, in words - only what the card does not already show: with a workout the bars,
 * the badges and the status say done and how; "moved" is the status, not two more sentences.
 */
const lines = computed(() => {
  if (!happened.value) return w.outcome(s.value, props.today)
  const out: string[] = []
  const c = workout.value ? null : w.comparison(s.value)
  if (c) out.push(c)
  const n = s.value.day_offset
  if (s.value.status === 'done' && n > 0) out.push(t('plan.outcome.later', { n }, n))
  if (s.value.status === 'done' && n < 0) out.push(t('plan.outcome.earlier', { n: -n }, -n))
  if (s.value.estimator_mismatch && !workout.value) out.push(t('plan.outcome.estimator'))
  return out
})
const note = computed(() => s.value.rest ?? (s.value.workout || s.value.name ? null : plainMarkdown(s.value.prescription_md)))
/** The prescription verbatim, behind "Full description" - unless it says no more than the name and the note. */
const full = computed(() => {
  const text = plainMarkdown(s.value.prescription_md)
  const bare = (x: string | null | undefined) => (x ?? '').trim().replace(/\.$/, '')
  if (!text || bare(text) === bare(title.value) || bare(text) === bare(note.value) || bare(text) === bare(`${title.value}. ${note.value ?? ''}`)) return null
  return text
})
const plannedLoad = computed(() => {
  if (rest.value) return null
  return s.value.load_planned === null ? t('plan.loadDash') : t('plan.loadPlanned', { v: num(s.value.load_planned, 0) })
})
const statusWord = computed(() => (s.value.status === 'pending' && !rest.value ? null : w.status(s.value.status)))
const can = computed(() => s.value.editable)
const showFull = ref(false)
const menuOpen = ref(false)
const menu = computed(() => {
  const out: Array<{ key: 'skip' | 'unskip' | 'link' | 'unlink'; icon: 'regular-prohibit' | 'regular-arrow-counter-clockwise' | 'regular-link' | 'regular-link-break' }> = []
  if (can.value.skip && !finished.value) out.push({ key: 'skip', icon: 'regular-prohibit' })
  if (s.value.status === 'skipped') out.push({ key: 'unskip', icon: 'regular-arrow-counter-clockwise' })
  if (can.value.link && !s.value.linked_activity_id && !finished.value && s.value.date <= props.today) out.push({ key: 'link', icon: 'regular-link' })
  if (s.value.linked_activity_id) out.push({ key: 'unlink', icon: 'regular-link-break' })
  return out
})
function act(key: 'skip' | 'unskip' | 'link' | 'unlink') {
  menuOpen.value = false
  if (key === 'skip') emit('skip')
  else if (key === 'unskip') emit('unskip')
  else if (key === 'link') emit('link')
  else emit('unlink')
}
</script>

<template>
  <MpCard :variant="hero ? 'hero' : undefined" :tone="sessionTone(s)" :icon="sessionIcon(s)" :title="title" :subtitle="subtitle">
    <template v-if="statusWord" #header-end>
      <MpStatus size="sm" :tone="statusTone(s.status)">{{ statusWord }}</MpStatus>
    </template>
    <div class="flex flex-col gap-3">
      <MpWorkout
        v-if="workout && view"
        v-model:selected="selected"
        :parts="view.parts"
        :guides="view.guides"
        :ticks="view.ticks"
        :mode="trace?.hr_per_min ? 'done' : 'plan'"
        :spacer="view.spacer"
        :trace="view.trace"
        :end="view.end"
        :name="view.name"
        :targets="view.targets"
        :label="t('plan.workout.label')"
      />
      <div v-if="badges.length" class="flex flex-wrap gap-2">
        <MpBadge v-for="b in badges" :key="b.icon" :tone="b.tone" :icon="b.icon" size="md">{{ b.text }}</MpBadge>
      </div>
      <MpList v-if="activities.length" variant="plain">
        <MpRow v-for="a in activities" :key="a.id" :title="a.title" :sub="a.sub" :icon="a.icon" :tone="a.tone" :to="{ name: 'activity', params: { id: a.id } }" />
      </MpList>
      <MpCardNote v-for="line in lines" :key="line">{{ line }}</MpCardNote>
      <MpCardNote v-if="note">{{ note }}</MpCardNote>
      <MpCardNote v-if="s.note" mono>{{ s.note }}</MpCardNote>
      <div v-if="!rest || can.move || menu.length || full" class="flex flex-wrap items-center gap-2">
        <MpButton v-if="can.move && !rest" variant="ghost" size="sm" icon="regular-arrows-horizontal" @click="emit('move')">{{ t('plan.action.move') }}</MpButton>
        <MpButton variant="ghost" size="sm" icon="regular-pencil-simple" @click="emit('edit')">{{ can.dose ? t('plan.action.edit') : t('plan.action.note') }}</MpButton>
        <MpButton v-if="full || plannedLoad" variant="ghost" size="sm" :icon-end="showFull ? 'regular-caret-up' : 'regular-caret-down'" :aria-expanded="showFull ? 'true' : 'false'" @click="showFull = !showFull">{{ t('plan.workout.full') }}</MpButton>
        <span class="flex-1" />
        <MpButton v-if="menu.length" variant="ghost" size="sm" icon="regular-dots-three" :label="t('plan.workout.more')" @click="menuOpen = true" />
      </div>
      <template v-if="showFull">
        <MpCardNote v-if="full">{{ full }}</MpCardNote>
        <MpCardNote v-if="plannedLoad">{{ plannedLoad }}</MpCardNote>
      </template>
    </div>
  </MpCard>
  <MpSheet v-if="menu.length" v-model:open="menuOpen" :title="title" variant="menu">
    <div role="menu" :aria-label="t('plan.workout.more')">
      <MpMenuItem v-for="m in menu" :key="m.key" :icon="m.icon" :label="t(`plan.action.${m.key}`)" @click="act(m.key)" />
    </div>
  </MpSheet>
</template>
