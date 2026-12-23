<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { useMaxesQuery, useStrengthSessionsQuery, useStrengthWeeksQuery, type SessionRow, type WeeksPayload } from '../../api/strength'
import { MpBadge, MpBars, MpButton, MpCard, MpCardNote, MpChart, MpChartAverages, MpEmpty, MpKpi, MpKpiGrid, MpList, MpRow, MpRange, MpSection, MpSkeleton, MpSkeletonRow, MpSpinner } from '../../components/ui'
import type { ChartOptions } from '../../lib/charts'
import { addDays } from '../../lib/calendar'
import { date, dateWeekday, duration, isoDay, num } from '../../lib/format'
import { PageAnalytics } from '../../layouts/templates'
import MaxCard from '../strength/MaxCard.vue'
import MaxSheet from '../strength/MaxSheet.vue'
import { sessionLine, useStrengthWords } from '../strength/strength'
import StatsNotes from './StatsNotes.vue'
import StatsTabs from './StatsTabs.vue'
import AiSetupSheet from '../ai/AiSetupSheet.vue'
import ObradiStrip from '../ai/ObradiStrip.vue'
import { provideObradi, strengthObradiable } from '../ai/useObradi'
import { WINDOWS, useViewParam, useWindowWords, windowRange, type StatsWindow } from './stats'

/**
 * Statistika -> Snaga (`/statistika/snaga`). First what the athlete reads in the gym: the max cards of the
 * main lifts and of every lift with a tested max (a one-rep max and the 40-100 % table only from a
 * single on file; else the heaviest set, labelled not a one-rep max, and no table - never an
 * estimate), each a doorway to its history, and "Upiši testirani maksimum". Then the window:
 * gym sessions per week (logged sets or only the watch) and the working sets per muscle per week -
 * fractional (primary 1, secondary 0,5), in words and numbers, no muscle map. A week without a gym
 * record is a gap, never a zero.
 */
const { t } = useI18n()
const words = useStrengthWords()
const windows = useWindowWords()
const range = useViewParam<StatsWindow>('range', WINDOWS, () => '12w')
const WEEKS: Record<StatsWindow, number> = { '4w': 4, '12w': 12, '6m': 26, '1y': 52 }

const maxes = useMaxesQuery()
const cards = computed(() => maxes.data.value?.cards ?? [])
const weeksQuery = useStrengthWeeksQuery(() => ({ weeks: WEEKS[range.value] }))
const weeks = computed<WeeksPayload | undefined>(() => weeksQuery.data.value)
const refreshing = computed(() => weeksQuery.isPlaceholderData.value && weeksQuery.isFetching.value)
const empty = computed(() => !!weeks.value && (weeks.value.window_unavailable || !weeks.value.series.some((w) => !w.no_record)))

const windowText = computed(() => {
  const w = weeks.value
  return w && w.week_keys.length ? windowRange(w.week_keys[0]!, w.end) : windows.long(range.value)
})

// ------------------------------------------------------------------ KPIs (the window)
const full = computed(() => (weeks.value?.series ?? []).filter((w) => !w.partial))
const kpis = computed(() => {
  const w = weeks.value
  if (!w) return []
  const logged = w.series.filter((s) => s.sets !== null)
  const sets = logged.length ? logged.reduce((a, s) => a + (s.sets ?? 0), 0) : null
  const perWeek = full.value.length ? full.value.reduce((a, s) => a + (s.sessions ?? 0), 0) / full.value.length : null
  return [
    { key: 'sessions', label: t('strength.stats.kpi.sessions'), value: num(w.totals.sessions), sub: t('strength.stats.kpi.withSets', { n: w.totals.sessions_with_sets }, w.totals.sessions_with_sets) },
    { key: 'perWeek', label: t('strength.stats.kpi.perWeek'), value: perWeek === null ? null : num(perWeek, 1), sub: t('strength.stats.kpi.fullWeeks', { n: full.value.length }, full.value.length) },
    { key: 'sets', label: t('strength.stats.kpi.sets'), value: sets === null ? null : num(sets, Number.isInteger(sets) ? 0 : 1), sub: t('strength.stats.kpi.working') },
    { key: 'watch', label: t('strength.stats.kpi.watchOnly'), value: num(w.totals.watch_only), sub: t('strength.stats.kpi.watchOnlySub') },
  ]
})

// ------------------------------------------------------------------ sessions per week
const sessionsData = computed(() => {
  const w = weeks.value
  if (!w) return undefined
  return {
    weeks: w.series.map((s) => ({
      label: date(s.week),
      value: s.sessions,
      faint: s.partial,
      title: t('strength.stats.weekOf', { date: date(s.week) }) + (s.partial ? ` · ${t('strength.stats.partialWeek')}` : ''),
    })),
    current: w.series.length - 1,
    tips: w.series.map((s) =>
      s.no_record
        ? [{ label: t('strength.stats.noGym'), value: null }]
        : [
            { label: t('strength.stats.tip.withSets'), value: s.sessions_with_sets === null ? null : num(s.sessions_with_sets) },
            { label: t('strength.stats.tip.watchOnly'), value: s.watch_only === null ? null : num(s.watch_only) },
            { label: t('strength.stats.tip.sets'), value: s.sets === null ? null : num(s.sets, Number.isInteger(s.sets) ? 0 : 1) },
            { label: t('strength.stats.tip.minutes'), value: s.minutes === null ? null : num(s.minutes), unit: 'min' },
          ],
    ),
  }
})
const sessionsOpts = computed<ChartOptions>(() => ({
  tone: 'strength',
  unit: '',
  name: t('strength.stats.sessions'),
  currentName: t('strength.stats.thisWeek'),
  fmt: (v: number) => num(v),
  short: (v: number) => num(v),
  integer: true,
  window: windows.long(range.value),
  empty: t('strength.stats.noSessions'),
}))
const sessionsAverages = computed(() => {
  const k = kpis.value.find((x) => x.key === 'perWeek')
  return k ? [{ label: t('strength.stats.kpi.perWeek'), value: k.value, tone: 'strength' as const }] : []
})

// ------------------------------------------------------------------ sets per muscle, per week
const weekIndex = ref<number | null>(null)
watch(weeks, (w) => {
  if (!w) return
  // the latest week whose sessions have their sets written
  let i = w.series.length - 1
  while (i > 0 && w.series[i]!.sets === null) i--
  weekIndex.value = i
})
const wi = computed(() => weekIndex.value ?? (weeks.value ? weeks.value.series.length - 1 : 0))
const selectedWeek = computed(() => weeks.value?.series[wi.value] ?? null)
const muscleRows = computed(() => {
  const w = weeks.value
  if (!w) return []
  const rows = w.coverage.map((c) => ({ muscle: c.muscle, sets: c.sets[wi.value] ?? null }))
  const top = Math.max(1, ...rows.map((r) => r.sets ?? 0))
  return rows
    .filter((r) => r.sets !== null && r.sets > 0)
    .sort((a, b) => (b.sets ?? 0) - (a.sets ?? 0))
    .map((r) => ({ key: r.muscle, label: words.muscleLabel(r.muscle), value: (r.sets ?? 0) / top, text: num(r.sets!, Number.isInteger(r.sets!) ? 0 : 1) }))
})
const zeroMuscles = computed(() => {
  const w = weeks.value
  if (!w || selectedWeek.value?.sets === null) return []
  return w.coverage.filter((c) => c.sets[wi.value] === 0).map((c) => words.muscle(c.muscle))
})
const weekLabel = computed(() => {
  const s = selectedWeek.value
  return s ? windowRange(s.week, addDays(s.week, 6)) : ''
})
const bandsText = computed(() => {
  const b = weeks.value?.bands ?? []
  const lo = b.find((x) => x.key === 'under')?.hi
  const hi = b.find((x) => x.key === 'over')?.lo
  if (lo === null || lo === undefined || hi === null || hi === undefined) return null
  return t('strength.stats.muscles.bands', { lo: num(lo, Number.isInteger(lo) ? 0 : 1), hi: num(hi, Number.isInteger(hi) ? 0 : 1) })
})

const notes = computed(() => {
  const w = weeks.value
  if (!w) return []
  const out: Array<{ key: string; text: string; tone?: 'info' | 'watch' }> = []
  for (const c of w.caveats) {
    // tonnage is not drawn on this tab, so its floor has nothing to qualify here
    if (c.code === 'untouched' || c.code === 'no_sessions' || c.code === 'window_unavailable' || c.code === 'tonnage_floor') continue
    out.push({ key: c.code, text: t(`strength.stats.caveats.${c.code}`) })
  }
  if (w.unreadable.length) out.push({ key: 'unreadable', text: t('screens.stats.unreadable', { keys: w.unreadable.join(', ') }), tone: 'watch' })
  return out
})

// ------------------------------------------------------------------ the latest sessions
// the way back to a session logged without the watch (the feed lists watch activities only)
const recent = useStrengthSessionsQuery(() => ({ limit: 5 }))
const recentRows = computed(() => recent.data.value?.sessions ?? [])
/** "Obradi" under a waiting session (a link row: the strip is its foot, a button cannot sit inside) */
const obradi = provideObradi()
function recentTitle(r: SessionRow): string {
  return sessionLine(r) ?? (r.status === 'parsed' ? t('strength.session.noExercises') : t(`strength.status.${r.status}`))
}
function recentSub(r: SessionRow): string {
  const parts = [r.local_date ? dateWeekday(r.local_date) : null]
  if (r.working_sets !== null) parts.push(t('strength.count.sets', { n: r.working_sets }, r.working_sets))
  parts.push(r.activity ? [t('strength.stats.recentWatch'), r.activity.moving_time_s ? duration(r.activity.moving_time_s) : null].filter(Boolean).join(' ') : t('strength.stats.recentStandalone'))
  return parts.filter(Boolean).join(' · ')
}

// ------------------------------------------------------------------ a tested max
const testOpen = ref(false)
const today = isoDay(new Date())
</script>

<template>
  <PageAnalytics :title="t('screens.stats.title')" :eyebrow="t('screens.stats.title')" eyebrow-tone="strength" :heading="t('screens.stats.strength')" :window="windowText" align-start>
    <template #header-actions>
      <MpRange v-model="range" :label="t('screens.stats.window')" :options="windows.options.value" />
    </template>
    <template #tabs><StatsTabs current="snaga" /></template>
    <template #filters>
      <div class="lg:hidden"><MpRange v-model="range" :label="t('screens.stats.window')" :options="windows.options.value" /></div>
      <StatsNotes :notes="notes" />
    </template>

    <template #hero>
      <MpSection :title="t('strength.stats.maxes')" :eyebrow="t('strength.stats.maxesEyebrow')" eyebrow-tone="strength">
        <template #action>
          <MpButton variant="secondary" size="sm" icon="regular-plus" @click="testOpen = true">{{ t('strength.max.addTest') }}</MpButton>
        </template>
      </MpSection>
      <!-- why a card has no table, said once for every card without a single -->
      <MpCardNote v-if="cards.some((c) => !c.one_rm)">{{ t('strength.max.noTable') }}</MpCardNote>
    </template>

    <template v-if="maxes.isPending.value">
      <MpSkeleton v-for="i in 3" :key="i" shape="card" />
    </template>
    <MpEmpty v-else-if="maxes.isError.value" class="col-span-full" variant="card" tone="danger" icon="duotone-wifi-slash" :title="t('screens.stats.error.title')" :text="t('screens.stats.error.text')">
      <template #actions><MpButton variant="secondary" icon="regular-arrow-clockwise" @click="maxes.refetch()">{{ t('common.retry') }}</MpButton></template>
    </MpEmpty>
    <MpEmpty v-else-if="!cards.length" class="col-span-full" variant="card" tone="strength" icon="duotone-trophy" :title="t('strength.stats.empty.title')" :text="t('strength.stats.empty.text')">
      <template #actions><MpButton variant="secondary" icon="regular-plus" @click="testOpen = true">{{ t('strength.max.addTest') }}</MpButton></template>
    </MpEmpty>
    <template v-else>
      <MaxCard
        v-for="card in cards"
        :key="card.ref"
        :card="card"
        :today="maxes.data.value?.today ?? today"
        :step="maxes.data.value?.rounding.step_kg"
        :to="card.user_exercise_id ? { name: 'strength-exercise', params: { id: String(card.user_exercise_id) } } : undefined"
        compact
      />
    </template>

    <MpCard :title="t('strength.stats.recentTitle')" icon="duotone-list-plus" tone="strength">
      <div v-if="recent.isPending.value" class="flex flex-col gap-2" aria-busy="true"><MpSkeletonRow /><MpSkeletonRow /><MpSkeletonRow /></div>
      <MpList v-else-if="recentRows.length" variant="plain">
        <template v-for="r in recentRows" :key="r.id">
          <MpRow :title="recentTitle(r)" :sub="recentSub(r)" icon="duotone-barbell" tone="strength" :to="{ name: 'strength-session', params: { id: String(r.id) } }">
            <template v-if="r.status !== 'parsed' && !strengthObradiable(r)" #trailing><MpBadge tone="strength" variant="outline" size="sm">{{ t(`strength.status.${r.status}`) }}</MpBadge></template>
          </MpRow>
          <ObradiStrip v-if="strengthObradiable(r)" kind="strength" :item="r" variant="inline" idle />
        </template>
      </MpList>
      <MpCardNote v-else-if="recent.isError.value">{{ t('screens.stats.error.text') }}</MpCardNote>
      <MpCardNote v-else>{{ t('strength.stats.recentEmpty') }}</MpCardNote>
      <template #footer>
        <MpButton variant="primary" size="sm" icon="bold-plus" :to="{ name: 'strength-new' }">{{ t('strength.stats.newSession') }}</MpButton>
      </template>
    </MpCard>

    <MpSection class="col-span-full" :title="t('strength.stats.weeksTitle')" :eyebrow="windows.long(range)" eyebrow-tone="strength" />
    <MpKpiGrid v-if="weeksQuery.isPending.value" class="col-span-full" :cols="4">
      <MpSkeleton v-for="i in 4" :key="i" shape="tile" />
    </MpKpiGrid>
    <MpKpiGrid v-else-if="weeks && !empty" class="col-span-full" :cols="4">
      <MpKpi v-for="k in kpis" :key="k.key" variant="tone" tone="strength" :label="k.label" :value="k.value" :sub="k.sub" />
    </MpKpiGrid>

    <MpEmpty v-if="weeksQuery.isError.value && !weeks" class="col-span-full" variant="card" tone="danger" icon="duotone-wifi-slash" :title="t('screens.stats.error.title')" :text="t('screens.stats.error.text')">
      <template #actions><MpButton variant="secondary" icon="regular-arrow-clockwise" @click="weeksQuery.refetch()">{{ t('common.retry') }}</MpButton></template>
    </MpEmpty>
    <MpEmpty v-else-if="empty" class="col-span-full" variant="card" tone="strength" icon="duotone-barbell" :title="t('strength.stats.noSessionsTitle')" :text="t('strength.stats.noSessions')" />
    <template v-else>
      <MpCard class="col-span-full" :title="t('strength.stats.sessions')" :window="windows.long(range)" icon="duotone-calendar-check" tone="strength">
        <template v-if="refreshing" #header-end><MpSpinner size="sm" :label="t('common.loading')" /></template>
        <MpChart preset="weeklyVolume" :data="sessionsData" :opts="sessionsOpts" h="md" :label="t('strength.stats.sessions')">
          <template v-if="sessionsAverages.length" #head><MpChartAverages :items="sessionsAverages" /></template>
        </MpChart>
        <MpCardNote>{{ t('strength.stats.sessionsNote') }}</MpCardNote>
      </MpCard>

      <MpCard class="col-span-full" :title="t('strength.stats.muscles.title')" :window="weekLabel" icon="duotone-chart-bar-horizontal" tone="strength">
        <template v-if="weeks">
          <div class="flex items-center justify-between gap-2">
            <MpButton variant="ghost" size="sm" icon="regular-caret-left" :disabled="wi <= 0" @click="weekIndex = wi - 1">{{ t('strength.stats.muscles.prev') }}</MpButton>
            <MpButton variant="ghost" size="sm" icon-end="regular-caret-right" :disabled="wi >= weeks.series.length - 1" @click="weekIndex = wi + 1">{{ t('strength.stats.muscles.next') }}</MpButton>
          </div>
          <MpBars v-if="muscleRows.length" :rows="muscleRows" :label="t('strength.stats.muscles.title')" tone="strength" wide-labels />
          <MpEmpty
            v-else
            size="sm"
            variant="dashed"
            tone="strength"
            icon="duotone-barbell"
            :title="selectedWeek?.no_record ? t('strength.stats.noGym') : t('strength.stats.muscles.notWritten')"
            :text="selectedWeek?.no_record ? undefined : t('strength.stats.muscles.notWrittenText')"
          />
          <MpCardNote v-if="zeroMuscles.length">{{ t('strength.stats.muscles.zero', { list: zeroMuscles.join(', ') }) }}</MpCardNote>
          <MpCardNote>{{ t('strength.stats.muscles.counting') }}</MpCardNote>
          <MpCardNote v-if="bandsText">{{ bandsText }}</MpCardNote>
        </template>
      </MpCard>
    </template>
  </PageAnalytics>

  <MaxSheet v-model:open="testOpen" :exercises="maxes.data.value?.exercises ?? []" :initial="maxes.data.value?.default_exercise ?? null" />
  <AiSetupSheet v-model:open="obradi.setupOpen.value" />
</template>
