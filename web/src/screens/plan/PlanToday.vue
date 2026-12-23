<script setup lang="ts">
import { computed } from 'vue'
import { useRoute } from 'vue-router'
import type { PlanPayload, PlanSession } from '../../api/plans'
import { MpEmpty, MpList, MpRow, MpSection, MpSession, MpSessionList } from '../../components/ui'
import { date, dateFull, num, toDate } from '../../lib/format'
import { sportIcon, sportTone } from '../../lib/sport'
import PlanSessionFull from './PlanSessionFull.vue'
import { capital, plannedKm, shortDay, usePlanWords } from './plan'

/**
 * Plan opens here (what to do today first, the rest one tap away): today's sessions
 * in full with what the athlete may do by hand, what they did today that the plan did not ask for,
 * then the next session as one row. Before or after the plan, or in a week the plan skips, it says so.
 */
const props = defineProps<{ data: PlanPayload }>()
const emit = defineEmits<{ act: [kind: 'move' | 'skip' | 'unskip' | 'edit' | 'link' | 'unlink', session: PlanSession] }>()
const route = useRoute()
const w = usePlanWords()
const { t } = w

const block = computed(() => props.data.today_block)
const focus = computed(() => props.data.focus)
const sessions = computed(() => block.value?.sessions ?? [])
const eyebrow = computed(() => capital(dateFull(props.data.today)))
const unplanned = computed(() =>
  (block.value?.unplanned ?? []).map((a) => ({ id: a.activity_id, title: a.name ?? w.sport(a.sport_type), sub: w.figures(a, true), icon: sportIcon(a.sport_type), tone: sportTone(a.sport_type) })),
)
/** what the athlete ran today for a session planned on another day (by flex; last week's Sunday included) */
const elsewhere = computed(() => w.elsewhere(block.value?.day))
const away = computed(() => {
  const f = focus.value
  if (!f || f.reason === 'today') return null
  if (f.reason === 'before_plan') return { title: t('plan.focus.before', { date: date(f.date) }), text: t('plan.focus.in', { n: f.days_until }, f.days_until) }
  if (f.reason === 'after_plan') return { title: t('plan.focus.after', { date: date(props.data.plan?.end_date ?? f.date) }), text: t('plan.focus.afterText') }
  return { title: t('plan.focus.between'), text: t('plan.focus.betweenText', { date: date(f.date) }) }
})

/** a day of the selected week opens in place (`?dan=`); a day of another week opens that week */
function dayLink(date: string) {
  const wk = props.data.week
  if (wk && date >= wk.start_date && date <= wk.end_date) return { query: { ...route.query, dan: date } }
  const other = props.data.weeks.find((x) => date >= x.start_date && date <= x.end_date)
  return other ? { name: 'plan-week', params: { n: other.week_index }, query: { dan: date } } : { query: { ...route.query } }
}

const next = computed(() => {
  const n = props.data.next_session
  if (!n) return null
  // the week in the payload has the session in full (its range or ceiling); else the top of its dose
  const full = props.data.week?.sessions.find((s) => s.id === n.id)
  const asked = full
    ? w.dose(full)
    : n.distance_max_m !== null
      ? `${plannedKm(n.distance_max_m)}\u00a0km`
      : n.duration_max_s !== null
        ? `${num(n.duration_max_s / 60, 0)}\u00a0min`
        : null
  return {
    title: w.title({ title: n.title, name: n.name, dose_text: n.dose_text, sport_type: n.sport_type, is_rest: false }),
    target: [asked, w.sport(n.sport_type), n.is_key ? t('plan.key') : null, n.load_planned !== null ? t('plan.figure.load', { v: num(n.load_planned, 0) }) : null].filter(Boolean).join(' · '),
    day: { wd: shortDay(n.date), d: String(toDate(n.date)?.getDate() ?? '') },
    when: w.when(n.date, props.data.today),
    icon: sportIcon(n.sport_type),
    tone: sportTone(n.sport_type),
    minutes: n.duration_max_s !== null ? num(n.duration_max_s / 60, 0) : undefined,
    to: dayLink(n.date),
  }
})
</script>

<template>
  <div class="flex flex-col gap-3">
    <template v-if="!away">
      <MpSection :eyebrow="eyebrow" eyebrow-tone="accent" :title="t('plan.day.today')" title-tag="h2" />
      <PlanSessionFull
        v-for="s in sessions"
        :key="s.id"
        :session="s"
        :today="data.today"
        :hero="s.status === 'pending' && !s.is_rest && s.sport_type !== 'Rest'"
        @move="emit('act', 'move', s)"
        @skip="emit('act', 'skip', s)"
        @unskip="emit('act', 'unskip', s)"
        @edit="emit('act', 'edit', s)"
        @link="emit('act', 'link', s)"
        @unlink="emit('act', 'unlink', s)"
      />
      <MpEmpty v-if="!sessions.length" size="sm" variant="dashed" icon="duotone-calendar-dots" tone="volume" :title="t('plan.day.nothingToday')" />
      <MpList v-if="elsewhere.length" :title="t('plan.elsewhere.title')">
        <MpRow v-for="a in elsewhere" :key="a.id" :title="a.title" :sub="a.sub" :icon="a.icon" :tone="a.tone" :to="{ name: 'activity', params: { id: a.id } }" />
      </MpList>
      <MpList v-if="unplanned.length" :title="t('plan.unplanned.title')">
        <MpRow v-for="a in unplanned" :key="a.id" :title="a.title" :sub="a.sub" :icon="a.icon" :tone="a.tone" :to="{ name: 'activity', params: { id: a.id } }" />
      </MpList>
    </template>
    <MpEmpty v-else variant="card" icon="duotone-calendar-dots" tone="volume" :title="away.title" :text="away.text" />

    <template v-if="next">
      <MpSection size="sm" :eyebrow="t('plan.next')" />
      <MpSessionList>
        <MpSession :title="next.title" :target="next.target" :icon="next.icon" :tone="next.tone" state="planned" :day="next.day" :minutes="next.minutes" :state-label="next.when" :to="next.to" />
      </MpSessionList>
    </template>
  </div>
</template>
