<script setup lang="ts">
import { computed, onBeforeUnmount, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import {
  MpAlert,
  MpButton,
  MpButtonGroup,
  MpChip,
  MpCount,
  MpEmpty,
  MpListDate,
  MpSection,
  MpSegmented,
  MpSkeleton,
  MpSpinner,
  MpSubbar,
  MpTopbarButton,
} from '../../components/ui'
import { PageFeed } from '../../layouts/templates'
import { useActivitiesInfiniteQuery } from '../../api/training/queries'
import type { TrainingFilters } from '../../api/training/filters'
import type { ActivitySort, FeedRow } from '../../api/training/types'
import { addDays, daysBetween, WEEK_START_ISO, todayIso } from '../../lib/calendar'
import { dateLong, dateRange, num, toDate } from '../../lib/format'
import { useAuthStore } from '../../stores/auth'
import FeedBests from './feed/FeedBests.vue'
import FeedCalendar from './feed/FeedCalendar.vue'
import FeedCard from './feed/FeedCard.vue'
import FeedFilterSheet from './feed/FeedFilterSheet.vue'
import FeedKpis from './feed/FeedKpis.vue'
import FeedSortSheet from './feed/FeedSortSheet.vue'
import { DEFAULT_WINDOW, RANGE_KEYS, WINDOWS, activeCount, useFeedQuery, type FeedView } from './feed/feedQuery'
import { useTrainingWords } from './shared'
import { DESKTOP, WIDE_CARD, useMedia } from './useMedia'

/**
 * Trening, the activity feed (theme tpl-trening). Everything the feed shows is in the URL query in
 * the API's own spelling (feed/feedQuery.ts), so a filter change keeps the scroll and the previous
 * cards until the next page arrives (keepPreviousData). Pages of 30 come from the server, sorted
 * and filtered there; the next page loads when the end of the list scrolls into view. Phone: the
 * sticky sport chips, the period's numbers, the cards by week, a list/calendar switch. Desktop: the
 * period presets in the page header and the calendar beside the feed.
 */
const { t, te } = useI18n()
const words = useTrainingWords()
const auth = useAuthStore()
const desktop = useMedia(DESKTOP)
const wideCard = useMedia(WIDE_CARD)
const { state, update, patchFilters } = useFeedQuery()

const filters = computed(() => state.value.filters)
const feed = useActivitiesInfiniteQuery(() => ({ ...filters.value, sort: state.value.sort, dir: state.value.dir, limit: 30 }))
const pages = computed(() => feed.data.value?.pages ?? [])
const first = computed(() => pages.value[0])
const rows = computed<FeedRow[]>(() => pages.value.flatMap((p) => p.activities))
const total = computed(() => first.value?.total)
const stale = computed(() => feed.isPlaceholderData.value)

// ---- the window ----------------------------------------------------------------------------
const windowKey = computed(() => filters.value.range ?? (filters.value.start || filters.value.end ? 'custom' : 'all'))
const windowTitle = computed(() => {
  const key = windowKey.value
  return (WINDOWS as readonly string[]).includes(key) || key === 'custom' ? t(`screens.feed.windows.${key}`) : key
})
const windowText = computed(() => {
  const f = first.value?.filters
  if (!f) return undefined
  const parts = [dateRange(f.start, f.end)]
  if (total.value !== undefined) parts.push(t('screens.feed.count', { n: num(total.value) }, total.value))
  return parts.join(' · ')
})
/** On phone (no page header) the window is named above its numbers: "Poslednje 4 nedelje · 16. okt – 12. nov". */
const phoneWindow = computed(() => {
  const f = first.value?.filters
  return f ? `${windowTitle.value} · ${dateRange(f.start, f.end)}` : windowTitle.value
})
const presetOptions = computed(() =>
  (['4w', '3m', '1y', 'all'] as const).map((w) => ({ value: w as string, label: t(`screens.feed.windowShort.${w}`) })),
)
function setWindow(w: string | undefined): void {
  patchFilters({ range: w ?? DEFAULT_WINDOW, start: undefined, end: undefined })
}

// ---- sport chips ---------------------------------------------------------------------------
const QUICK_SPORTS = [
  { value: 'runs', label: 'screens.feed.sportAlias.runs', tone: 'run' },
  { value: 'strength', label: 'screens.feed.sportAlias.strength', tone: 'strength' },
  { value: 'Hike', label: 'sport.Hike', tone: 'hike' },
  { value: 'Ride', label: 'sport.Ride', tone: 'ride' },
  { value: 'Walk', label: 'sport.Walk', tone: 'walk' },
] as const
const sports = computed(() => (filters.value.sport ? filters.value.sport.split(',').map((s) => s.trim()).filter(Boolean) : []))
function toggleSport(value: string): void {
  const now = sports.value.filter((s) => s !== 'all')
  const next = now.includes(value) ? now.filter((s) => s !== value) : [...now, value]
  patchFilters({ sport: next.join(',') || undefined })
}
const otherSports = computed(() => sports.value.filter((s) => s !== 'all' && !QUICK_SPORTS.some((q) => q.value === s)))

// ---- the other active filters as removable chips ----------------------------------------------
const chips = computed(() => {
  const f = filters.value as Record<string, unknown>
  const out: Array<{ key: string; text: string; clear: Partial<Record<keyof TrainingFilters, undefined>> }> = []
  // a window other than the one the feed opens on is a narrowing (or a widening) the chip undoes
  if (windowKey.value !== DEFAULT_WINDOW) out.push({ key: 'window', text: windowTitle.value, clear: { range: undefined, start: undefined, end: undefined } })
  for (const s of otherSports.value) out.push({ key: `sport-${s}`, text: te(`screens.feed.sportAlias.${s}`) ? t(`screens.feed.sportAlias.${s}`) : words.sport(s), clear: {} })
  if (typeof f.workout_type === 'number') {
    const wt = f.workout_type
    out.push({ key: 'workout_type', text: wt === 0 ? t('screens.feed.sheet.workoutDefault') : te(`screens.feed.workout.${wt}`) ? t(`screens.feed.workout.${wt}`) : String(wt), clear: { workout_type: undefined } })
  }
  for (const [key, lo, hi] of RANGE_KEYS) {
    const unit = t(`screens.feed.units.${key}`)
    for (const [k, side] of [[lo, 'min'], [hi, 'max']] as const) {
      const v = f[k]
      if (typeof v === 'number') out.push({ key: k, text: t(`screens.feed.chips.${side}`, { v: num(v, Number.isInteger(v) ? 0 : 2), unit }).trim(), clear: { [k]: undefined } })
    }
  }
  if (f.has_gps !== undefined) out.push({ key: 'has_gps', text: t(f.has_gps ? 'screens.feed.chips.gpsYes' : 'screens.feed.chips.gpsNo'), clear: { has_gps: undefined } })
  if (f.has_rpe !== undefined) out.push({ key: 'has_rpe', text: t(f.has_rpe ? 'screens.feed.chips.rpeYes' : 'screens.feed.chips.rpeNo'), clear: { has_rpe: undefined } })
  if (f.include_commute) out.push({ key: 'include_commute', text: t('screens.feed.chips.commute'), clear: { include_commute: undefined } })
  if (typeof f.q === 'string') out.push({ key: 'q', text: t('screens.feed.chips.q', { q: f.q }), clear: { q: undefined } })
  return out
})
function removeChip(chip: { key: string; clear: Partial<Record<keyof TrainingFilters, undefined>> }): void {
  if (chip.key.startsWith('sport-')) toggleSport(chip.key.slice(6))
  else patchFilters(chip.clear)
}
const narrowings = computed(() => activeCount(filters.value))

// ---- sheets ----------------------------------------------------------------------------------
const filterOpen = ref(false)
const filterFocus = ref<'q' | null>(null)
const sortOpen = ref(false)
function openFilters(focus: 'q' | null = null): void {
  filterFocus.value = focus
  filterOpen.value = true
}
function applyFilters(next: TrainingFilters): void {
  update({ filters: next })
}
function changeSort(sort: ActivitySort, dir: 'asc' | 'desc'): void {
  update({ sort, dir })
  sortOpen.value = false
}
const sortLabel = computed(() => t(`screens.feed.sorts.${state.value.sort}`))
/** The widest view: every sport over the whole history, nothing else narrowing it. */
function resetAll(): void {
  update({ filters: { range: 'all' }, sort: 'date', dir: 'desc' })
}

// ---- views ---------------------------------------------------------------------------------
const viewOptions = computed(() => [
  { value: 'list' as FeedView, label: t('screens.feed.views.list') },
  { value: 'calendar' as FeedView, label: t('screens.feed.views.calendar') },
])
const view = computed({ get: () => state.value.view, set: (v: FeedView) => update({ view: v }) })
const month = computed({ get: () => state.value.month, set: (m: string | null) => update({ month: m }) })
const showList = computed(() => desktop.value || view.value === 'list')
const showCalendar = computed(() => desktop.value || view.value === 'calendar')

// ---- weeks (only when the feed is by date) -------------------------------------------------------
const weekStart = computed(() => WEEK_START_ISO[auth.user?.week_start ?? 'monday'] ?? 1)
function weekOf(iso: string): string {
  const d = toDate(iso)
  if (!d) return iso
  const isoWeekday = ((d.getDay() + 6) % 7) + 1
  return addDays(iso, -((isoWeekday - weekStart.value + 7) % 7))
}
function weekLabel(start: string): string {
  const thisWeek = weekOf(todayIso())
  if (start === thisWeek) return t('screens.feed.weeks.this')
  if (daysBetween(start, thisWeek) === 7) return t('screens.feed.weeks.last')
  const end = addDays(start, 6)
  const year = toDate(end)?.getFullYear()
  return year === new Date().getFullYear() ? dateRange(start, end) : `${dateRange(start, end)} · ${year}`
}
const groups = computed(() => {
  if (state.value.sort !== 'date') return [{ key: 'all', label: null as string | null, rows: rows.value }]
  const out: Array<{ key: string; label: string | null; rows: FeedRow[] }> = []
  for (const row of rows.value) {
    const wk = weekOf(row.local_date)
    const last = out[out.length - 1]
    if (last && last.key === wk) last.rows.push(row)
    else out.push({ key: wk, label: weekLabel(wk), rows: [row] })
  }
  return out
})
const sortedText = computed(() =>
  state.value.sort === 'date'
    ? null
    : t('screens.feed.sortedBy', { key: sortLabel.value, dir: t(state.value.dir === 'desc' ? 'screens.feed.dir.desc' : 'screens.feed.dir.asc') }),
)

// ---- what the payload says it does not know ---------------------------------------------------
// the API names only a sport the query typed itself, never a member of an alias such as runs
const unknownSports = computed(() => first.value?.filters.unknown_sports ?? [])
const unreadable = computed(() => first.value?.filters.unreadable ?? [])
const clamped = computed(() => (first.value?.filters.clamped_to_first_activity && windowKey.value !== 'all' ? first.value.filters.start : null))

// ---- endless list ----------------------------------------------------------------------------
const sentinel = ref<HTMLElement | null>(null)
let observer: IntersectionObserver | null = null
watch(sentinel, (el) => {
  observer?.disconnect()
  if (!el || !('IntersectionObserver' in window)) return
  observer = new IntersectionObserver(
    (entries) => {
      if (entries.some((e) => e.isIntersecting) && feed.hasNextPage.value && !feed.isFetchingNextPage.value) void feed.fetchNextPage()
    },
    { rootMargin: '600px 0px' },
  )
  observer.observe(el)
})
onBeforeUnmount(() => observer?.disconnect())
</script>

<template>
  <PageFeed :title="t('screens.feed.title')" :eyebrow="t('screens.feed.eyebrow')" eyebrow-tone="volume" :heading="windowTitle" :window="windowText">
    <template #actions>
      <!-- a gym session written by hand (with or without the watch): the logger -->
      <MpTopbarButton class="lg:hidden" icon="regular-barbell" :label="t('strength.new.title')" :to="{ name: 'strength-new' }" />
      <MpTopbarButton icon="regular-magnifying-glass" :label="t('screens.feed.search')" @click="openFilters('q')" />
      <span class="flex lg:hidden">
        <MpTopbarButton :icon="state.dir === 'asc' ? 'regular-sort-ascending' : 'regular-sort-descending'" :label="t('screens.feed.sort')" @click="sortOpen = true" />
        <span class="relative inline-flex">
          <MpTopbarButton icon="regular-sliders-horizontal" :label="narrowings ? t('screens.feed.filtersActive', { n: narrowings }) : t('screens.feed.filters')" @click="openFilters()" />
          <MpCount v-if="narrowings" attached>{{ narrowings }}</MpCount>
        </span>
      </span>
    </template>

    <template #header-actions>
      <MpButtonGroup :model-value="windowKey" :label="t('screens.feed.sheet.window')" :options="presetOptions" @update:model-value="setWindow" />
      <MpButton variant="secondary" size="sm" :icon="state.dir === 'asc' ? 'regular-sort-ascending' : 'regular-sort-descending'" @click="sortOpen = true">{{ sortLabel }}</MpButton>
      <MpButton variant="secondary" size="sm" icon="regular-sliders-horizontal" :count="narrowings || undefined" @click="openFilters()">
        {{ t('screens.feed.filters') }}
      </MpButton>
      <MpButton variant="secondary" size="sm" icon="regular-barbell" :to="{ name: 'strength-new' }">{{ t('strength.new.title') }}</MpButton>
    </template>

    <template #filters>
      <MpSubbar>
        <MpChip :pressed="sports.length === 0 || sports.includes('all')" @click="patchFilters({ sport: undefined })">{{ t('screens.feed.sportAlias.all') }}</MpChip>
        <MpChip v-for="s in QUICK_SPORTS" :key="s.value" :pressed="sports.includes(s.value)" :tone="s.tone" dot @click="toggleSport(s.value)">{{ t(s.label) }}</MpChip>
        <MpChip v-for="chip in chips" :key="chip.key" removable :text="chip.text" @remove="removeChip(chip)" />
        <template v-if="stale" #end><MpSpinner size="sm" :label="t('screens.feed.loadingMore')" /></template>
      </MpSubbar>
    </template>

    <div class="lg:hidden">
      <MpSegmented v-model="view" :label="t('screens.feed.views.label')" :options="viewOptions" block />
    </div>

    <MpAlert v-for="u in unknownSports" :key="u.requested" tone="info" variant="compact">
      {{ t('screens.feed.unknownSport', { sport: words.sport(u.requested) }) }}
      <template v-if="u.did_you_mean">{{ ' ' + t('screens.feed.didYouMean', { sport: u.did_you_mean }) }}</template>
    </MpAlert>
    <MpAlert v-if="unreadable.length" tone="watch" variant="compact" :text="t('screens.feed.unreadable', { keys: unreadable.join(', ') })" />
    <MpAlert v-if="clamped" tone="info" variant="compact" :text="t('screens.feed.clamped', { date: dateLong(clamped) })" />

    <template v-if="showList">
      <MpSection class="lg:hidden" size="sm" :eyebrow="phoneWindow" />
      <FeedKpis :filters="filters" />

      <template v-if="feed.isPending.value">
        <MpSkeleton v-for="i in 3" :key="i" shape="card" />
      </template>
      <MpEmpty v-else-if="feed.isError.value" variant="card" tone="danger" icon="duotone-wifi-slash" :title="t('screens.feed.error.title')" :text="t('screens.feed.error.text')">
        <template #actions><MpButton variant="secondary" icon="regular-arrow-clockwise" @click="feed.refetch()">{{ t('screens.feed.error.retry') }}</MpButton></template>
      </MpEmpty>
      <MpEmpty
        v-else-if="total === 0"
        variant="card"
        tone="run"
        icon="duotone-person-simple-run"
        :title="narrowings || sports.length || windowKey !== 'all' ? t('screens.feed.empty.title') : t('screens.feed.empty.noneTitle')"
        :text="narrowings || sports.length || windowKey !== 'all' ? t('screens.feed.empty.text') : t('screens.feed.empty.noneText')"
      >
        <template v-if="narrowings || sports.length || windowKey !== 'all'" #actions>
          <MpButton variant="secondary" icon="regular-funnel-simple-x" @click="resetAll">{{ t('screens.feed.empty.reset') }}</MpButton>
        </template>
      </MpEmpty>
      <template v-else>
        <MpListDate v-if="sortedText">{{ sortedText }}</MpListDate>
        <template v-for="group in groups" :key="group.key">
          <MpListDate v-if="group.label">{{ group.label }}</MpListDate>
          <FeedCard v-for="row in group.rows" :key="row.id" :row="row" :wide="wideCard" />
        </template>
        <div ref="sentinel" class="flex flex-col items-center gap-2 py-2">
          <MpButton v-if="feed.hasNextPage.value" variant="ghost" size="sm" :loading="feed.isFetchingNextPage.value" @click="feed.fetchNextPage()">
            {{ feed.isFetchingNextPage.value ? t('screens.feed.loadingMore') : t('screens.feed.loadMore') }}
          </MpButton>
          <MpListDate v-else-if="rows.length > 3">{{ t('screens.feed.end') }}</MpListDate>
        </div>
      </template>
    </template>

    <template #aside>
      <div v-if="showCalendar" class="flex flex-col gap-3 lg:gap-4 min-w-0">
        <FeedCalendar v-model:month="month" :filters="filters" :week-start="auth.user?.week_start" />
        <FeedBests v-if="desktop" />
      </div>
    </template>
  </PageFeed>

  <FeedFilterSheet v-model:open="filterOpen" :filters="filters" :extents="first?.filters.extents" :focus="filterFocus" @apply="applyFilters" />
  <FeedSortSheet v-model:open="sortOpen" :sort="state.sort" :dir="state.dir" @change="changeSort" />
</template>
