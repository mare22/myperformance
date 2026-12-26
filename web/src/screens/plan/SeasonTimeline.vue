<script setup lang="ts">
import { computed, ref } from 'vue'
import type { LifeEvent, SeasonPayload, SeasonRace, SeasonWeek } from '../../api/plans'
import { MpButton, MpList, MpListDate, MpRow } from '../../components/ui'
import type { IconName, Tone } from '../../components/ui'
import { date, dateSpan, dateWeekday, distance, duration, num } from '../../lib/format'
import { capital, kindTone, plannedKm, usePlanWords } from './plan'

/**
 * The season as a vertical timeline (phone; the desktop's left column): this week first,
 * then every week to the goal race and past it, each in its block's colour (a dot in the
 * kind's tone, a divider where a block starts), km done against planned (or what is planned ahead)
 * and the week's counts; the races (countdown, prediction) and the life events of a week sit under
 * it. The weeks behind this one are one tap away. A week of the plan opens that week on Plan; a
 * life event opens itself to edit, and so does a race when `raceEdit` is set (the
 * races are loaded; without it its row leads to Records).
 */
const props = defineProps<{ data: SeasonPayload; all?: boolean; raceEdit?: boolean }>()
const emit = defineEmits<{ event: [event: LifeEvent]; race: [id: number] }>()
const w = usePlanWords()
const { t } = w

const showPast = ref(false)
const focus = computed(() => props.data.focus_index ?? 0)
const hiddenPast = computed(() => (props.all || showPast.value ? 0 : focus.value))
const races = computed(() => new Map<number, SeasonRace>(props.data.races.map((r) => [r.id, r])))
const events = computed(() => new Map<number, LifeEvent>(props.data.events.map((e) => [e.id, e])))

const EVENT_ICON: Record<string, IconName> = { travel: 'duotone-airplane-takeoff', event: 'duotone-confetti', work: 'duotone-briefcase', other: 'duotone-calendar-dots' }

type Item =
  | { type: 'divider'; key: string; text: string }
  | { type: 'week'; key: string; week: SeasonWeek; title: string; sub: string; dot?: Tone; trailing: string | null; unit?: string; trailingSub?: string; current: boolean; to?: object }
  | { type: 'race'; key: string; race: SeasonRace; title: string; sub: string; trailing?: string; unit?: string; trailingSub?: string }
  | { type: 'event'; key: string; event: LifeEvent; title: string; sub: string; icon: IconName }

function phaseLabel(week: SeasonWeek): string {
  const ph = props.data.phases.find((p) => week.index >= p.first_index && week.index <= p.last_index)
  if (!ph) return ''
  const name = ph.kind === 'outside_plan' ? t('plan.kind.outside_plan') : ph.kind === 'unspecified' ? t('plan.kind.unspecified') : (w.kind(ph.kind) ?? '')
  return `${name} · ${t('plan.seasonView.weeks', { n: ph.weeks }, ph.weeks)}`
}
function startsPhase(week: SeasonWeek, firstShown: boolean): boolean {
  return firstShown || props.data.phases.some((p) => p.first_index === week.index)
}

const items = computed<Item[]>(() => {
  const out: Item[] = []
  const shown = props.data.weeks.slice(hiddenPast.value)
  shown.forEach((wk, i) => {
    if (startsPhase(wk, i === 0)) out.push({ type: 'divider', key: `d${wk.index}`, text: phaseLabel(wk) })
    const started = wk.actual !== null
    const runM = wk.actual?.run_distance_m ?? null
    const planM = wk.planned?.run_distance_max_m ?? null
    const head = wk.plan_week_index ? t('plan.weekShort', { n: wk.plan_week_index }) : null
    out.push({
      type: 'week',
      key: `w${wk.index}`,
      week: wk,
      title: [head, dateSpan(wk.start_date, wk.end_date)].filter(Boolean).join(' · '),
      sub: wk.state === 'current' ? [t('plan.thisWeek'), wk.purpose].filter(Boolean).join(' · ') : (wk.purpose ?? (wk.in_plan ? '' : t('plan.seasonView.outside'))),
      dot: kindTone(wk.kind),
      trailing: started ? (runM !== null ? distance(runM) : null) : planM !== null ? plannedKm(planM) : null,
      unit: started ? (planM !== null ? `/ ${plannedKm(planM)} km` : 'km') : planM !== null ? t('plan.kmPlanned') : undefined,
      trailingSub: wk.counts ? (started ? t('plan.counts', { done: num(wk.counts.done), of: num(wk.counts.training) }) : t('plan.sessionsPlanned', { n: wk.counts.training }, wk.counts.training)) : undefined,
      current: wk.state === 'current',
      to: wk.plan_week_index ? { name: 'plan-week', params: { n: wk.plan_week_index } } : undefined,
    })
    for (const id of wk.race_ids) {
      const r = races.value.get(id)
      if (!r) continue
      const pr = r.prediction
      const predicted = !r.is_past && r.predictable && !!pr?.predictable && pr.consensus_s !== null
      out.push({
        type: 'race',
        key: `r${r.id}`,
        race: r,
        title: r.name,
        sub: [capital(dateWeekday(r.date)), r.priority ? t('plan.race.priority', { p: r.priority }) : null, r.distance_m ? `${distance(r.distance_m)} km` : null, predicted ? t('plan.race.predictionShort', { v: duration(pr!.consensus_s) }) : null]
          .filter(Boolean)
          .join(' · '),
        trailing: r.is_past ? undefined : num(r.days_until, 0),
        unit: r.is_past ? undefined : t('plan.race.daysShort'),
        trailingSub: r.is_past ? undefined : t('plan.race.toGo'),
      })
    }
    for (const id of wk.event_ids) {
      const e = events.value.get(id)
      if (!e || out.some((x) => x.type === 'event' && x.event.id === id)) continue
      out.push({
        type: 'event',
        key: `e${e.id}`,
        event: e,
        title: e.title,
        sub: [e.end_date ? dateSpan(e.date, e.end_date) : capital(dateWeekday(e.date)), t(`plan.eventKind.${e.kind}`), e.note].filter(Boolean).join(' · '),
        icon: EVENT_ICON[e.kind] ?? 'duotone-calendar-dots',
      })
    }
  })
  return out
})
/** What a race row shows, whether it opens the race to edit or leads to Records. */
function raceRow(it: Extract<Item, { type: 'race' }>) {
  return { title: it.title, sub: it.sub, icon: 'duotone-flag-checkered' as IconName, tone: 'prediction' as Tone, trailing: it.trailing, trailingUnit: it.unit, trailingSub: it.trailingSub, trailingTone: 'prediction' as Tone }
}
const pastCount = computed(() => focus.value)
const windowEnd = computed(() => date(props.data.window.end))
</script>

<template>
  <div class="flex flex-col gap-2">
  <div v-if="!all && pastCount > 0" class="flex">
    <MpButton variant="ghost" size="sm" :icon="showPast ? 'regular-caret-down' : 'regular-clock-counter-clockwise'" @click="showPast = !showPast">
      {{ showPast ? t('plan.seasonView.hidePast') : t('plan.seasonView.showPast', { n: pastCount }, pastCount) }}
    </MpButton>
  </div>
  <MpList :title="t('plan.seasonView.weeksTitle')" :count="t('plan.seasonView.until', { date: windowEnd })">
    <template v-for="it in items" :key="it.key">
      <MpListDate v-if="it.type === 'divider'">{{ it.text }}</MpListDate>
      <MpRow
        v-else-if="it.type === 'week'"
        :title="it.title"
        :sub="it.sub || undefined"
        :dot="it.dot"
        :trailing="it.trailing"
        :trailing-unit="it.unit"
        :trailing-sub="it.trailingSub"
        :state="it.current ? 'today' : undefined"
        :selected="it.current"
        :to="it.to"
      />
      <template v-else-if="it.type === 'race'">
        <MpRow v-if="raceEdit" as="button" v-bind="raceRow(it)" @click="emit('race', it.race.id)" />
        <MpRow v-else v-bind="raceRow(it)" :to="{ name: 'records' }" />
      </template>
      <MpRow v-else as="button" :title="it.title" :sub="it.sub" :icon="it.icon" tone="time" @click="emit('event', it.event)" />
    </template>
  </MpList>
  </div>
</template>
