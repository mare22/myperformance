<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useRoute, useRouter, type LocationQueryRaw, type RouteLocationRaw } from 'vue-router'
import { usePatchPlanSessionMutation, usePlanQuery, type PlanSession } from '../../api/plans'
import type { PlanImportCheck } from '../../api/plans/import'
import {
  MpAlert,
  MpButton,
  MpCard,
  MpChipRow,
  MpEmpty,
  MpInfoSheet,
  MpList,
  MpRow,
  MpSection,
  MpSession,
  MpSessionList,
  MpSheet,
  MpSkeleton,
  MpTopbar,
  MpTopbarButton,
} from '../../components/ui'
import { PageDashboard } from '../../layouts/templates'
import { date, dateSpan, pct, toDate } from '../../lib/format'
import { toast } from '../../lib/toast'
import { DESKTOP, useMedia } from '../training/useMedia'
import ProposalsSection from '../ai/ProposalsSection.vue'
import PlanBlockCard from './PlanBlockCard.vue'
import PlanDaySheet from './PlanDaySheet.vue'
import PlanEditSheet from './PlanEditSheet.vue'
import PlanImportSheet from './PlanImportSheet.vue'
import PlanLinkSheet from './PlanLinkSheet.vue'
import PlanMoveSheet from './PlanMoveSheet.vue'
import PlanProseSheet from './PlanProseSheet.vue'
import PlanRaceCard from './PlanRaceCard.vue'
import PlanSkipSheet from './PlanSkipSheet.vue'
import PlanToday from './PlanToday.vue'
import PlanWeekCard from './PlanWeekCard.vue'
import { plainMarkdown, refusal, sessionIcon, sessionMinutes, sessionState, sessionTone, shortDay, usePlanWords, weekNotes } from './plan'

/**
 * Plan (`/plan`, `/plan/week/:n`; GET /api/v1/plan; theme tpl-plan). It opens
 * on today: the coach's pending plan changes first (when any), today's sessions in
 * full and the next one, then this week (the strip with planned against done per day, its purpose,
 * counts and load against the plan's band, notes behind a tap), then the block (every week as a
 * compact row with its kind and counts) and the race; the plan's prose is one tap away. Another
 * week (‹ ›, or a row of the block) shows that week and its sessions. A day (`?day=`) opens its
 * sessions in full with what the athlete may do by hand: move to another day of the week, skip with a
 * reason (undo), edit a dose or a note, link an activity. Plan against actual is counts - never
 * an adherence percentage; "unknown" (not synced) is never drawn as missed; nothing scolds.
 * A plan comes in as text ("Import a plan", PlanImportSheet): from the empty state when there is
 * none, and from the side column when one exists (a new version of it, or another plan).
 */
const props = defineProps<{ n?: string }>()
const route = useRoute()
const router = useRouter()
const wide = useMedia(DESKTOP)
const w = usePlanWords()
const { t } = w

const qs = (key: string) => (typeof route.query[key] === 'string' ? (route.query[key] as string) : null)
const planParam = computed(() => {
  const v = Number(qs('plan'))
  return Number.isInteger(v) && v > 0 ? v : null
})
const query = usePlanQuery(() => ({ plan: planParam.value, week: props.n ? Number(props.n) : null }))
const data = computed(() => query.data.value)
const week = computed(() => data.value?.week ?? null)
const today = computed(() => data.value?.today ?? '')
const focusWeek = computed(() => data.value?.focus?.week_index ?? null)
/** the week holding today (or the week the plan opens on): the today block shows only here */
const onFocus = computed(() => !props.n || (week.value !== null && week.value.week_index === focusWeek.value))

function replace(patch: Record<string, string | null | undefined>): void {
  const next: LocationQueryRaw = { ...route.query }
  for (const [k, v] of Object.entries(patch)) {
    if (v === null || v === undefined) delete next[k]
    else next[k] = v
  }
  void router.replace({ query: next })
}
function weekLink(index: number | null): RouteLocationRaw | undefined {
  if (index === null) return undefined
  const keep = planParam.value ? { plan: String(planParam.value) } : {}
  return index === focusWeek.value ? { name: 'plan', query: keep } : { name: 'plan-week', params: { n: index }, query: keep }
}

// ---- the top bar ---------------------------------------------------------------------------------

const title = computed(() => {
  const wk = week.value
  if (!wk || onFocus.value) return t('nav.plan')
  return t('plan.week', { n: wk.week_index })
})
const sub = computed(() => {
  const wk = week.value
  if (!wk) return undefined
  const race = data.value?.goal_race
  const parts = [dateSpan(wk.start_date, wk.end_date)]
  if (race && !race.is_past && race.days_until > 0) parts.push(t('plan.untilRace', { n: race.days_until }, race.days_until))
  return parts.join(' · ')
})

// ---- the day sheet (?day=) and the actions ------------------------------------------------------

const byId = computed(() => new Map<number, PlanSession>((week.value?.sessions ?? []).map((s) => [s.id, s])))
const dayKey = computed(() => qs('day'))
const day = computed(() => week.value?.days.find((d) => d.date === dayKey.value) ?? null)
const daySessions = computed(() => (day.value?.session_ids ?? []).map((id) => byId.value.get(id)).filter((s): s is PlanSession => !!s))
const dayOpen = computed({
  get: () => !!day.value,
  set: (o: boolean) => {
    if (!o) replace({ day: null })
  },
})
function openDay(date: string): void {
  replace({ day: date })
}

type Act = 'move' | 'skip' | 'unskip' | 'edit' | 'link' | 'unlink'
const acting = ref<PlanSession | null>(null)
const moveOpen = ref(false)
const skipOpen = ref(false)
const editOpen = ref(false)
const linkOpen = ref(false)
const patch = usePatchPlanSessionMutation()

async function quick(s: PlanSession, body: { skip_reason?: null; activity_id?: null }, done: string): Promise<void> {
  try {
    const r = await patch.mutateAsync({ id: s.id, patch: { version: s.version, ...body }, label: w.title(s) })
    toast({ title: r.status === 'queued' ? t('plan.queued') : done, tone: r.status === 'queued' ? 'info' : 'ok' })
  } catch (e) {
    toast({ title: refusal(e).stale ? t('plan.writeError.stale') : t('plan.writeError.write'), tone: 'watch' })
  }
}
function act(kind: Act, s: PlanSession): void {
  // one sheet at a time: the day closes under the action
  if (dayKey.value) replace({ day: null })
  acting.value = s
  if (kind === 'move') moveOpen.value = true
  else if (kind === 'skip') skipOpen.value = true
  else if (kind === 'edit') editOpen.value = true
  else if (kind === 'link') linkOpen.value = true
  else if (kind === 'unskip') void quick(s, { skip_reason: null }, t('plan.skipSheet.undone'))
  else if (kind === 'unlink') void quick(s, { activity_id: null }, t('plan.link.undone'))
}
// a session the sheets hold follows the refetched week (its version moves on after a write)
watch(byId, (map) => {
  if (acting.value) acting.value = map.get(acting.value.id) ?? acting.value
})

// ---- the week's sessions as rows (another week, or the desktop column) --------------------------

const rows = computed(() =>
  (week.value?.sessions ?? []).map((s) => {
    const at = toDate(s.date)
    const target = [w.dose(s), w.did(s), s.is_key ? t('plan.key') : null]
      .filter(Boolean)
      .join(' · ')
    return {
      id: s.id,
      title: w.title(s),
      target: target || undefined,
      icon: sessionIcon(s),
      tone: sessionTone(s),
      state: sessionState(s, today.value),
      stateLabel: s.status === 'pending' ? (s.date === today.value ? t('plan.day.today') : w.status('pending')) : w.status(s.status),
      minutes: sessionMinutes(s),
      day: { wd: shortDay(s.date), d: at ? String(at.getDate()) : '' },
      to: { query: { ...route.query, day: s.date } },
    }
  }),
)
const showRows = computed(() => !onFocus.value || wide.value)
const nextWeek = computed(() => (week.value?.next_index ? (data.value?.weeks.find((x) => x.week_index === week.value!.next_index) ?? null) : null))

// ---- prose, info, caveats -------------------------------------------------------------------------

const proseOpen = ref(false)
const proseKind = ref<'plan' | 'week'>('plan')
const prose = computed(() => {
  const p = data.value
  if (!p) return []
  if (proseKind.value === 'week') return week.value ? [{ key: 'week', title: null, text: weekNotes(week.value) }] : []
  const parts = p.plan_sections.map((s) => ({ key: `s${s.number}`, title: s.title, text: plainMarkdown(s.md) })).filter((s) => s.text)
  if (p.parse_notes.length) parts.push({ key: 'parse', title: t('plan.prose.parseNotes'), text: p.parse_notes.map((n) => (n.line ? `${n.line}: ${n.note}` : n.note)).join('\n') })
  return parts
})
const proseCount = computed(() => (data.value ? data.value.plan_sections.filter((s) => plainMarkdown(s.md)).length + (data.value.parse_notes.length ? 1 : 0) : 0))
function openProse(kind: 'plan' | 'week'): void {
  proseKind.value = kind
  proseOpen.value = true
}

const infoOpen = ref(false)
const caveats = computed(() => {
  const p = data.value
  if (!p) return []
  const out = p.caveats.map((c) => t(`plan.caveat.${c}`))
  for (const r of p.freshness.reasons ?? []) {
    if (r.code === 'sync_old') out.push(t('screens.today.fresh.sync_old', { days: r.days }))
    else if (r.code === 'never_synced') out.push(t('screens.today.fresh.never_synced'))
  }
  if (p.freshness.last_activity_date) out.push(t('plan.info.lastActivity', { date: date(p.freshness.last_activity_date) }))
  return out
})
const stale = computed(() => {
  const f = data.value?.freshness
  if (!f?.stale) return []
  return f.reasons.map((r) => (r.code === 'sync_old' ? t('screens.today.fresh.sync_old', { days: r.days }) : r.code === 'curves_behind' ? t('screens.today.fresh.curves_behind', { date: date(r.through) }) : t('screens.today.fresh.never_synced')))
})

// ---- plans (more than one) --------------------------------------------------------------------------

const planOptions = computed(() => (data.value?.plans ?? []).map((p) => ({ value: p.id, label: p.title })))
const planModel = computed({
  get: () => data.value?.plan?.id ?? null,
  set: (id: number | null) => void router.replace({ name: 'plan', query: id ? { plan: String(id) } : {} }),
})

// ---- import ----------------------------------------------------------------------------------------

const importOpen = ref(false)
/** Open the plan that was just saved: by its id when it is not the one the screen shows by itself. */
function imported(check: PlanImportCheck): void {
  const id = check.plan?.id
  void router.replace({ name: 'plan', query: id && !check.shown?.this ? { plan: String(id) } : {} })
}

const loading = computed(() => !data.value && query.isPending.value)
const blockTitle = computed(() => data.value?.plan?.title ?? t('plan.block.label'))
</script>

<template>
  <PageDashboard>
    <template #topbar>
      <MpTopbar :title="title" :sub="sub">
        <template #lead>
          <MpTopbarButton v-if="week?.prev_index" icon="regular-caret-left" :label="t('plan.prevWeek')" :to="weekLink(week.prev_index)" />
        </template>
        <template #actions>
          <MpTopbarButton v-if="week?.next_index" icon="regular-caret-right" :label="t('plan.nextWeek')" :to="weekLink(week.next_index)" />
          <MpButton v-if="data && !onFocus" variant="ghost" size="sm" :to="weekLink(focusWeek)">{{ t('plan.day.today') }}</MpButton>
          <MpTopbarButton icon="regular-flag-checkered" :label="t('plan.season')" :to="{ name: 'plan-season' }" />
        </template>
      </MpTopbar>
    </template>

    <template #hero>
      <ProposalsSection kind="training_plan" />
      <MpChipRow v-if="planOptions.length > 1" v-model="planModel" :label="t('plan.plans')" :options="planOptions" size="sm" />
      <MpAlert v-for="line in stale" :key="line" tone="info" variant="compact" :text="line" icon="regular-cloud-slash" />
    </template>

    <!-- loading: the real layout in skeletons -->
    <template v-if="loading">
      <MpCard :title="t('plan.day.today')" icon="duotone-calendar-dots" tone="volume" state="loading">
        <div class="flex flex-col gap-3" aria-busy="true"><MpSkeleton shape="text" /><MpSkeleton shape="text" w="medium" /></div>
      </MpCard>
      <MpSkeleton shape="card" />
    </template>

    <MpEmpty v-else-if="!data" variant="card" tone="volume" icon="duotone-wifi-slash" :title="t('plan.error')">
      <template #actions><MpButton variant="secondary" icon="regular-arrow-clockwise" @click="query.refetch()">{{ t('common.retry') }}</MpButton></template>
    </MpEmpty>

    <MpEmpty
      v-else-if="!data.plan || !week"
      variant="card"
      tone="volume"
      icon="duotone-calendar-dots"
      :title="data.not_found_reason === 'no_weeks' ? t('plan.empty.noWeeks') : t('plan.empty.title')"
      :text="t('plan.import.empty.text')"
    >
      <template #actions><MpButton variant="primary" icon="regular-cloud-arrow-up" @click="importOpen = true">{{ t('plan.import.open') }}</MpButton></template>
    </MpEmpty>

    <template v-else>
      <PlanToday v-if="onFocus" :data="data" @act="act" />
      <PlanWeekCard :week="week" :current="week.state === 'current'" :selected="dayKey" @select="openDay" @info="infoOpen = true" @notes="openProse('week')" />
      <template v-if="showRows">
        <MpSection size="sm" :eyebrow="t('plan.sessions')" />
        <MpSessionList>
          <MpSession
            v-for="r in rows"
            :key="r.id"
            :title="r.title"
            :target="r.target"
            :icon="r.icon"
            :tone="r.tone"
            :state="r.state"
            :state-label="r.stateLabel"
            :minutes="r.minutes"
            :day="r.day"
            :to="r.to"
          />
        </MpSessionList>
      </template>
    </template>

    <template v-if="data?.plan && week" #aside>
      <PlanBlockCard v-if="data.block" :block="data.block" :weeks="data.weeks" :selected="week.week_index" :title="blockTitle" />
      <PlanRaceCard v-if="data.goal_race" :race="data.goal_race" />
      <MpList>
        <MpRow v-if="proseCount" as="button" icon="duotone-notebook" tone="fitness" :title="t('plan.prose.title')" :sub="t('plan.prose.sub', { n: proseCount }, proseCount)" @click="openProse('plan')" />
        <MpRow as="button" icon="duotone-list-plus" tone="volume" :title="t('plan.import.open')" :sub="t('plan.import.openSub')" @click="importOpen = true" />
      </MpList>
    </template>
  </PageDashboard>

  <PlanDaySheet v-if="data" v-model:open="dayOpen" :day="day" :sessions="daySessions" :today="today" @act="act" />
  <PlanMoveSheet v-model:open="moveOpen" :session="acting" :week="week" :next="nextWeek" :today="today" />
  <PlanSkipSheet v-model:open="skipOpen" :session="acting" :reasons="data?.vocab.skip_reasons ?? []" />
  <PlanEditSheet v-model:open="editOpen" :session="acting" />
  <PlanLinkSheet v-if="linkOpen && acting" v-model:open="linkOpen" :session="acting" :today="today" />
  <PlanImportSheet v-model:open="importOpen" @saved="imported" />
  <PlanProseSheet v-model:open="proseOpen" :title="proseKind === 'week' ? t('plan.notes.week') : t('plan.prose.title')" :subtitle="proseKind === 'week' && week ? t('plan.week', { n: week.week_index }) : (data?.plan?.title ?? undefined)" :parts="prose" />

  <MpSheet v-model:open="infoOpen" variant="info" :title="t('plan.info.counts.term')">
    <MpInfoSheet
      :term="t('plan.info.counts.term')"
      :def="t('plan.info.counts.def')"
      icon="duotone-calendar-check"
      tone="volume"
      :how-label="t('plan.info.how')"
      :caveats-label="t('plan.info.caveats')"
      :caveats="caveats"
    >
      <template #how>{{ t('plan.info.counts.how', { tol: pct(data?.rules.range_tolerance ?? 0.02), flex: data?.rules.default_flex_days ?? 2 }) }}</template>
    </MpInfoSheet>
  </MpSheet>
</template>
