import { computed, reactive, ref, watch, type ComputedRef } from 'vue'
import { useI18n } from 'vue-i18n'
import { useQueryClient } from '@tanstack/vue-query'
import { toApiError } from '../../api/errors'
import { profileKeys, staleCurrent, usePutAnchorsMutation, type AnchorField, type Anchors, type AnchorsPatch, type Range, type TrainingProfilePayload } from '../../api/profile'
import { num, pace, parseDecimal } from '../../lib/format'
import { paceText, parsePace } from '../../lib/zones'
import { toast } from '../../lib/toast'

type Translate = (key: string, values?: Record<string, unknown>) => string

/** How one anchor is typed and read back: a number, a whole number, a pace (m:ss), or a value picked as it is. */
export type FieldKind = 'decimal' | 'integer' | 'pace' | 'choice'

const KINDS: Record<Exclude<AnchorField, 'pace_use_gap'>, FieldKind> = {
  sex: 'choice',
  birthdate: 'choice',
  height_cm: 'decimal',
  weight_kg: 'decimal',
  max_hr: 'integer',
  resting_hr: 'integer',
  lthr: 'integer',
  threshold_pace_s_per_km: 'pace',
}

/** A number as the text of its field: the locale's decimal comma, no more digits than it has (one at most). */
export function numberText(value: number | null | undefined): string {
  if (value === null || value === undefined) return ''
  return num(value, Number.isInteger(value) ? 0 : 1)
}

/** A stored anchor as the text of its field ('' = nothing on file). */
function shown(kind: FieldKind, value: unknown): string {
  if (value === null || value === undefined) return ''
  if (kind === 'pace') return paceText(value as number)
  if (kind === 'choice') return String(value)
  return numberText(value as number)
}

/** What was typed, as the value the API takes: null when empty, NaN when it cannot be read. */
function typed(kind: FieldKind, text: string): string | number | null {
  if (kind === 'choice') return text === '' ? null : text
  if (kind === 'pace') return parsePace(text)
  const value = parseDecimal(text)
  if (value !== null && kind === 'integer' && !Number.isInteger(value)) return Number.NaN
  return value
}

/** The words for a server's error code on a field (`profileSettings.errors.*`), with the range where it has one. */
export function errorText(t: Translate, te: (key: string) => boolean, code: string, range?: Range, isPace = false): string {
  if (code === 'between' && range) {
    return isPace ? t('profileSettings.errors.paceBetween', { min: pace(range[0]), max: pace(range[1]) }) : t('profileSettings.errors.between', { min: num(range[0], Number.isInteger(range[0]) ? 0 : 1), max: num(range[1]) })
  }
  return te(`profileSettings.errors.${code}`) ? t(`profileSettings.errors.${code}`) : t('profileSettings.errors.other')
}

/**
 * One card's part of the anchors (Settings -> Profile and zones): the text of each of its fields,
 * which of them differ from what is on file, their errors, and the save. A save sends only the
 * changed fields with the profile's `updated_at`; when the profile changed elsewhere in between
 * (409) the new values are loaded under the fields that were not touched and the typed ones stay
 * to be saved again. Empty is empty: a cleared field is written as null.
 */
export function useAnchorsForm(profile: ComputedRef<TrainingProfilePayload>, fields: Array<Exclude<AnchorField, 'pace_use_gap'>>, withGap = false) {
  const { t, te } = useI18n()
  const qc = useQueryClient()
  const put = usePutAnchorsMutation()

  const text = reactive<Record<string, string>>({})
  const gap = ref(true)
  const errors = reactive<Record<string, string | undefined>>({})
  const failure = ref<'stale' | 'failed' | 'invalid' | null>(null)

  // what is on file under each field; a field the athlete has not touched follows it
  let loaded: Anchors | null = null
  watch(
    () => profile.value.anchors,
    (anchors) => {
      for (const field of fields) {
        const kind = KINDS[field]
        if (loaded === null || (text[field] ?? '').trim() === shown(kind, loaded[field])) text[field] = shown(kind, anchors[field])
      }
      if (loaded === null || gap.value === loaded.pace_use_gap) gap.value = anchors.pace_use_gap
      loaded = anchors
    },
    { immediate: true },
  )

  const changed = computed(() => fields.filter((field) => (text[field] ?? '').trim() !== shown(KINDS[field], profile.value.anchors[field])))
  const dirty = computed(() => changed.value.length > 0 || (withGap && gap.value !== profile.value.anchors.pace_use_gap))

  function range(field: string): Range | undefined {
    return (profile.value.limits as unknown as Record<string, Range | undefined>)[field]
  }

  /** The errors that can be seen without asking the server: unreadable text, a number out of range. */
  function check(): boolean {
    let ok = true
    for (const field of fields) {
      errors[field] = undefined
      const kind = KINDS[field]
      const value = typed(kind, text[field] ?? '')
      if (typeof value !== 'number') continue
      const r = range(field)
      if (Number.isNaN(value)) errors[field] = t(`profileSettings.errors.${kind === 'pace' ? 'pace' : kind === 'integer' ? 'integer' : 'numeric'}`)
      else if (r && (value < r[0] || value > r[1])) errors[field] = errorText(t, te, 'between', r, kind === 'pace')
      if (errors[field]) ok = false
    }
    return ok
  }

  async function save(): Promise<void> {
    if (put.isPending.value || !dirty.value) return
    failure.value = null
    if (!check()) {
      failure.value = 'invalid'
      return
    }
    const patch: Record<string, unknown> = { updated_at: profile.value.anchors.updated_at }
    for (const field of changed.value) patch[field] = typed(KINDS[field], text[field] ?? '')
    if (withGap && gap.value !== profile.value.anchors.pace_use_gap) patch.pace_use_gap = gap.value
    try {
      const saved = await put.mutateAsync(patch as AnchorsPatch)
      // the fields now show what is on file ("72.5" typed, "72,5" stored), so nothing reads as changed
      for (const field of fields) text[field] = shown(KINDS[field], saved.anchors[field])
      gap.value = saved.anchors.pace_use_gap
      const n = saved.rederive?.activities ?? 0
      toast({
        title: t('profileSettings.saved'),
        text: n > 0 ? (saved.rederive?.queued ? t('profileSettings.rederive', { n: num(n) }, n) : t('profileSettings.rederiveLater')) : undefined,
        tone: 'ok',
      })
    } catch (error) {
      const current = staleCurrent<TrainingProfilePayload>(error)
      const api = toApiError(error)
      if (current) {
        qc.setQueryData(profileKeys.training(), current)
        failure.value = 'stale'
      } else if (api.status === 422) {
        for (const field of fields) {
          const code = api.fields[field]?.[0]
          if (code) errors[field] = errorText(t, te, code, range(field), KINDS[field] === 'pace')
        }
        failure.value = 'invalid'
      } else {
        failure.value = 'failed'
      }
    }
  }

  return { text, gap, errors, failure, dirty, saving: put.isPending, save }
}
