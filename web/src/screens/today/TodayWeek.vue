<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import type { PlannedSession, TodayPayload } from '../../api/training'
import { MpCard, MpList, MpRow, MpSession, MpSessionList, MpWeekstrip, MpWeekstripHead, type DeltaProps, type WeekDay } from '../../components/ui'
import { dateRange, dateWeekday, distance, duration, num, pace } from '../../lib/format'
import { isFoot, sportIcon, sportName, sportTone } from '../../lib/sport'
import { card, capital, planTitle, plannedKm, plannedMinutes, plannedWeekKm, sessionLook, stripDay, work } from './today'

/**
 * "Ova nedelja" (theme tpl-danas): this week's running kilometres against the same days of last
 * week, the plan's running kilometres as the goal when a plan covers the week, and the week strip
 * with today inside it (Runna). Tapping a day lists what was done and what was planned on it;
 * each session is a doorway to its activity. Each planned session carries the plan screen's own
 * status (skipped, moved, open, unknown, missed), never one guessed from the calendar, and never a
 * percentage.
 */
const props = defineProps<{ data: TodayPayload }>()
const { t, te } = useI18n()

const selected = ref(props.data.today)
watch(() => props.data.today, (v) => (selected.value = v))

const strip = computed(() => props.data.week_strip)
const days = computed<WeekDay[]>(() => strip.value.days.map((d) => stripDay(d, selected.value)))

const kmCard = computed(() => card(props.data.week_runs, 'distance_m'))
const goalM = computed(() => plannedWeekKm(strip.value.days))
const head = computed(() => {
  const c = kmCard.value
  const value = c?.value ?? 0
  const delta: DeltaProps | undefined =
    c && c.delta !== null && c.previous !== null && !props.data.week_runs.compare.unavailable
      ? { change: c.delta / 1000, better: 'none', format: (v) => `${num(v, 1)}\u00a0km`, base: t('screens.today.week.sameDays') }
      : undefined
  return {
    total: distance(value),
    goal: goalM.value !== null ? num(goalM.value / 1000, goalM.value % 1000 === 0 ? 0 : 1) : undefined,
    progress: goalM.value ? Math.min(1, value / goalM.value) : undefined,
    delta,
  }
})

const window = computed(() => {
  const w = strip.value.plan?.week
  if (w) {
    const kind = w.kind && te(`screens.today.week.kind.${w.kind}`) ? t(`screens.today.week.kind.${w.kind}`) : null
    return kind ? t('screens.today.week.window', { n: w.week_index, kind }) : t('screens.today.week.window', { n: w.week_index, kind: '' }).replace(/ · $/, '')
  }
  return dateRange(strip.value.start, strip.value.end)
})

const day = computed(() => strip.value.days.find((d) => d.date === selected.value) ?? null)

/** The plan screen's status in its words (plan.status.*), "Planirano" while it is ahead. */
function stateLabel(p: PlannedSession): string {
  const s = p.status
  if (!s || s === 'pending') return p.open && p.window_closes ? t('screens.today.week.openUntil', { day: dateWeekday(p.window_closes) }) : t('screens.today.week.planned')
  return te(`plan.status.${s}`) ? capital(t(`plan.status.${s}`)) : t('screens.today.week.planned')
}
const planned = computed(() =>
  (day.value?.planned ?? []).map((p) => ({
    id: p.id,
    title: planTitle(p, sportName(t, te, p.sport_type)),
    target: [plannedKm(p, (v) => t('screens.today.plan.ceiling', { v })), plannedMinutes(p), p.is_key ? t('screens.today.plan.key') : null].filter(Boolean).join(' · ') || undefined,
    icon: sportIcon(p.sport_type === 'Rest' ? null : p.sport_type),
    tone: sportTone(p.sport_type),
    state: sessionLook(p, day.value!),
    stateLabel: stateLabel(p),
  })),
)
const done = computed(() =>
  (day.value?.activities ?? []).map((a) => {
    const foot = isFoot(a.sport_type)
    const parts = [sportName(t, te, a.sport_type)]
    if (a.distance_m !== null) parts.push(`${distance(a.distance_m)}\u00a0km`)
    if (foot && a.distance_m && a.moving_time_s) parts.push(`${pace(a.moving_time_s / (a.distance_m / 1000))} /km`)
    return {
      id: a.id,
      title: a.name ?? sportName(t, te, a.sport_type),
      sub: parts.join(' · '),
      icon: sportIcon(a.sport_type),
      tone: sportTone(a.sport_type),
      trailing: duration(a.moving_time_s),
    }
  }),
)
const restOnly = computed(() => !!day.value && !done.value.length && !work(day.value).length)

function select(d: WeekDay) {
  selected.value = d.key
}
</script>

<template>
  <MpCard :title="t('screens.today.week.title')" icon="duotone-path" tone="volume" :window="window" :action-label="t('screens.today.week.action')" :action-to="{ name: 'feed' }">
    <MpWeekstripHead :total="head.total" unit="km" :goal="head.goal" :progress="head.progress" :delta="head.delta" />
    <MpWeekstrip :days="days" :label="t('screens.today.week.dayLabel')" @select="select" />
    <div v-if="day" class="flex flex-col gap-2">
      <MpList v-if="done.length" :title="capital(dateWeekday(day.date))">
        <MpRow v-for="a in done" :key="a.id" :title="a.title" :sub="a.sub" :icon="a.icon" :tone="a.tone" :trailing="a.trailing" :to="{ name: 'activity', params: { id: a.id } }" />
      </MpList>
      <MpSessionList v-if="planned.length && !restOnly">
        <MpSession v-for="p in planned" :key="p.id" :title="p.title" :target="p.target" :icon="p.icon" :tone="p.tone" :state="p.state" :state-label="p.stateLabel" />
      </MpSessionList>
      <MpRow v-if="restOnly" icon="duotone-moon" tone="recovery" :title="day.planned.length ? t('screens.today.week.rest') : t('screens.today.week.empty', { day: dateWeekday(day.date) })" :sub="capital(dateWeekday(day.date))" />
    </div>
  </MpCard>
</template>
