<script setup lang="ts">
import { computed, ref } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { useRacesQuery, useSeasonQuery, type LifeEvent, type Race } from '../../api/plans'
import { MpAlert, MpButton, MpCard, MpEmpty, MpList, MpMenuItem, MpRow, MpSheet, MpSkeleton, MpSkeletonRow, MpTopbar, MpTopbarButton } from '../../components/ui'
import type { IconName } from '../../components/ui'
import { date, dateLong, dateSpan, dateWeekday, distance } from '../../lib/format'
import { PageDashboard } from '../../layouts/templates'
import { DESKTOP, useMedia } from '../training/useMedia'
import LifeEventSheet from './LifeEventSheet.vue'
import RaceSheet from './RaceSheet.vue'
import SeasonChart from './SeasonChart.vue'
import SeasonProjection from './SeasonProjection.vue'
import SeasonRaceCard from './SeasonRaceCard.vue'
import SeasonTimeline from './SeasonTimeline.vue'
import { capital, usePlanWords } from './plan'

/**
 * Season (`/plan/season`; GET /api/v1/plan/season): the weeks to the goal race
 * and past it, with every race and the life events the athlete adds. The goal race comes first (countdown,
 * today's prediction), then on the phone a vertical timeline that opens on this week (the weeks
 * behind it one tap away), on the desktop one wide chart of the season (blocks in their kind's
 * colour, km or load done against planned, races and life events marked, this week glowing) with
 * the timeline under it. The fitness projection is Tier C and described as such; counts per week,
 * never a percentage. Life events and races are added, edited and deleted here: the races from
 * their own list (GET /api/v1/plan/races), which also holds the ones the season leaves out (past,
 * cancelled, beyond its last week).
 */
const route = useRoute()
const router = useRouter()
const wide = useMedia(DESKTOP)
const w = usePlanWords()
const { t } = w

const planParam = computed(() => {
  const v = Number(route.query.plan)
  return Number.isInteger(v) && v > 0 ? v : null
})
const query = useSeasonQuery(() => ({ plan: planParam.value }))
const data = computed(() => query.data.value)
const loading = computed(() => !data.value && query.isPending.value)

const goal = computed(() => {
  const d = data.value
  if (!d?.goal_race) return null
  return d.races.find((r) => r.id === d.goal_race!.id) ?? null
})
const otherRaces = computed(() => (data.value?.races ?? []).filter((r) => !r.is_past && r.id !== goal.value?.id))
const sub = computed(() => {
  const d = data.value
  if (!d) return undefined
  if (d.goal_race && !d.goal_race.is_past) return t('plan.seasonView.sub', { name: d.goal_race.name, n: d.goal_race.days_until }, d.goal_race.days_until)
  return d.plan?.title ?? undefined
})

const EVENT_ICON: Record<string, IconName> = { travel: 'duotone-airplane-takeoff', event: 'duotone-confetti', work: 'duotone-briefcase', other: 'duotone-calendar-dots' }
const upcomingEvents = computed(() =>
  (data.value?.events ?? [])
    .filter((e) => (e.end_date ?? e.date) >= (data.value?.today ?? ''))
    .map((e) => ({
      event: e,
      title: e.title,
      sub: [e.end_date ? dateSpan(e.date, e.end_date) : capital(dateWeekday(e.date)), t(`plan.eventKind.${e.kind}`), e.note].filter(Boolean).join(' · '),
      icon: EVENT_ICON[e.kind] ?? ('duotone-calendar-dots' as IconName),
    })),
)

const eventOpen = ref(false)
const editing = ref<LifeEvent | null>(null)
function openEvent(e: LifeEvent | null): void {
  editing.value = e
  eventOpen.value = true
}

const racesQuery = useRacesQuery()
const races = computed(() => racesQuery.data.value?.races ?? [])
const showPastRaces = ref(false)
function raceItem(r: Race) {
  return {
    race: r,
    sub: [dateLong(r.date), r.priority ? t('plan.race.priority', { p: r.priority }) : null, r.distance_m ? `${distance(r.distance_m)} km` : null, r.status !== 'planned' ? t(`plan.raceForm.statusOpt.${r.status}`) : null]
      .filter(Boolean)
      .join(' · '),
  }
}
const raceToday = computed(() => racesQuery.data.value?.today ?? data.value?.today ?? '')
const upcomingRaces = computed(() => races.value.filter((r) => r.date >= raceToday.value).map(raceItem))
const pastRaces = computed(() => races.value.filter((r) => r.date < raceToday.value).reverse().map(raceItem))

/** On the phone one "+" opens the choice between a race and a life event; the desktop bar has room for both. */
const addOpen = ref(false)
const raceOpen = ref(false)
const editingRace = ref<Race | null>(null)
function openRace(r: Race | null): void {
  editingRace.value = r
  raceOpen.value = true
}
/**
 * A race tapped on the timeline: the season's row names it, the list holds what the form edits.
 * A race the list does not have (it is older than the season's answer) leads to Records instead.
 */
function openRaceById(id: number): void {
  const r = races.value.find((x) => x.id === id)
  if (r) openRace(r)
  else void router.push({ name: 'records' })
}

const caveats = computed(() => {
  const d = data.value
  if (!d) return []
  const out: string[] = []
  if (d.goal_race_note === 'goal_race_missing') out.push(t('plan.seasonView.goalMissing'))
  if (d.window.capped) out.push(t('plan.seasonView.capped', { date: date(d.window.end) }))
  return out
})
</script>

<template>
  <PageDashboard>
    <template #topbar>
      <MpTopbar :title="t('plan.seasonView.title')" :sub="sub">
        <template #lead><MpTopbarButton :to="{ name: 'plan' }" icon="regular-caret-left" :label="t('plan.backToPlan')" /></template>
        <template #actions>
          <template v-if="wide">
            <MpButton variant="ghost" size="sm" icon="regular-plus" @click="openRace(null)">{{ t('plan.raceForm.addShort') }}</MpButton>
            <MpButton variant="ghost" size="sm" icon="regular-plus" @click="openEvent(null)">{{ t('plan.event.addShort') }}</MpButton>
          </template>
          <MpTopbarButton v-else icon="regular-plus" :label="t('plan.seasonView.add')" @click="addOpen = true" />
        </template>
      </MpTopbar>
    </template>

    <template #hero>
      <template v-if="loading">
        <MpCard :title="t('plan.seasonView.title')" icon="duotone-flag-checkered" tone="prediction" state="loading">
          <div class="flex flex-col gap-3" aria-busy="true"><MpSkeleton shape="num" /><MpSkeleton shape="text" /></div>
        </MpCard>
      </template>
      <MpEmpty v-else-if="!data" variant="card" tone="prediction" icon="duotone-wifi-slash" :title="t('plan.error')">
        <template #actions><MpButton variant="secondary" icon="regular-arrow-clockwise" @click="query.refetch()">{{ t('common.retry') }}</MpButton></template>
      </MpEmpty>
      <template v-else>
        <SeasonRaceCard v-if="goal" :race="goal" goal />
        <MpEmpty v-else-if="!data.goal_race" variant="card" tone="prediction" icon="duotone-flag-checkered" :title="t('plan.raceForm.empty.title')" :text="t('plan.raceForm.empty.text')">
          <template #actions><MpButton variant="secondary" icon="regular-plus" @click="openRace(null)">{{ t('plan.raceForm.add') }}</MpButton></template>
        </MpEmpty>
        <MpAlert v-for="c in caveats" :key="c" tone="info" variant="compact" :text="c" />
        <SeasonChart v-if="wide && data.weeks.length" :data="data" />
      </template>
    </template>

    <template v-if="data">
      <MpEmpty v-if="!data.weeks.length" variant="card" tone="volume" icon="duotone-calendar-dots" :title="t('plan.empty.title')" :text="t('plan.empty.text')" />
      <SeasonTimeline v-else :data="data" :all="wide" :race-edit="racesQuery.isSuccess.value" @event="openEvent" @race="openRaceById" />
    </template>
    <MpSkeleton v-else-if="loading" shape="card" />

    <template v-if="data" #aside>
      <SeasonProjection :projection="data.projection" :caveats="data.caveats" />
      <template v-if="wide"><SeasonRaceCard v-for="r in otherRaces" :key="r.id" :race="r" /></template>
      <MpList :title="t('plan.raceForm.listTitle')" :count="races.length || undefined">
        <MpSkeletonRow v-if="racesQuery.isPending.value" />
        <MpEmpty v-else-if="racesQuery.isError.value" size="sm" icon="duotone-wifi-slash" tone="prediction" :title="t('plan.raceForm.loadFailed')">
          <template #actions><MpButton variant="ghost" size="sm" icon="regular-arrow-clockwise" @click="racesQuery.refetch()">{{ t('common.retry') }}</MpButton></template>
        </MpEmpty>
        <template v-else>
          <MpRow v-for="r in upcomingRaces" :key="r.race.id" as="button" :title="r.race.name" :sub="r.sub" icon="duotone-flag-checkered" tone="prediction" @click="openRace(r.race)" />
          <template v-if="showPastRaces">
            <MpRow v-for="r in pastRaces" :key="r.race.id" as="button" :title="r.race.name" :sub="r.sub" icon="duotone-flag-checkered" tone="time" @click="openRace(r.race)" />
          </template>
          <MpRow
            v-if="pastRaces.length"
            as="button"
            icon="regular-clock-counter-clockwise"
            tone="time"
            :title="showPastRaces ? t('plan.raceForm.hidePast') : t('plan.raceForm.showPast', { n: pastRaces.length })"
            @click="showPastRaces = !showPastRaces"
          />
        </template>
        <MpRow as="button" icon="duotone-list-plus" tone="prediction" :title="t('plan.raceForm.add')" :sub="t('plan.raceForm.addHint')" @click="openRace(null)" />
      </MpList>
      <MpList :title="t('plan.event.listTitle')" :count="upcomingEvents.length || undefined">
        <MpRow v-for="e in upcomingEvents" :key="e.event.id" as="button" :title="e.title" :sub="e.sub" :icon="e.icon" tone="time" @click="openEvent(e.event)" />
        <MpRow as="button" icon="duotone-list-plus" tone="time" :title="t('plan.event.add')" :sub="t('plan.event.addHint')" @click="openEvent(null)" />
      </MpList>
    </template>
  </PageDashboard>

  <LifeEventSheet v-model:open="eventOpen" :event="editing" :kinds="data?.vocab.event_kinds ?? []" :today="data?.today ?? ''" />
  <RaceSheet v-model:open="raceOpen" :race="editingRace" :statuses="racesQuery.data.value?.vocab.statuses ?? []" />
  <MpSheet v-model:open="addOpen" :title="t('plan.seasonView.add')" variant="menu">
    <div role="menu" :aria-label="t('plan.seasonView.add')">
      <MpMenuItem icon="regular-flag-checkered" :label="t('plan.raceForm.addShort')" @click="(addOpen = false), openRace(null)" />
      <MpMenuItem icon="regular-calendar-dots" :label="t('plan.event.addShort')" @click="(addOpen = false), openEvent(null)" />
    </div>
  </MpSheet>
</template>
