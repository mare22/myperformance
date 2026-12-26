<script setup lang="ts">
import { computed, nextTick, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { useRoute, useRouter } from 'vue-router'
import { useRecordsQuery } from '../../api/training'
import { MpButton, MpCard, MpEmpty, MpKpi, MpKpiGrid, MpSkeleton } from '../../components/ui'
import { PageAnalytics } from '../../layouts/templates'
import { date, num, pace } from '../../lib/format'
import RecordsBests from './RecordsBests.vue'
import RecordsHistory from './RecordsHistory.vue'
import RecordsPast from './RecordsPast.vue'
import RecordsRace from './RecordsRace.vue'
import { bestEffortName, defaultDistance, effortList } from './records'

/**
 * Records (page template PageAnalytics): three numbers (the next race's countdown, critical
 * speed, new records lately), the personal bests as medals (Strava), one distance's history
 * (the distance is a view: `?d=5K`), the next race with today's prediction and its caveats, and
 * the past races against their goals. One payload (GET /training/records) plus the chosen
 * distance's efforts (GET /training/records/efforts).
 */
const NEW_WINDOW_DAYS = 90
const { t, te } = useI18n()
const route = useRoute()
const router = useRouter()
const query = useRecordsQuery()
const data = computed(() => query.data.value)
const loading = computed(() => !data.value && query.isPending.value)

const distance = computed(() => {
  const asked = typeof route.query.d === 'string' ? route.query.d : null
  const bests = data.value?.bests ?? []
  if (asked && bests.some((b) => b.name === asked && b.best)) return asked
  return defaultDistance(bests)
})
const history = ref<HTMLElement | null>(null)
async function pick(name: string, scroll = false) {
  await router.replace({ query: { ...route.query, d: name } })
  if (scroll) {
    await nextTick()
    history.value?.scrollIntoView({ behavior: 'smooth', block: 'start' })
  }
}

const skeletonTiles = computed(() => [
  { key: 'race', label: t('screens.records.kpi.race'), tone: 'prediction' as const },
  { key: 'cs', label: t('screens.records.kpi.cs'), tone: 'pace' as const },
  { key: 'new', label: t('screens.records.kpi.newRecords', { days: NEW_WINDOW_DAYS }), tone: 'gold' as const },
])
const empty = computed(() => !!data.value && !data.value.bests.some((b) => b.best) && !data.value.races.upcoming.length && !data.value.races.past.length)

const kpis = computed(() => {
  const d = data.value!
  const next = d.races.upcoming[0]
  const cs = d.critical_speed
  const since = new Date(Date.parse(d.today) - NEW_WINDOW_DAYS * 86_400_000).toISOString().slice(0, 10)
  const fresh = d.bests.flatMap((b) => b.progression.filter((p) => p.local_date >= since).map((p) => ({ name: b.name, date: p.local_date })))
  const newest = fresh.sort((a, b) => (a.date < b.date ? 1 : -1))[0]
  return [
    {
      key: 'race',
      label: t('screens.records.kpi.race'),
      value: next && next.days_until >= 0 ? num(next.days_until, 0) : null,
      unit: next ? t('screens.records.kpi.days', next.days_until) : undefined,
      sub: next ? next.name : t('screens.records.kpi.raceNone'),
      tone: 'prediction' as const,
    },
    {
      key: 'cs',
      label: t('screens.records.kpi.cs'),
      value: cs ? pace(cs.cs_pace_s_per_km) : null,
      unit: cs ? '/km' : undefined,
      sub: cs ? t('screens.records.kpi.csSub', { from: effortList(t, te, cs.from) }) : undefined,
      tone: 'pace' as const,
    },
    {
      key: 'new',
      label: t('screens.records.kpi.newRecords', { days: NEW_WINDOW_DAYS }),
      value: num(fresh.length, 0),
      sub: newest ? t('screens.records.kpi.newSub', { d: bestEffortName(t, te, newest.name), date: date(newest.date) }) : t('screens.records.kpi.newNone'),
      tone: 'gold' as const,
    },
  ]
})
</script>

<template>
  <PageAnalytics :title="t('screens.records.title')" :eyebrow="t('nav.training')" eyebrow-tone="gold" :heading="t('screens.records.title')" :window="t('screens.records.window')" wide>
    <template #kpis>
      <MpKpiGrid v-if="loading" :cols="3" aria-busy="true">
        <MpKpi v-for="k in skeletonTiles" :key="k.key" :label="k.label" :value="null" :tone="k.tone" size="sm" loading />
      </MpKpiGrid>
      <MpKpiGrid v-else-if="data && !empty" :cols="3">
        <MpKpi v-for="k in kpis" :key="k.key" size="sm" :label="k.label" :value="k.value" :unit="k.unit" :sub="k.sub" :tone="k.tone" />
      </MpKpiGrid>
    </template>

    <template #hero>
      <MpCard v-if="loading" tone="gold" icon="duotone-trophy" :title="t('screens.records.bests.title')" state="loading">
        <div class="flex flex-col gap-3" aria-busy="true">
          <MpSkeleton shape="chip" />
          <MpSkeleton shape="row" />
          <MpSkeleton shape="row" />
        </div>
      </MpCard>
      <MpEmpty v-else-if="!data" variant="card" tone="gold" icon="duotone-wifi-slash" :title="t('screens.records.state.error')" :text="t('screens.records.state.errorText')">
        <template #actions><MpButton variant="secondary" icon="regular-arrow-clockwise" @click="query.refetch()">{{ t('common.retry') }}</MpButton></template>
      </MpEmpty>
      <MpEmpty v-else-if="empty" variant="card" tone="gold" icon="duotone-trophy" :title="t('screens.records.state.emptyTitle')" :text="t('screens.records.state.emptyText')" />
      <RecordsBests v-else :data="data" @pick="(name) => pick(name, true)" />
    </template>

    <template v-if="loading">
      <MpSkeleton shape="chart" />
      <MpSkeleton shape="card" />
    </template>
    <template v-else-if="data && !empty">
      <div v-if="distance" ref="history" class="min-w-0">
        <RecordsHistory :data="data" :name="distance" @pick="(name) => pick(name)" />
      </div>
      <div v-if="data.races.upcoming.length || data.races.past.length" class="flex flex-col gap-3 lg:gap-4 min-w-0">
        <RecordsRace v-if="data.races.upcoming.length" :data="data" />
        <RecordsPast v-if="data.races.past.length" :races="data.races.past" />
      </div>
    </template>
  </PageAnalytics>
</template>
