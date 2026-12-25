<script setup lang="ts">
import { computed, nextTick, ref, toRef } from 'vue'
import { useI18n } from 'vue-i18n'
import type { SessionExercise, SetInput, SetPatch, StrengthSet } from '../../../api/strength'
import { MpBadge, MpButton, MpCard, MpSets, type SetRow } from '../../../components/ui'
import { num } from '../../../lib/format'
import { amountField, amountOf, liftAlt, liftDate, liftKg, liftName, metricIcon, quote, useStrengthWords } from '../strength'
import { draftOf } from './drafts'
import { rowKey, type SessionEditor } from './useSessionEditor'

/**
 * One movement of the logger (theme tpl-snaga, `.mp-sets`): the sets logged so far (done, lime),
 * then last time's sets not logged yet as greyed placeholders ("prošli put") - one tap on the
 * check logs a row as it was, or with what was typed over it; Enter does the same and moves on.
 * "+ Serija" copies the row above. The set number opens the set's sheet (kind, per side,
 * steppers, delete); the dots the movement's sheet. Without `editable` it is the read-only table.
 * Every change is one write through the editor (instant, optimistic, through the outbox).
 */
const props = defineProps<{
  ex: SessionExercise
  editor: SessionEditor
  editable: boolean
  rest?: { progress: number; time: string; of: string } | null
}>()
const emit = defineEmits<{
  set: [payload: { set: StrengthSet } | { draft: number; values: SetInput }]
  options: []
  logged: []
}>()
const { t } = useI18n()
const words = useStrengthWords()
const sets = ref<InstanceType<typeof MpSets> | null>(null)

const field = computed(() => amountField(props.ex.metric))
const prev = computed(() => props.ex.previous?.sets ?? [])
const kgOff = computed(() => props.ex.metric === 'reps')
const perSide = computed(() => {
  const own = props.ex.sets
  if (own.length) return own[own.length - 1]!.per_side
  return prev.value.some((s) => s.per_side)
})

/** what is not written yet outlives this component: it is there after a look at the exercise's history */
const draft = draftOf(rowKey(props.ex))
/** what was typed over a not-logged row (by its index among last time's sets) */
const typed = draft.typed

/** rows added with "+ Serija" while last time's rows still wait (logged with the check) */
const extra = toRef(draft, 'extra')
/** last time's rows still waiting (or the one empty row of a movement never done) */
function baseDrafts(): number {
  const n = props.ex.sets.length
  return n === 0 && prev.value.length === 0 ? 1 : Math.max(0, prev.value.length - n)
}
const draftCount = computed(() => baseDrafts() + extra.value)

/** The row a not-logged row repeats: last time's set at its place, else the row above it. */
function templateOf(i: number): SetInput | null {
  const p = prev.value[i]
  if (p) return { reps: p.reps, weight_kg: p.weight_kg, seconds: p.seconds, distance_m: p.distance_m, per_side: p.per_side, kind: p.kind }
  if (i <= 0) return null
  const above = i - 1 < props.ex.sets.length ? props.ex.sets[i - 1] : draftValues(i - 1)
  if (!above) return null
  const { reps, weight_kg, seconds, distance_m, per_side, kind } = above
  return { reps, weight_kg, seconds, distance_m, per_side, kind: kind === 'warmup' ? 'normal' : kind }
}

/** The values a not-logged row would be logged with: what was typed, else what it repeats. */
function draftValues(i: number): SetInput {
  const p = templateOf(i)
  const tv = typed[i] ?? {}
  const kg = 'kg' in tv ? (tv.kg ?? null) : kgOff.value ? null : (p?.weight_kg ?? null)
  const amount = 'reps' in tv ? (tv.reps ?? null) : p ? amountOf({ reps: p.reps ?? null, seconds: p.seconds ?? null, distance_m: p.distance_m ?? null }, props.ex.metric) : null
  const values: SetInput = { kind: p?.kind ?? 'normal', per_side: p?.per_side ?? perSide.value, weight_kg: kg, reps: null, seconds: null, distance_m: null }
  values[field.value] = amount
  return values
}

const rows = computed<SetRow[]>(() => {
  let ordinal = 0
  const out: SetRow[] = props.ex.sets.map((s, i) => {
    if (s.kind !== 'warmup') ordinal++
    const p = prev.value[i]
    return {
      key: rowKey(s),
      n: words.setMark(s.kind, ordinal),
      prev: p ? words.prevText(p, props.ex.metric) : null,
      kg: s.weight_kg,
      reps: amountOf(s, props.ex.metric),
      state: s.kind === 'warmup' ? 'warmup' : 'done',
      done: true,
      numberLabel: t('strength.logger.setSheetOf', { n: words.setMark(s.kind, ordinal) }),
      checkLabel: t('strength.logger.unlog', { n: words.setMark(s.kind, ordinal) }),
      kgText: s.weight_kg === null ? (s.reps !== null && s.seconds === null && s.distance_m === null ? t('ui.sets.bodyweightShort') : null) : undefined,
      repsText: repsText(s),
    }
  })
  const start = props.ex.sets.length
  for (let k = 0; k < draftCount.value; k++) {
    const i = start + k
    const p = prev.value[i]
    const tpl = templateOf(i)
    const kind = tpl?.kind ?? 'normal'
    const mark = words.setMark(kind, kind === 'warmup' ? 0 : ++ordinal)
    const amount = tpl ? amountOf({ reps: tpl.reps ?? null, seconds: tpl.seconds ?? null, distance_m: tpl.distance_m ?? null }, props.ex.metric) : null
    out.push({
      key: `draft:${i}`,
      n: mark,
      prev: p ? words.prevText(p, props.ex.metric) : null,
      kg: typed[i] && 'kg' in typed[i]! ? (typed[i]!.kg ?? null) : null,
      reps: typed[i] && 'reps' in typed[i]! ? (typed[i]!.reps ?? null) : null,
      kgPlaceholder: tpl?.weight_kg !== null && tpl?.weight_kg !== undefined ? liftKg(tpl.weight_kg) : undefined,
      repsPlaceholder: amount !== null ? num(amount, Number.isInteger(amount) ? 0 : 1) : undefined,
      state: kind === 'warmup' ? 'warmup' : k === 0 ? 'active' : undefined,
      done: false,
      numberLabel: t('strength.logger.setSheetOf', { n: mark }),
      checkLabel: t('strength.logger.log', { n: mark }),
    })
  }
  return out
})

/** detail: the fourth column as text ("8/8", "60 s", "40 m") */
function repsText(s: StrengthSet): string | null {
  const v = amountOf(s, props.ex.metric)
  if (v === null) return null
  if (field.value === 'reps') return s.per_side ? `${num(v)}/${num(v)}` : num(v)
  return num(v, Number.isInteger(v) ? 0 : 1)
}

const columns = computed(() => ({
  n: t('ui.sets.n'),
  prev: t('ui.sets.prev'),
  kg: t('strength.units.kg'),
  reps: t(`strength.logger.col.${field.value}`),
}))

const title = computed(() => liftName(props.ex))
const note = computed(() => {
  const parts: string[] = []
  const alt = liftAlt(props.ex)
  if (alt) parts.push(alt)
  const d = props.ex.previous?.local_date
  parts.push(d ? t('strength.logger.lastTime', { date: liftDate(d) }) : t('strength.logger.firstTime'))
  return parts.join(' · ') + (props.ex.note ? ' · ' : '')
})
const restAfter = computed(() => {
  const last = props.ex.sets[props.ex.sets.length - 1]
  return last ? rowKey(last) : undefined
})

function setOf(key: SetRow['key']): StrengthSet | undefined {
  return props.ex.sets.find((s) => rowKey(s) === key)
}
function draftIndex(key: SetRow['key']): number | null {
  return typeof key === 'string' && key.startsWith('draft:') ? Number(key.slice(6)) : null
}

function onUpdate(key: SetRow['key'], f: 'kg' | 'reps', value: number | null): void {
  const d = draftIndex(key)
  if (d !== null) {
    typed[d] = { ...(typed[d] ?? {}), [f]: value }
    return
  }
  const set = setOf(key)
  if (!set) return
  const patch: SetPatch = {}
  if (f === 'kg') patch.weight_kg = value
  else patch[field.value] = value
  void props.editor.patchSet(set, patch)
}

/** Log a not-logged row; false when it has nothing to log yet (then its input takes the focus). */
function logDraft(i: number): boolean {
  const values = draftValues(i)
  if (values.weight_kg === null && values[field.value] === null) {
    void nextTick(() => sets.value?.focus(`draft:${i}`, kgOff.value ? 'reps' : 'kg'))
    return false
  }
  props.editor.logSet(props.ex, { ...values, position: props.ex.sets.length })
  settle(i)
  emit('logged')
  return true
}

/**
 * A row was logged (it joins the logged ones, at the end of them): one row fewer waits - last
 * time's when some were waiting, else one added with "+ Serija" - and what was typed in the rows
 * above it moves down with them.
 */
function settle(i: number): void {
  if (baseDrafts() === 0 && extra.value > 0) extra.value--
  const n = props.ex.sets.length
  const next: Record<number, { kg?: number | null; reps?: number | null }> = {}
  for (const [k, v] of Object.entries(typed)) {
    const at = Number(k)
    if (at !== i) next[at >= n && at < i ? at + 1 : at] = v
  }
  for (const k of Object.keys(typed)) delete typed[Number(k)]
  Object.assign(typed, next)
}

function onToggle(key: SetRow['key']): void {
  const d = draftIndex(key)
  if (d !== null) {
    logDraft(d)
    return
  }
  const set = setOf(key)
  if (set) props.editor.removeSet(props.ex, set)
}

/** Enter in a not-logged row logs it and moves to the next one (the keyboard's way). */
function onEnter(key: SetRow['key']): void {
  const d = draftIndex(key)
  if (d === null) return
  if (logDraft(d)) void nextTick(() => sets.value?.focus(`draft:${d + 1}`, kgOff.value ? 'reps' : 'kg'))
}

function onNumber(key: SetRow['key']): void {
  const d = draftIndex(key)
  if (d !== null) emit('set', { draft: d, values: draftValues(d) })
  else {
    const set = setOf(key)
    if (set) emit('set', { set })
  }
}

/**
 * "+ Serija": the row above again. With nothing waiting it is logged at once (one tap per
 * repeated set); while last time's rows still wait, it adds one more row under them, logged with
 * its check like the others.
 */
function addSet(): void {
  const last = props.ex.sets[props.ex.sets.length - 1]
  if (draftCount.value === 0 && last) {
    const { reps, weight_kg, seconds, distance_m, per_side, kind } = last
    props.editor.logSet(props.ex, { reps, weight_kg, seconds, distance_m, per_side, kind: kind === 'warmup' ? 'normal' : kind })
    emit('logged')
    return
  }
  // rows are waiting: one more under them (an empty movement's first row is logged by its check)
  if (last || prev.value.length) extra.value++
  else logDraft(0)
}

/** Log a not-logged row with values from the set sheet. */
function logFromSheet(i: number, values: SetInput): void {
  props.editor.logSet(props.ex, { ...values, position: props.ex.sets.length })
  settle(i)
  emit('logged')
}
defineExpose({ logFromSheet })
</script>

<template>
  <MpCard v-if="editable" as="article">
    <MpSets
      ref="sets"
      :name="title"
      :note="note"
      :note-mono="ex.note ? quote(ex.note) : undefined"
      :rows="rows"
      :columns="columns"
      :icon="metricIcon(ex.metric)"
      :kg-disabled="kgOff"
      :amount-mode="field === 'distance_m' ? 'decimal' : 'numeric'"
      :rest="rest ?? undefined"
      :rest-after="restAfter"
      :options-label="t('strength.logger.optionsOf', { name: title })"
      numbers
      @update="onUpdate"
      @toggle="onToggle"
      @enter="onEnter"
      @number="onNumber"
      @options="emit('options')"
    >
      <template v-if="perSide" #head-end><MpBadge tone="strength" size="sm">{{ t('strength.logger.perSideBadge') }}</MpBadge></template>
      <template #add>
        <MpButton variant="secondary" icon="bold-plus" @click="addSet">{{ t('strength.logger.addSet') }}</MpButton>
      </template>
    </MpSets>
  </MpCard>
  <MpCard v-else as="article">
    <MpSets :name="title" :note="note" :note-mono="ex.note ? quote(ex.note) : undefined" :rows="rows.filter((r) => r.done)" :columns="columns" :icon="metricIcon(ex.metric)" detail>
      <template v-if="perSide" #head-end><MpBadge tone="strength" size="sm">{{ t('strength.logger.perSideBadge') }}</MpBadge></template>
    </MpSets>
  </MpCard>
</template>
