import { computed, reactive, ref, toValue, watch, type MaybeRefOrGetter } from 'vue'
import { useQueryClient } from '@tanstack/vue-query'
import {
  useCheckinQuery,
  usePutCheckinMutation,
  wellnessKeys,
  type CheckinDayPayload,
  type LikertKey,
  type WellnessField,
  type WellnessFlag,
} from '../../../api/wellness'
import { hoursMinutes, num } from '../../../lib/format'
import { OutboxRejected, type OutboxEntry } from '../../../lib/outbox'
import { outbox, useOutbox } from '../../../lib/useOutbox'
import type { CarriedCheckin } from '../carry'
import { applyChanges, changesFrom, clone, EMPTY, NUMBER_KEYS, type Draft, type NumberKey } from './draft'

export type { NumberKey }

/**
 * The morning form as one piece of state with two homes: `/checkin` (the whole form) and the Za
 * upis sheet's check-in card (sleep and the five scales). Everything it draws comes from the
 * registry on `GET /wellness/checkin`. The rules it keeps:
 *
 * - **Seeded once per day.** What is on file (and whatever this device still has waiting in the
 *   outbox for that day, drawn over it) fills the form when it opens; a later answer re-seeds it
 *   only while nothing here differs from the last seed or save. A refetch never overwrites a
 *   field being edited.
 * - **Answers can be carried in.** `carried` (../carry.ts: what a card had unsaved when it led here)
 *   is laid over the first seed of its own date, as unsaved edits.
 * - **Text stays text while typed.** Sleep, resting HR, HRV and weight keep what was typed ("7h20",
 *   "73,4") and the server reads it on save (its sleep parser, the decimal comma); a value from
 *   the server is formatted once, when it seeds.
 * - **A save sends only what changed** (field by field, null clears; a flag turned off is cleared
 *   on its own) with the version it was made against, through the outbox: offline it is kept and
 *   sent later, and the form says so. A 422 names the field; a 409 (another device wrote this day
 *   meanwhile) keeps the edits and asks for one more Save against the new version.
 */

export type SaveOutcome = 'sent' | 'queued' | 'nothing' | 'refused' | 'conflict' | 'failed'

const NUMBER_DIGITS: Record<NumberKey, number> = { resting_hr: 0, hrv_rmssd_ms: 1, weight_kg: 1 }

/** A stored number as the form shows it: the user's decimal separator, no grouping, trailing zeros dropped. */
function numText(value: number | null | undefined, digits: number): string {
  if (value === null || value === undefined) return ''
  const d = Number.isInteger(value) ? 0 : digits
  return num(value, d).replace(/\s/g, '')
}

/** The form's copy of a day: the server's answer, then this device's waiting writes for that day over it. */
function seedFrom(payload: CheckinDayPayload, waiting: OutboxEntry[]): Draft {
  const r = payload.record
  const draft = clone(EMPTY)
  for (const f of payload.registry.fields) {
    if (f.type === 'likert') draft.likert[f.key as LikertKey] = (r?.[f.key as LikertKey] as number | null | undefined) ?? null
  }
  draft.sleep = r?.sleep_s ? hoursMinutes(r.sleep_s) : ''
  for (const k of NUMBER_KEYS) draft[k] = numText(r?.[k], NUMBER_DIGITS[k])
  for (const [k, v] of Object.entries(r?.flags ?? {})) if (v) draft.flags[k as WellnessFlag] = true
  draft.note = r?.note ?? ''

  const url = `/wellness/checkin/${payload.date}`
  for (const e of waiting) {
    if (e.state !== 'pending' || e.method !== 'PUT' || e.url !== url) continue
    applyChanges(draft, e.body ?? {}, hoursMinutes)
  }
  return draft
}

/** Field keys of a 422 mapped onto the form's own (`sleep_s` is typed as `sleep`, a flag as `flags`). */
function formKey(field: string): string {
  if (field === 'sleep_s') return 'sleep'
  if (field.startsWith('flags.')) return 'flags'
  return field
}

export function useCheckinForm(date: MaybeRefOrGetter<string | null>, carried: CarriedCheckin | null = null) {
  const qc = useQueryClient()
  const box = useOutbox()
  const query = useCheckinQuery(date)
  const put = usePutCheckinMutation()
  const payload = computed(() => query.data.value ?? null)
  const registry = computed(() => payload.value?.registry ?? null)
  const day = computed(() => payload.value?.date ?? toValue(date) ?? null)

  const draft = reactive<Draft>(clone(EMPTY))
  const base = ref<Draft>(clone(EMPTY))
  const seeded = ref<CheckinDayPayload | null>(null)

  const changes = computed(() => changesFrom(base.value, draft))
  const dirty = computed(() => Object.keys(changes.value).length > 0)

  function seed(p: CheckinDayPayload): void {
    const next = seedFrom(p, box.entries())
    Object.assign(draft, clone(next))
    base.value = clone(next)
    seeded.value = p
    // over the draft but not the base: they count as unsaved. Another date's payload (a cached
    // yesterday) leaves them waiting for their own.
    if (carried?.date === p.date) {
      applyChanges(draft, { ...carried.patch }, hoursMinutes)
      carried = null
    }
  }

  watch(
    payload,
    (p) => {
      if (!p || seeded.value === p) return
      // another day: always; the same day: only while nothing here is unsaved
      if (seeded.value?.date === p.date && dirty.value) return
      seed(p)
    },
    { immediate: true },
  )

  /** The scales the morning asks (active, in the composite), in the registry's order. */
  const scales = computed<WellnessField[]>(() => (registry.value?.fields ?? []).filter((f) => f.type === 'likert' && f.active && f.in_composite))
  const answered = computed(() => scales.value.filter((f) => (draft.likert[f.key as LikertKey] ?? null) !== null).length)

  const saving = ref(false)
  const outcome = ref<SaveOutcome | null>(null)
  const savedAt = ref<number | null>(null)
  /** field -> the API's validation code */
  const errors = ref<Record<string, string>>({})

  async function submit(): Promise<SaveOutcome> {
    const d = day.value
    errors.value = {}
    if (!d || saving.value) return 'nothing'
    const body = changes.value
    if (!Object.keys(body).length) {
      outcome.value = 'nothing'
      return 'nothing'
    }
    const sent = clone(draft)
    const version = payload.value?.version ?? null
    saving.value = true
    try {
      const r = await put.mutateAsync({ date: d, patch: { ...body, ...(version ? { version } : {}) } })
      base.value = sent
      // the answer on hand predates this write: a later one (the write's own, a refetch) reseeds
      seeded.value = r.status === 'sent' ? (qc.getQueryData<CheckinDayPayload>(wellnessKeys.checkin(d)) ?? seeded.value) : seeded.value
      outcome.value = r.status
      savedAt.value = Date.now()
      return r.status
    } catch (error) {
      if (error instanceof OutboxRejected) {
        void outbox().discard(error.entry.id)
        if (error.error.status === 409) {
          // another device wrote this day: keep what is typed here, take the new version, save again
          outcome.value = 'conflict'
          await query.refetch()
          return 'conflict'
        }
        const data = error.error.data as { errors?: Record<string, string[]> } | undefined
        const fields: Record<string, string> = {}
        for (const [field, codes] of Object.entries(data?.errors ?? {})) if (codes[0]) fields[formKey(field)] = codes[0]
        errors.value = fields
        outcome.value = 'refused'
        return 'refused'
      }
      outcome.value = 'failed'
      return 'failed'
    } finally {
      saving.value = false
    }
  }

  function setScale(key: LikertKey, value: number | null): void {
    draft.likert[key] = value
    if (errors.value[key]) errors.value = Object.fromEntries(Object.entries(errors.value).filter(([k]) => k !== key))
  }

  function setText(key: 'sleep' | NumberKey, value: string): void {
    draft[key] = value
    if (errors.value[key]) errors.value = Object.fromEntries(Object.entries(errors.value).filter(([k]) => k !== key))
  }

  function toggleFlag(flag: WellnessFlag): void {
    if (draft.flags[flag]) delete draft.flags[flag]
    else draft.flags[flag] = true
  }

  return {
    query,
    payload,
    registry,
    day,
    draft,
    dirty,
    changes,
    scales,
    answered,
    saving,
    outcome,
    savedAt,
    errors,
    submit,
    setScale,
    setText,
    toggleFlag,
    /** fields a device supplied, not the athlete */
    measured: computed(() => payload.value?.record?.measured ?? []),
  }
}

export type CheckinForm = ReturnType<typeof useCheckinForm>
