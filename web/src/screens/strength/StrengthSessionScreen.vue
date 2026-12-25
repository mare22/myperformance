<script setup lang="ts">
import { computed, nextTick, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { onBeforeRouteLeave, onBeforeRouteUpdate, useRoute, useRouter, type RouteLocationNormalized, type RouteLocationRaw } from 'vue-router'
import { toApiError } from '../../api/errors'
import { newClientId, useActivityStrengthQuery, useUpdateSessionMutation, type Metric, type MovementHit, type SessionExercise, type SessionPayload, type SetInput, type StrengthSet } from '../../api/strength'
import { MpAlert, MpButton, MpEmpty, MpKpi, MpKpiGrid, MpSkeleton, MpSuccess, MpTopbarButton } from '../../components/ui'
import { PageDetail } from '../../layouts/templates'
import { dateFull, duration, isoDay, num } from '../../lib/format'
import { toast } from '../../lib/toast'
import { liftKg } from './strength'
import { forgetDrafts } from './session/drafts'
import ExerciseLogger from './session/ExerciseLogger.vue'
import ExercisePickerSheet from './session/ExercisePickerSheet.vue'
import ExerciseSheet from './session/ExerciseSheet.vue'
import NewSessionPanel from './session/NewSessionPanel.vue'
import SentenceCard from './session/SentenceCard.vue'
import SessionAside from './session/SessionAside.vue'
import SessionSheet from './session/SessionSheet.vue'
import SetSheet from './session/SetSheet.vue'
import { useRestTimer } from './session/rest'
import { useStepBack } from './stepBack'
import { movementInput, rowKey, rowRef, useSessionEditor } from './session/useSessionEditor'
import AiSetupSheet from '../ai/AiSetupSheet.vue'
import { provideObradi } from '../ai/useObradi'

/**
 * The gym logger and one session's detail - one screen (theme tpl-snaga; Hevy/Strong-fast).
 *
 * `/snaga/novi?date=&activity=`: nothing is saved until the first exercise is picked (then the
 * session is created with it in one write and the address becomes `/snaga/<client id>`), a
 * repeat of an earlier session, or a typed sentence. `/snaga/:id` (server or client id): the
 * session. Today's sessions (and any with `?edit=1`) open as the logger - every change is one
 * write through the outbox, drawn at once (useSessionEditor); older ones open read-only with
 * "Izmeni". Headline: working sets (tonnage only as a small, partial-aware detail), and the
 * watch activity's time, heart rate and load (kilograms never feed a load curve). Aside: today
 * against last time, sets per muscle. A sentence waiting to be processed shows as written.
 * A manual session left (or finished) without a single set and without a note did not happen:
 * it is deleted on the way out (the server already counts it nowhere, StrengthSession::recorded).
 * A look at one of its exercises' history is not a way out: the session, and what was typed into
 * its rows, is there on the way back.
 * The back arrow returns to where the session was opened from (the feed, an activity, the
 * Strength page, an exercise's screen); an address opened directly has the activity or the feed
 * behind it.
 */
const props = defineProps<{ id?: string }>()
const { t } = useI18n()
const route = useRoute()
const router = useRouter()
/** "Obradi" on a waiting sentence (SentenceCard) */
const obradi = provideObradi()

// ------------------------------------------------------------------ which session
const startedKey = ref<string | null>(null)
const key = computed(() => props.id ?? startedKey.value)
const editor = useSessionEditor(key)
const view = editor.view
const isNew = computed(() => !key.value)
const query = editor.query
const notFound = computed(() => !view.value && query.isError.value && toApiError(query.error.value).status === 404)

const day = computed(() => (typeof route.query.date === 'string' && /^\d{4}-\d{2}-\d{2}$/.test(route.query.date) ? route.query.date : isoDay(new Date())))
const activityId = computed(() => (typeof route.query.activity === 'string' && /^\d+$/.test(route.query.activity) ? Number(route.query.activity) : null))

// a watch activity that has its session already: that session, not a second one
const forActivity = useActivityStrengthQuery(() => activityId.value, () => isNew.value && !!activityId.value)
watch(
  () => forActivity.data.value?.session?.session.id,
  (id) => {
    if (id && isNew.value) void router.replace({ name: 'strength-session', params: { id: String(id) } })
  },
)

function begin(input: Parameters<typeof editor.start>[0], movements: MovementHit[]): void {
  const base = activityId.value ? { activity_id: activityId.value } : { local_date: day.value }
  const id = editor.start({ client_id: newClientId(), ...base, ...input }, movements)
  startedKey.value = id
  void router.replace({ name: 'strength-session', params: { id } })
}

// ------------------------------------------------------------------ the logger or the detail
const today = isoDay(new Date())
const editing = computed(() => {
  const p = view.value
  if (!p || !p.session.editable.sets) return false
  if (route.query.edit === '1') return true
  if (route.query.edit === '0') return false
  return editor.local.value || p.session.id < 0 || !p.session.local_date || p.session.local_date >= today || !p.exercises.length
})
const done = computed(() => route.query.edit === '0')
function setEdit(on: boolean): void {
  void router.replace({ query: { ...route.query, edit: on ? '1' : '0' } })
}

const title = computed(() => {
  const p = view.value
  if (isNew.value) return t('strength.new.title')
  return p?.activity?.name?.trim() || t('strength.session.title')
})
const sub = computed(() => {
  const s = view.value?.session
  if (s?.local_date) return [dateFull(s.local_date), s.time].filter(Boolean).join(' · ')
  return isNew.value ? dateFull(day.value) : undefined
})
/** Where the session belongs: its activity, else the feed. After a delete, and behind an address opened directly. */
const back = computed<RouteLocationRaw>(() => {
  const a = view.value?.session.activity_id ?? activityId.value
  return a ? { name: 'activity', params: { id: a } } : { name: 'feed' }
})
const stepBack = useStepBack(back)

// ------------------------------------------------------------------ headline
const kpis = computed(() => {
  const p = view.value
  if (!p) return []
  const a = p.activity
  const tot = p.totals
  const pending = p.session.status !== 'parsed'
  // tonnage is never a headline: a small, partial-aware detail (and nothing when nothing was weighed)
  const ton = tot.tonnage_kg ? t(tot.tonnage_partial ? 'strength.session.kpi.tonnageFloor' : 'strength.session.kpi.tonnage', { kg: liftKg(tot.tonnage_kg) }) : null
  const sets = {
    key: 'sets',
    label: t('strength.session.kpi.sets'),
    value: pending ? null : num(tot.working_sets),
    tone: 'strength' as const,
    sub: pending ? t('strength.status.pending') : a ? [t('strength.count.exercises', { n: tot.exercises }, tot.exercises), ton].filter(Boolean).join(' · ') : (ton ?? undefined),
  }
  const time = { key: 'time', label: t('strength.session.kpi.time'), value: a?.moving_time_s ? duration(a.moving_time_s) : null, tone: 'time' as const, sub: a ? undefined : t('strength.session.kpi.noWatch') }
  if (!a) {
    // no watch: no heart rate and no load to show; what the sets say instead
    return [
      sets,
      { key: 'exercises', label: t('strength.session.kpi.exercises'), value: pending ? null : num(tot.exercises), tone: 'strength' as const, sub: undefined },
      { key: 'reps', label: t('strength.session.kpi.reps'), value: pending || tot.reps === null ? null : num(tot.reps), tone: 'strength' as const, sub: undefined },
      time,
    ]
  }
  return [
    sets,
    time,
    { key: 'hr', label: t('strength.session.kpi.hr'), value: a.avg_hr ? num(a.avg_hr) : null, unit: t('strength.units.bpm'), tone: 'hr' as const, sub: a.max_hr ? t('strength.session.kpi.maxHr', { v: num(a.max_hr) }) : undefined },
    {
      key: 'load',
      label: t('strength.session.kpi.load'),
      value: a.load !== null && a.load !== undefined ? num(a.load) : null,
      tone: 'fatigue' as const,
      // where the load came from (heart rate, else duration), then the rating's sRPE beside it as
      // its own figure: the rating never feeds the load
      sub:
        [a.load !== null && a.load !== undefined && a.load_source ? t(`screens.activity.metrics.sources.${a.load_source}`) : null, a.srpe ? t('strength.session.kpi.srpe', { v: num(a.srpe) }) : null]
          .filter(Boolean)
          .join(' · ') || undefined,
    },
  ]
})
/** while logging: three compact tiles (sets, then the watch's time and pulse or the set counts) so the sets start high on a phone */
const shownKpis = computed(() => (editing.value ? kpis.value.slice(0, 3) : kpis.value))
const caveats = computed(() =>
  (view.value?.caveats ?? []).filter((c) => !['pending', 'needs_input', 'tonnage_floor', 'link_choice'].includes(c.code)).map((c) => ({ code: c.code, text: t(`strength.caveats.${c.code}`, { n: (c.n as number) ?? 0 }) })),
)
const linkChoice = computed(() => {
  const p = view.value
  return p && !p.session.activity_id && p.link.candidates.length > 0 && p.session.editable.details ? p.link.candidates.length : 0
})

// ------------------------------------------------------------------ sheets
const pickerOpen = ref(false)
const sessionOpen = ref(false)
const setOpen = ref(false)
const exOpen = ref(false)
const setTarget = ref<{ ex: SessionExercise; target: { set: StrengthSet } | { draft: number; values: SetInput } } | null>(null)
const exTarget = ref<SessionExercise | null>(null)
const loggers = ref<Record<string, InstanceType<typeof ExerciseLogger> | null>>({})

/** the live line of a target (the view moves on under an open sheet) */
const liveEx = (ex: SessionExercise | null | undefined) => (ex ? (view.value?.exercises.find((e) => rowKey(e) === rowKey(ex)) ?? null) : null)
const exIndex = (ex: SessionExercise | null) => (ex ? (view.value?.exercises.findIndex((e) => rowKey(e) === rowKey(ex)) ?? -1) : -1)

function pick(movement: MovementHit): void {
  if (isNew.value) {
    begin({ exercises: [{ ...movementInput(movement), metric: movement.metric }] }, [movement])
    return
  }
  editor.addMovement(movement, { metric: movement.metric })
  void nextTick(() => window.scrollTo({ top: document.body.scrollHeight, behavior: matchMedia('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth' }))
}
function createOwn(name: string): void {
  const own: MovementHit = { ref: '', user_exercise_id: null, exercise_id: null, name, name_sr: null, aliases: [], metric: 'weight_reps', pattern: null, equipment: null, primary_muscles: [], secondary_muscles: [], in_book: true, key_lift: false, sessions: 0, last_date: null, has_tested_max: false, matched: null, last: null }
  pick(own)
}
function repeat(p: SessionPayload, movements: MovementHit[]): void {
  begin({ exercises: p.exercises.map((e) => ({ ...movementInput(e), metric: e.metric })) }, movements)
}
function writeSentence(text: string): void {
  begin({ sentence: text }, [])
}

const relink = useUpdateSessionMutation()
async function linkExisting(sessionId: number): Promise<void> {
  if (!activityId.value) return
  try {
    await relink.mutateAsync({ id: sessionId, patch: { activity_id: activityId.value } })
    void router.replace({ name: 'strength-session', params: { id: String(sessionId) } })
  } catch {
    toast({ title: t('strength.logger.writeFailed'), tone: 'watch' })
  }
}

function openSet(ex: SessionExercise, target: { set: StrengthSet } | { draft: number; values: SetInput }): void {
  setTarget.value = { ex, target }
  setOpen.value = true
}
const setTitle = computed(() => {
  const s = setTarget.value
  if (!s) return ''
  const target = s.target
  const kind = 'set' in target ? target.set.kind : target.values.kind
  if (kind === 'warmup') return t('strength.setSheet.kind.warmup')
  // the working set's number, as the row prints it
  const before = 'set' in target ? s.ex.sets.slice(0, s.ex.sets.findIndex((x) => rowKey(x) === rowKey(target.set))) : s.ex.sets
  const n = before.filter((x) => x.kind !== 'warmup').length + 1
  return 'set' in target ? t('strength.setSheet.title', { n: num(n) }) : t('strength.setSheet.titleNew', { n: num(n) })
})
const setIndex = computed(() => {
  const s = setTarget.value
  const ex = liveEx(s?.ex)
  if (!s || !ex || !('set' in s.target)) return -1
  const k = rowKey(s.target.set)
  return ex.sets.findIndex((x) => rowKey(x) === k)
})
function onSetSave(patch: Parameters<typeof editor.patchSet>[1]): void {
  const s = setTarget.value
  if (s && 'set' in s.target) void editor.patchSet(s.target.set, patch)
}
function onSetLog(values: SetInput): void {
  const s = setTarget.value
  if (!s || !('draft' in s.target)) return
  const ex = liveEx(s.ex)
  if (!ex) return
  loggers.value[rowKey(ex)]?.logFromSheet(s.target.draft, values)
}
function onSetRemove(): void {
  const s = setTarget.value
  const ex = liveEx(s?.ex)
  if (s && ex && 'set' in s.target) editor.removeSet(ex, s.target.set)
}
function onSetMove(by: -1 | 1): void {
  const s = setTarget.value
  const ex = liveEx(s?.ex)
  if (s && ex && 'set' in s.target) editor.moveSet(ex, s.target.set, by)
}

function openExercise(ex: SessionExercise): void {
  exTarget.value = ex
  exOpen.value = true
}
function onExerciseSave(changes: { metric?: Metric; note?: string | null; perSide?: boolean }): void {
  const ex = liveEx(exTarget.value)
  if (!ex) return
  const patch: { metric?: Metric; note?: string | null } = {}
  if (changes.metric) patch.metric = changes.metric
  if ('note' in changes) patch.note = changes.note ?? null
  if (Object.keys(patch).length) void editor.patchExercise(ex, patch)
  if (changes.perSide !== undefined) for (const s of ex.sets) if (s.per_side !== changes.perSide) void editor.patchSet(s, { per_side: changes.perSide })
}

// ------------------------------------------------------------------ rest timer
const rest = useRestTimer(() => key.value)
function restFor(ex: SessionExercise) {
  return rest.restFor(String(rowRef(ex)), (target) => t('strength.logger.restOf', { t: target }))
}
function onLogged(ex: SessionExercise): void {
  rest.start(String(rowRef(ex)), ex.ref)
}

// ------------------------------------------------------------------ session details
async function removeSession(): Promise<void> {
  const target = back.value
  if (await editor.remove()) {
    toast({ title: t('strength.session.removed'), tone: 'ok' })
    void router.replace(target)
  }
}
function finish(): void {
  if (isEmpty(view.value)) {
    // nothing was logged: no session to keep (the leave guard deletes it)
    void router.replace(back.value)
    return
  }
  setEdit(false)
  toast({ title: t('strength.session.saved'), tone: 'ok' })
}

// ------------------------------------------------------------------ left without a set
/** a manual session with no set and no note: a training that did not happen */
function isEmpty(p: SessionPayload | null): boolean {
  return !!p && p.session.manual && p.session.status === 'parsed' && p.session.editable.delete && !p.session.note?.trim() && p.exercises.every((e) => e.sets.length === 0)
}
/**
 * Not a leave: the same session under its new address (/snaga/novi -> /snaga/<client id>,
 * ?edit=0), and the screen of one of its exercises, which the back arrow there returns from.
 */
function stays(to: RouteLocationNormalized): boolean {
  return to.name === 'strength-exercise' || (to.name === 'strength-session' && String(to.params.id) === key.value)
}
/** The way out: what was typed and not logged is forgotten, and a session without a set is deleted. */
function onWayOut(to: RouteLocationNormalized): void {
  if (!key.value || stays(to)) return
  forgetDrafts((view.value?.exercises ?? []).map(rowKey))
  if (!isEmpty(view.value)) return
  void editor.remove().then((gone) => gone && toast({ title: t('strength.session.emptyRemoved'), tone: 'ok' }))
}
onBeforeRouteLeave((to) => onWayOut(to))
onBeforeRouteUpdate((to) => onWayOut(to))
</script>

<template>
  <PageDetail :title="title" :sub="sub">
    <template #lead><MpTopbarButton icon="regular-caret-left" :label="t('ui.back')" @click="stepBack" /></template>
    <template v-if="view" #actions>
      <MpButton v-if="editing" class="hidden lg:inline-flex" variant="primary" size="sm" icon="bold-check-circle" @click="finish">{{ t('strength.session.finish') }}</MpButton>
      <template v-else-if="view.session.editable.sets">
        <MpButton class="hidden lg:inline-flex" variant="ghost" size="sm" icon="regular-pencil-simple" @click="setEdit(true)">{{ t('strength.session.edit') }}</MpButton>
        <MpTopbarButton class="lg:hidden" icon="regular-pencil-simple" :label="t('strength.session.edit')" @click="setEdit(true)" />
      </template>
      <MpTopbarButton icon="regular-dots-three-vertical" :label="t('strength.sessionSheet.title')" @click="sessionOpen = true" />
    </template>

    <template #headline>
      <template v-if="view && !isNew">
        <MpSuccess v-if="done && !editing && view.exercises.length" :text="t('strength.session.savedTitle')" :sub="t('strength.session.savedSub', { n: view.totals.working_sets }, view.totals.working_sets)" tone="strength" />
        <MpKpiGrid :cols="editing ? 3 : 4">
          <MpKpi v-for="k in shownKpis" :key="k.key" size="sm" :label="k.label" :value="k.value" :unit="'unit' in k ? k.unit : undefined" :tone="k.tone" :sub="editing ? undefined : k.sub" />
        </MpKpiGrid>
        <MpAlert v-if="editor.waiting.value" tone="info" variant="compact" icon="regular-cloud-slash" :text="t('strength.session.waiting', { n: editor.waiting.value }, editor.waiting.value)" />
        <MpAlert v-for="c in caveats" :key="c.code" tone="info" variant="compact" :text="c.text" />
        <MpAlert v-if="linkChoice" tone="info" variant="compact" :text="t('strength.caveats.link_choice', { n: linkChoice }, linkChoice)">
          <template #actions><MpButton variant="ghost" size="sm" icon="regular-link" @click="sessionOpen = true">{{ t('strength.sessionSheet.link') }}</MpButton></template>
        </MpAlert>
      </template>
    </template>

    <!-- not written yet -->
    <NewSessionPanel v-if="isNew" part="main" :day="day" :activity-id="activityId" @add="pickerOpen = true" @sentence="writeSentence" />

    <template v-else-if="!view && query.isPending.value">
      <MpSkeleton shape="card" />
      <MpSkeleton shape="card" />
    </template>
    <MpEmpty v-else-if="notFound" variant="card" tone="strength" icon="duotone-barbell" :title="t('strength.session.notFound.title')" :text="t('strength.session.notFound.text')">
      <template #actions><MpButton variant="secondary" :to="{ name: 'feed' }">{{ t('strength.session.notFound.back') }}</MpButton></template>
    </MpEmpty>
    <MpEmpty v-else-if="!view" variant="card" tone="danger" icon="duotone-wifi-slash" :title="t('strength.session.error.title')" :text="t('strength.session.error.text')">
      <template #actions><MpButton variant="secondary" icon="regular-arrow-clockwise" @click="query.refetch()">{{ t('strength.session.error.retry') }}</MpButton></template>
    </MpEmpty>

    <template v-else>
      <SentenceCard v-if="view.session.status !== 'parsed'" :session="view.session" @save="(s) => editor.patchSession({ sentence: s })" />
      <ExerciseLogger
        v-for="ex in view.exercises"
        :key="rowKey(ex)"
        :ref="(el) => (loggers[rowKey(ex)] = el as InstanceType<typeof ExerciseLogger> | null)"
        :ex="ex"
        :editor="editor"
        :editable="editing"
        :rest="editing ? restFor(ex) : null"
        @set="(target) => openSet(ex, target)"
        @options="openExercise(ex)"
        @logged="onLogged(ex)"
      />
      <MpEmpty
        v-if="!view.exercises.length && view.session.status === 'parsed'"
        variant="dashed"
        tone="strength"
        icon="duotone-barbell"
        :title="t('strength.session.noExercises')"
        :text="editing ? t('strength.session.noExercisesText') : undefined"
      />
      <template v-if="editing">
        <MpButton variant="secondary" size="lg" icon="bold-plus" block @click="pickerOpen = true">{{ t('strength.new.addExercise') }}</MpButton>
        <MpButton v-if="view.exercises.length" class="lg:hidden" variant="primary" size="lg" icon="bold-check-circle" block @click="finish">{{ t('strength.session.finish') }}</MpButton>
      </template>
    </template>

    <template v-if="isNew" #aside>
      <NewSessionPanel part="aside" :day="day" :activity-id="activityId" @repeat="repeat" @link="linkExisting" />
    </template>
    <template v-else-if="view && view.exercises.length" #aside>
      <SessionAside :payload="view" />
    </template>
  </PageDetail>

  <ExercisePickerSheet v-model:open="pickerOpen" @pick="pick" @create="createOwn" />
  <SetSheet
    v-model:open="setOpen"
    :ex="liveEx(setTarget?.ex)"
    :target="setTarget?.target ?? null"
    :title="setTitle"
    :can-move-up="setIndex > 0"
    :can-move-down="setIndex >= 0 && setIndex < (liveEx(setTarget?.ex)?.sets.length ?? 0) - 1"
    @save="onSetSave"
    @log="onSetLog"
    @remove="onSetRemove"
    @move="onSetMove"
  />
  <ExerciseSheet
    v-model:open="exOpen"
    :ex="liveEx(exTarget)"
    :can-move-up="exIndex(liveEx(exTarget)) > 0"
    :can-move-down="exIndex(liveEx(exTarget)) >= 0 && exIndex(liveEx(exTarget)) < (view?.exercises.length ?? 0) - 1"
    @save="onExerciseSave"
    @move="(by) => liveEx(exTarget) && editor.moveExercise(liveEx(exTarget)!, by)"
    @remove="() => liveEx(exTarget) && editor.removeExercise(liveEx(exTarget)!)"
  />
  <SessionSheet v-model:open="sessionOpen" :payload="view" @save="(patch) => editor.patchSession(patch)" @remove="removeSession" />
  <AiSetupSheet v-model:open="obradi.setupOpen.value" />
</template>
