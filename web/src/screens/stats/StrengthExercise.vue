<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { toApiError } from '../../api/errors'
import { useExerciseProgressQuery, type ExerciseProgressPayload, type LiftRecord, type ProgressSession } from '../../api/strength'
import { MpBignum, MpButton, MpCard, MpChart, MpEmpty, MpIconTile, MpList, MpPageHeader, MpRange, MpRecord, MpRecords, MpSection, MpSessionRow, MpSetTiles, MpSkeleton, type SetTile } from '../../components/ui'
import { tileColumns } from '../../components/ui/strengthLayout'
import type { ChartOptions } from '../../lib/charts'
import { dateLong, dateWeekday, num } from '../../lib/format'
import { bestPoint, pointsInRange, rangeStart, samePaging, sessionsOf, setValue } from '../../lib/strengthPage'
import { liftDate, liftName, metricIcon } from '../strength/strength'
import StatsInfo from './StatsInfo.vue'
import type { InfoContent } from './stats'
import { STRENGTH_TAB, sessionLink, useLiftWords } from './strengthTab'

/**
 * One exercise (theme tpl-strength): its last session as set tiles, its records (real sets, in
 * gold, each a link to the activity it was set in), the line over time with a range switch, and
 * the sessions before the last as rows of bars. A weighed lift's line is the estimated maximum,
 * headed by "≈" and explained behind the "i"; a hold, a carry and a bodyweight exercise draw
 * their top set in their own unit and have no estimate. An exercise done once is its first card
 * alone. One request (`strength/exercises/{id}/progress`) is the screen; the range is cut out of
 * the year it sends, and older sessions are further pages of the same query. `pane`: beside the
 * list on a wide window, where it carries its own heading; `row`: the pane is wide enough for the
 * records to stand beside the last session. It tells its parent what it shows: the exercise's
 * name and the id its payload carries (an address may name another book entry of the same
 * exercise).
 */
const props = defineProps<{ id: number; pane?: boolean; row?: boolean }>()
const emit = defineEmits<{ named: [name: string | null]; shown: [id: number | null] }>()
const { t } = useI18n()
const lift = useLiftWords()

/** An address can carry any digits; only a positive whole number names a book entry. */
const valid = computed(() => Number.isSafeInteger(props.id) && props.id > 0)
const query = useExerciseProgressQuery(() => (valid.value ? props.id : null))
const pages = computed<ExerciseProgressPayload[]>(() => query.data.value?.pages ?? [])
/** The first page is the screen; the ones after it only bring older sessions. */
const data = computed<ExerciseProgressPayload | undefined>(() => pages.value[0])
const notFound = computed(() => !valid.value || (!data.value && query.isError.value && toApiError(query.error.value).status === 404))
const failed = computed(() => !data.value && query.isError.value && !notFound.value)
const exercise = computed(() => data.value?.exercise ?? null)
const name = computed(() => (exercise.value ? liftName(exercise.value) : null))
watch(name, (value) => emit('named', value), { immediate: true })
watch(() => exercise.value?.user_exercise_id ?? null, (id) => emit('shown', id), { immediate: true })

const today = computed(() => data.value?.today ?? '')
/** "Tue 3 Nov", and the plain date with its year for a session of another year. */
const day = (iso: string) => (iso.slice(0, 4) === today.value.slice(0, 4) ? dateWeekday(iso) : dateLong(iso))

/* ---- the last session ------------------------------------------------------------------------------ */
const last = computed(() => data.value?.last ?? null)
/** Sets done on each side say so once, on the card; a session that mixes both marks each such set. */
const allPerSide = (s: ProgressSession) => s.sets.length > 0 && s.sets.every((set) => set.per_side)
const tiles = computed<SetTile[]>(() => {
  const s = last.value
  if (!s) return []
  const narrow = tileColumns(s.sets.length) >= 4
  const side = allPerSide(s) ? undefined : 'slash'
  return s.sets.map((set) => ({
    ...lift.setParts(set, { added: exercise.value?.added_load, side, shortReps: narrow }),
    state: set.top ? 'top' : set.kind === 'warmup' ? 'warmup' : undefined,
  }))
})

/* ---- records ------------------------------------------------------------------------------------------ */
/** Done once: no earlier session, so nothing to compare with and nothing to draw a line through. */
const once = computed(() => !!data.value && data.value.total === 0)
function recordView(r: LiftRecord) {
  const set = lift.setParts(r.set, { added: exercise.value?.added_load, side: 'slash', shortReps: true })
  // two records can share a day (two holds, neither beating the other): the set itself tells them apart
  const key = [r.local_date, r.reps, r.set.weight_kg, r.set.reps, r.set.seconds, r.set.distance_m, r.set.per_side].join('|')
  return { key, value: set.value, unit: set.unit, note: set.sub, date: liftDate(r.local_date, today.value), to: sessionLink(r) }
}
const records = computed(() => (once.value ? [] : (data.value?.records ?? []).map(recordView)))
const recordCols = computed(() => (props.row ? 2 : records.value.length === 4 ? 4 : undefined))

/* ---- the line ------------------------------------------------------------------------------------------- */
const range = ref<string>('')
const chart = computed(() => data.value?.chart ?? null)
const days = computed(() => {
  const c = chart.value
  if (!c) return 0
  const chosen = Number(range.value)
  return c.ranges.includes(chosen) ? chosen : c.default_range
})
const rangeModel = computed({ get: () => String(days.value), set: (value: string) => (range.value = value) })
/** The API's ranges in the words the other tabs use for the same spans; a span without a name is its days. */
const RANGE_WORDS: Record<number, string> = { 28: '4w', 84: '12w', 182: '6m', 365: '1y' }
const rangeWord = (d: number, form: 'short' | 'long') => (RANGE_WORDS[d] ? t(`screens.stats.windows.${RANGE_WORDS[d]}.${form}`) : `${num(d)} ${t('ui.days', d)}`)
const rangeOptions = computed(() => (chart.value?.ranges ?? []).map((d) => ({ value: String(d), label: rangeWord(d, 'short') })))

const estimated = computed(() => chart.value?.kind === 'estimate')
const added = computed(() => exercise.value?.added_load ?? false)
const lineName = computed(() => (estimated.value ? t('screens.stats.strengthTab.estimate') : t('screens.stats.strengthTab.topSet')))
const shown = computed(() => (chart.value ? pointsInRange(chart.value.points, today.value, days.value) : []))
const chartData = computed(() => {
  const c = chart.value
  if (!c) return undefined
  const best = bestPoint(shown.value, c.unit)
  return {
    dates: shown.value.map((p) => p.local_date),
    y: shown.value.map((p) => p.value),
    breaks: shown.value.map((p) => p.breaks_before),
    mark: best ? { date: best.local_date, value: best.value, label: `${lift.inUnit(best.value, c.unit, added.value)} ${lift.unit(c.unit)}` } : undefined,
  }
})
/**
 * A value is written on the chart as everywhere else on the screen: a weight on top of body mass
 * with its "+", on the axis, in the tooltip and on the gold mark; an estimate in the tooltip as
 * in the headline, whole and behind "≈" (the axis keeps plain steps).
 */
const chartOpts = computed<ChartOptions>(() => {
  const unit = chart.value?.unit ?? 'kg'
  return {
    tone: 'strength',
    name: lineName.value,
    unit: lift.unit(unit),
    fmt: (v: number) => lift.inUnit(v, unit, added.value),
    tipFmt: estimated.value ? (v: number) => `≈ ${lift.estimate(v)}` : undefined,
    from: rangeStart(today.value, days.value),
    to: today.value,
    window: rangeWord(days.value, 'long'),
  }
})
const chartLabel = computed(() => [name.value, lineName.value, rangeWord(days.value, 'long')].filter(Boolean).join(', '))
const hasLine = computed(() => !once.value && !!chart.value && chart.value.points.length > 0)
/** The headline is an estimate and is never shown as anything else: whole kilograms behind "≈". */
const estimate = computed(() => (once.value || !data.value?.estimate ? null : lift.estimate(data.value.estimate.kg)))

const infoOpen = ref(false)
const info = computed<InfoContent | null>(() => {
  const b = data.value?.bounds
  if (!b) return null
  return {
    term: t('screens.stats.strengthTab.estimate'),
    icon: 'duotone-barbell',
    tone: 'strength',
    def: t('screens.stats.strengthTab.estimateInfo.def', { reps: num(b.est_max_reps) }),
    how: t('screens.stats.strengthTab.estimateInfo.how', { days: num(b.window_days) }),
  }
})

/* ---- earlier sessions: the first page comes with the screen, each older one is asked for ------------ */
const sessions = computed<ProgressSession[]>(() => sessionsOf(pages.value))
const hasMore = computed(() => query.hasNextPage.value)
const loadingOlder = computed(() => query.isFetchingNextPage.value)
/** The last page asked for did not come: the button says so and asks for it again. */
const olderFailed = computed(() => query.isFetchNextPageError.value)
function loadOlder(): void {
  if (!loadingOlder.value) void query.fetchNextPage()
}
/** A page answered from a history the pages before it do not show (a session added or deleted elsewhere): all of them again. */
watch(
  () => samePaging(pages.value),
  (same) => {
    if (!same && !query.isFetching.value) void query.refetch()
  },
)
/** Another exercise opens on its own default range. */
watch(
  () => props.id,
  () => {
    range.value = ''
  },
)
const sessionRows = computed(() => {
  const unit = chart.value?.unit ?? 'kg'
  const bars = sessions.value.map((s) => s.sets.map((set) => setValue(set, unit)))
  const max = Math.max(0, ...bars.flat().filter((v): v is number => v !== null))
  return sessions.value.map((s, i) => {
    const top = lift.setParts(s.top, { added: exercise.value?.added_load, side: 'slash', shortReps: true })
    return {
      key: s.session_id,
      when: day(s.local_date),
      bars: bars[i]!,
      barsMax: max > 0 ? max : null,
      barsLabel: t('screens.stats.strengthTab.sets', { n: num(s.sets.length) }, s.sets.length),
      value: top.value,
      unit: top.unit,
      note: top.sub,
      to: sessionLink(s),
    }
  })
})
</script>

<template>
  <div class="flex min-w-0 flex-col gap-3 lg:gap-4">
    <div v-if="pane && name && exercise" class="flex min-w-0 items-center gap-3">
      <MpIconTile :icon="metricIcon(exercise.measure)" tone="strength" />
      <MpPageHeader class="min-w-0 flex-1" :title="name" />
    </div>

    <template v-if="valid && query.isPending.value">
      <MpSkeleton shape="card" />
      <MpSkeleton shape="chart" />
      <MpSkeleton shape="card" />
    </template>

    <MpEmpty v-else-if="notFound" variant="card" tone="strength" icon="duotone-barbell" :title="t('screens.stats.strengthTab.notFound')">
      <template v-if="!pane" #actions><MpButton variant="secondary" :to="STRENGTH_TAB">{{ t('screens.stats.strength') }}</MpButton></template>
    </MpEmpty>
    <MpEmpty v-else-if="failed" variant="card" tone="strength" icon="duotone-wifi-slash" :title="t('screens.stats.error.title')" :text="t('screens.stats.error.text')">
      <template #actions><MpButton variant="secondary" icon="regular-arrow-clockwise" @click="query.refetch()">{{ t('common.retry') }}</MpButton></template>
    </MpEmpty>

    <template v-else-if="data">
      <MpEmpty v-if="!last" variant="card" tone="strength" icon="duotone-barbell" :title="t('screens.stats.strengthTab.never')" />

      <div v-else class="grid min-w-0 items-start gap-3 lg:gap-4" :class="row && records.length ? 'grid-cols-[minmax(0,1fr)_264px] gap-x-6' : 'grid-cols-1'">
        <div class="flex min-w-0 flex-col gap-3">
          <MpSection variant="rule" :eyebrow="t('screens.stats.strengthTab.lastSession')" />
          <MpCard :title="day(last.local_date)" :subtitle="exercise && allPerSide(last) ? lift.per(exercise.limb) : undefined" tone="strength" :action-label="sessionLink(last) ? t('screens.stats.strengthTab.openSession') : undefined" :action-to="sessionLink(last)">
            <MpSetTiles :label="t('screens.stats.strengthTab.setsLabel')" :sets="tiles" />
          </MpCard>
        </div>
        <div v-if="records.length" class="flex min-w-0 flex-col gap-3">
          <MpSection variant="rule" :eyebrow="records.length === 1 ? t('screens.stats.strengthTab.record') : t('screens.stats.strengthTab.records')" />
          <MpRecord v-if="records.length === 1" variant="wide" :value="records[0]!.value" :unit="records[0]!.unit" :note="records[0]!.note" :date="records[0]!.date" :to="records[0]!.to" />
          <MpRecords v-else variant="grid" :cols="recordCols" :label="t('screens.stats.strengthTab.records')">
            <MpRecord v-for="r in records" :key="r.key" variant="cell" :pill="r.note" :value="r.value" :unit="r.unit" :date="r.date" :to="r.to" />
          </MpRecords>
        </div>
      </div>

      <MpCard v-if="hasLine" tone="strength">
        <div class="flex min-w-0 flex-col gap-4">
          <MpBignum v-if="estimate" size="sm" prefix="≈" :label="t('screens.stats.strengthTab.estimate')" :value="estimate" :unit="lift.unit('kg')" :info="t('screens.stats.strengthTab.estimateInfo.label')" :info-open="infoOpen" @info="infoOpen = true" />
          <MpRange v-model="rangeModel" block :label="t('screens.stats.window')" :options="rangeOptions" />
          <MpChart preset="liftProgress" h="md" :label="chartLabel" :data="chartData" :opts="chartOpts" />
        </div>
      </MpCard>

      <template v-if="sessionRows.length">
        <MpSection variant="rule" :eyebrow="t('screens.stats.strengthTab.earlier')" />
        <MpList>
          <MpSessionRow v-for="s in sessionRows" :key="s.key" :when="s.when" :bars="s.bars" :bars-max="s.barsMax" :bars-label="s.barsLabel" :value="s.value" :unit="s.unit" :note="s.note" :to="s.to" />
          <template v-if="hasMore" #foot>
            <MpButton v-if="olderFailed" variant="ghost" size="sm" block icon="regular-arrow-clockwise" :loading="loadingOlder" @click="loadOlder">{{ t('screens.stats.strengthTab.olderFailed') }}</MpButton>
            <MpButton v-else variant="ghost" size="sm" block icon="regular-caret-down" :loading="loadingOlder" :label="t('screens.stats.strengthTab.older')" @click="loadOlder" />
          </template>
        </MpList>
      </template>
    </template>

    <StatsInfo v-model:open="infoOpen" :content="info" />
  </div>
</template>
