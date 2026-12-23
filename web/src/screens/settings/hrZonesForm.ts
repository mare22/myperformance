import { computed, reactive, ref, watch, type ComputedRef } from 'vue'
import { useI18n } from 'vue-i18n'
import { useQueryClient } from '@tanstack/vue-query'
import { toApiError } from '../../api/errors'
import {
  profileKeys,
  staleCurrent,
  usePutAnchorsMutation,
  usePutZonesMutation,
  type AnchorsPatch,
  type HrZonePut,
  type Range,
  type TrainingProfilePayload,
  type ZoneWriteMode,
} from '../../api/profile'
import { num } from '../../lib/format'
import { barShares, beats, endErrors, endsOf, sameBounds, within, zonesFromEnds, zonesFromMax, type HrBounds } from '../../lib/hrZones'
import { toast } from '../../lib/toast'
import { errorText } from './profileForm'

/** The heart rates saved beside the maximum by the same button (the card's "Još opcija"). */
export type MoreHeartRate = 'resting_hr' | 'lthr'
const MORE: MoreHeartRate[] = ['resting_hr', 'lthr']

/** What a profile puts in the form before the athlete touches anything. */
interface Loaded {
  max: string
  manual: boolean
  ends: string[] | null
  more: Record<MoreHeartRate, string>
}

const text = (value: number | null): string => (value === null ? '' : String(value))

/**
 * The form of "Puls i zone": the maximum heart rate and the five zones that follow it, or the
 * zones typed by hand. The Settings card and the first-run step both use it with HrZonesFields,
 * each with its own button.
 *
 *  - `max` is filled from the profile. With none on file, no zone set either and an estimate from
 *    the age, it starts on the estimate (`estimated` while it still shows it): a number to accept
 *    or replace, written only by a save.
 *  - `manual` off: the zones are what the API's shares of `max` give, recomputed as it is typed.
 *    On: the athlete types the last beat of every zone but the top one (`ends`), and the next
 *    zone starts a beat above. It starts on when the set on file is not what the maximum on file
 *    gives. Turning it off shows the computed zones again and keeps what was typed for the next
 *    time it is turned on; the switch itself saves nothing.
 *  - A save writes the changed anchors (PUT /profile/anchors with the profile's `updated_at`) and
 *    then the zone set (PUT /profile/zones/hr) when its bounds differ from the set in force, and
 *    says so in one toast. `needsMode`: a set in force that is not today's would change, so the
 *    save is either a new set from today (`mode` "new") or a correction of that one ("replace").
 *
 * A field the athlete has not touched follows the profile when it changes under the form (a save
 * of another card, a 409 that brought newer values); a touched one keeps what was typed.
 * `more`: also edit the resting and the threshold heart rate, saved by the same `save`.
 */
export function useHrZonesForm(profile: ComputedRef<TrainingProfilePayload>, options: { more?: boolean } = {}) {
  const { t, te } = useI18n()
  const qc = useQueryClient()
  const putAnchors = usePutAnchorsMutation()
  const putZones = usePutZonesMutation()
  const moreFields = options.more ? MORE : []

  const max = ref('')
  const manual = ref(false)
  /** the last beat of every zone but the top one, as typed; null until the switch was first turned on */
  const ends = ref<string[] | null>(null)
  /** the ends are the athlete's own numbers (typed, or a set on file that is not the computed one), not a copy of the computed zones */
  let own = false
  const mode = ref<ZoneWriteMode>('new')
  const more = reactive<Record<MoreHeartRate, string>>({ resting_hr: '', lthr: '' })
  /** what the server said about a field, until that field is typed in again */
  const refused = reactive<Record<string, string | undefined>>({})
  const failure = ref<'stale' | 'failed' | 'invalid' | null>(null)
  const saving = ref(false)
  /** a save was refused for a field: from then on a field left empty is marked too, not only a wrong one */
  const attempted = ref(false)

  const anchors = computed(() => profile.value.anchors)
  const sets = computed(() => profile.value.zones.hr)
  const limits = computed(() => profile.value.limits)
  const onFile = computed(() => sets.value.zones)

  function initial(p: TrainingProfilePayload): Loaded {
    const set = p.zones.hr.zones
    const fromMax = p.anchors.max_hr === null ? null : zonesFromMax(p.anchors.max_hr, p.zones.hr.scheme.shares)
    const typed = set.length > 0 && !(fromMax && sameBounds(set, fromMax))
    return {
      max: p.anchors.max_hr !== null ? String(p.anchors.max_hr) : set.length === 0 && p.max_hr_estimate ? String(p.max_hr_estimate.bpm) : '',
      manual: typed,
      ends: typed ? endsOf(set) : null,
      more: { resting_hr: text(p.anchors.resting_hr), lthr: text(p.anchors.lthr) },
    }
  }

  let loaded: Loaded | null = null
  watch(
    profile,
    (p) => {
      const next = initial(p)
      if (loaded === null || max.value.trim() === loaded.max) max.value = next.max
      for (const field of MORE) if (loaded === null || more[field].trim() === loaded.more[field]) more[field] = next.more[field]
      const untouched = loaded !== null && manual.value === loaded.manual && (ends.value ?? []).join() === (loaded.ends ?? []).join()
      if (loaded === null || untouched) {
        manual.value = next.manual
        ends.value = next.ends
        own = next.manual
      }
      loaded = next
    },
    { immediate: true },
  )
  watch(max, () => (refused.max_hr = undefined))
  watch(more, () => {
    for (const field of MORE) refused[field] = undefined
  })
  watch([ends, manual], () => (refused.zones = undefined), { deep: true })

  // ------------------------------------------------------------------ the maximum
  const maxValue = computed(() => beats(max.value))
  const maxOk = computed(() => within(maxValue.value, limits.value.max_hr))
  /** typed, and not a number the profile takes; with the switch on the field is closed, so such a number is left out of the save, not held against it */
  const maxWrong = computed(() => maxValue.value !== null && !maxOk.value)
  const maxChanged = computed(() => !(manual.value && maxWrong.value) && maxValue.value !== anchors.value.max_hr)
  /** the field still shows the estimate from the age, which nobody has saved */
  const estimated = computed(() => {
    const estimate = profile.value.max_hr_estimate
    return !manual.value && anchors.value.max_hr === null && estimate !== null && maxValue.value === estimate.bpm
  })
  /** the zones the number in the field gives; null while it is missing or outside the limits */
  const computedZones = computed(() => (maxOk.value ? zonesFromMax(maxValue.value as number, sets.value.scheme.shares) : null))

  // ------------------------------------------------------------------ zones typed by hand
  /** where the lowest zone starts: as on file, 0 for a set that is new */
  const floor = computed(() => onFile.value[0]?.lo ?? 0)
  const blank = computed(() => (ends.value ?? []).every((end) => end.trim() === ''))
  /** nothing on file and nothing typed yet: the switch alone asks for nothing */
  const nothingTyped = computed(() => onFile.value.length === 0 && blank.value)
  const endRange = computed<Range>(() => [Math.max(floor.value, limits.value.zone_bpm[0]), limits.value.zone_bpm[1] - 1])
  const endProblems = computed(() => (manual.value && ends.value && !nothingTyped.value ? endErrors(ends.value, floor.value, limits.value.zone_bpm) : []))
  const typedZones = computed(() => (manual.value && ends.value && !nothingTyped.value && endProblems.value.every((e) => e === null) ? zonesFromEnds(ends.value, floor.value) : null))

  const count = computed(() => (manual.value && ends.value ? ends.value.length + 1 : sets.value.scheme.shares.length + 1))
  /** the zones on screen, by index; null while they cannot be told (no usable maximum, or an end that cannot be read) */
  const zones = computed<HrBounds[] | null>(() => (manual.value ? typedZones.value : computedZones.value))
  /** the widths of the bar above the list, as shares of it */
  const bar = computed(() => barShares(zones.value, maxOk.value ? maxValue.value : null, count.value))
  const zonesChanged = computed(() => {
    if (manual.value) return !nothingTyped.value && !(typedZones.value && sameBounds(typedZones.value, onFile.value))
    return computedZones.value !== null && !sameBounds(computedZones.value, onFile.value)
  })

  function setManual(on: boolean): void {
    if (on === manual.value) return
    if (on) {
      // what was typed before comes back; otherwise the fields start from the zones on screen
      if (!own) {
        const from = computedZones.value ?? (onFile.value.length ? onFile.value : null)
        ends.value = from ? endsOf(from) : Array.from({ length: sets.value.scheme.shares.length }, () => '')
      }
    } else if (max.value.trim() === '' && anchors.value.max_hr === null && profile.value.max_hr_estimate) {
      // nothing to compute from: start from the estimate, as an account without zones does
      max.value = String(profile.value.max_hr_estimate.bpm)
    }
    manual.value = on
  }
  function setEnd(i: number, value: string): void {
    if (!ends.value) return
    ends.value = ends.value.map((end, at) => (at === i ? value : end))
    own = true
  }

  // ------------------------------------------------------------------ the other heart rates
  const moreValue = (field: MoreHeartRate) => beats(more[field])
  const moreChanged = computed(() => moreFields.filter((field) => moreValue(field) !== anchors.value[field]))
  function between(range: Range): string {
    return t('profileSettings.heart.errors.between', { min: num(range[0]), max: num(range[1]) })
  }

  // ------------------------------------------------------------------ errors
  /** which of the typed ends is marked as wrong, by index: a field still empty is only waiting, until a save was tried */
  const endInvalid = computed(() => endProblems.value.map((e) => e !== null && (e !== 'empty' || attempted.value)))
  const errors = computed(() => {
    const out: { max?: string; zones?: string; resting_hr?: string; lthr?: string } = {}
    if (refused.max_hr) out.max = refused.max_hr
    else if (maxWrong.value && !manual.value) out.max = between(limits.value.max_hr)
    for (const field of moreFields) {
      const value = moreValue(field)
      if (refused[field]) out[field] = refused[field]
      else if (value !== null && !within(value, limits.value[field])) out[field] = between(limits.value[field])
    }
    if (refused.zones) out.zones = refused.zones
    else if (endInvalid.value.some((bad, i) => bad && endProblems.value[i] !== 'order')) out.zones = t('profileSettings.heart.errors.ends', { min: num(endRange.value[0]), max: num(endRange.value[1]) })
    else if (endProblems.value.includes('order')) out.zones = t('profileSettings.heart.errors.order')
    return out
  })

  const dirty = computed(() => maxChanged.value || moreChanged.value.length > 0 || zonesChanged.value)
  const valid = computed(() => {
    if (maxWrong.value && !manual.value) return false
    if (moreFields.some((field) => moreValue(field) !== null && !within(moreValue(field), limits.value[field]))) return false
    return endProblems.value.every((e) => e === null)
  })
  /** the bounds of a set that is in force and not today's would change: the save says whether from today or as a correction */
  const needsMode = computed(() => sets.value.valid_from !== null && sets.value.valid_from !== profile.value.today && zonesChanged.value && zones.value !== null)

  /**
   * The name and the label a zone keeps from the set on file; null where there is none. They
   * belong to that set's zones: a list with another number of zones (five computed ones over
   * four typed by hand) starts without them.
   */
  function onFileText(i: number): { name: string | null; label: string | null } {
    const zone = onFile.value.length === count.value ? onFile.value[i] : undefined
    return { name: zone?.name ?? null, label: zone?.label ?? null }
  }

  /**
   * Save what changed. True when it is saved or there was nothing to save; false when a field is
   * wrong or the server refused, with the error on the field and `failure` saying which kind.
   */
  async function save(): Promise<boolean> {
    if (saving.value) return false
    if (!dirty.value) return true
    failure.value = null
    if (!valid.value) {
      attempted.value = true
      failure.value = 'invalid'
      return false
    }
    attempted.value = false
    const patch: AnchorsPatch = {}
    if (maxChanged.value) patch.max_hr = maxValue.value
    for (const field of moreChanged.value) patch[field] = moreValue(field)
    // the names and labels on file stay with their zones
    const set: HrZonePut[] | null =
      zonesChanged.value && zones.value
        ? zones.value.map((zone, i) => {
            const { name, label } = onFileText(i)
            return { ...(name ? { name } : {}), label, lo: zone.lo, hi: zone.hi }
          })
        : null
    const how = mode.value

    saving.value = true
    // both writes mark the same activities for a new derive: the larger count is how many there are
    let marked = 0
    let queued = false
    let saved: TrainingProfilePayload | null = null
    const written = (answer: TrainingProfilePayload): TrainingProfilePayload => {
      saved = answer
      marked = Math.max(marked, answer.rederive?.activities ?? 0)
      queued ||= answer.rederive?.queued ?? false
      return answer
    }
    try {
      // a field that was saved now shows what is on file ("0186" typed, "186" stored), so nothing reads as changed
      if (Object.keys(patch).length > 0) {
        const answer = written(await putAnchors.mutateAsync({ ...patch, updated_at: anchors.value.updated_at }))
        if ('max_hr' in patch) max.value = text(answer.anchors.max_hr)
        for (const field of moreFields) if (field in patch) more[field] = text(answer.anchors[field])
      }
      if (set) {
        const answer = written(await putZones.mutateAsync({ kind: 'hr', mode: how, zones: set }))
        if (manual.value) ends.value = endsOf(answer.zones.hr.zones)
      }
      mode.value = 'new'
      if (saved) {
        toast({
          title: t('profileSettings.saved'),
          text: marked > 0 ? (queued ? t('profileSettings.rederive', { n: num(marked) }, marked) : t('profileSettings.rederiveLater')) : undefined,
          tone: 'ok',
        })
      }
      return true
    } catch (error) {
      const current = staleCurrent<TrainingProfilePayload>(error)
      const api = toApiError(error)
      if (current) {
        qc.setQueryData(profileKeys.training(), current)
        failure.value = 'stale'
      } else if (api.status === 422) {
        for (const field of ['max_hr', ...moreFields] as const) {
          const code = api.fields[field]?.[0]
          if (code) refused[field] = errorText(t, te, code, limits.value[field])
        }
        if (Object.keys(api.fields).some((key) => key.startsWith('zones'))) refused.zones = t('profileSettings.errors.other')
        failure.value = 'invalid'
      } else {
        failure.value = 'failed'
      }
      return false
    } finally {
      saving.value = false
    }
  }

  return {
    profile,
    max,
    estimated,
    manual: computed({ get: () => manual.value, set: setManual }),
    ends: computed(() => ends.value ?? []),
    setEnd,
    endInvalid,
    count,
    zones,
    bar,
    onFileText,
    more,
    mode,
    needsMode,
    errors,
    failure,
    dirty,
    valid,
    saving,
    save,
  }
}

export type HrZonesForm = ReturnType<typeof useHrZonesForm>
