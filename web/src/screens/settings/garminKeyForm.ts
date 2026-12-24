import { computed, ref, type Ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { toApiError } from '../../api/errors'
import { useConnectGarminMutation, useReplaceGarminKeyMutation, type GarminConnectResult, type SourcesStatus } from '../../api/sources'
import { garminError, keyDaysLabel } from './sources'

/** The validity a new key is offered with: the longest Garmin gives. */
const DEFAULT_DAYS = 365

/**
 * The Garmin key as it is pasted, in Podešavanja -> Garmin and in the first-run setup: the key,
 * how long it is valid, and the two ways it is sent. `connect` checks it with Garmin and
 * connects the account (`replace`: the athlete agreed to switch from Strava); `replaceKey` gives
 * the connected account a new one. A refusal is left in `error`, in words, and the typed key
 * stays; an accepted key is cleared, since it is never shown again.
 */
export function useGarminKeyForm(status: Ref<SourcesStatus | undefined>) {
  const { t, te } = useI18n()
  const key = ref('')
  const days = ref(DEFAULT_DAYS)
  const error = ref('')
  /** the server's code for the last refusal (`source_in_use`: another source is live) */
  const code = ref<string | null>(null)
  const connectGarmin = useConnectGarminMutation()
  const replace = useReplaceGarminKeyMutation()

  const dayOptions = computed(() => (status.value?.providers.garmin.key_valid_days ?? [30, 90, 180, DEFAULT_DAYS]).map((d) => ({ value: d, label: keyDaysLabel(d, t) })))
  const saving = computed(() => connectGarmin.isPending.value || replace.isPending.value)

  function reset(): void {
    key.value = ''
    days.value = DEFAULT_DAYS
    error.value = ''
    code.value = null
  }

  /** The key as typed, or null (with the reason in `error`) when there is none. */
  function typed(): string | null {
    error.value = ''
    code.value = null
    const apiKey = key.value.trim()
    if (!apiKey) error.value = t('garminSettings.key.keyMissing')
    return apiKey || null
  }

  function refused(e: unknown): null {
    error.value = garminError(e, t, te)
    code.value = toApiError(e).code
    return null
  }

  /** Connects Garmin with the typed key; null when there is no key or it was refused. */
  async function connect(replaceStrava: boolean): Promise<GarminConnectResult | null> {
    const apiKey = typed()
    if (!apiKey) return null
    try {
      const result = await connectGarmin.mutateAsync({ api_key: apiKey, key_valid_days: days.value, replace: replaceStrava })
      key.value = ''
      return result
    } catch (e) {
      return refused(e)
    }
  }

  /** Gives the connected account the typed key; false when there is no key or it was refused. */
  async function replaceKey(): Promise<boolean> {
    const apiKey = typed()
    if (!apiKey) return false
    try {
      await replace.mutateAsync({ api_key: apiKey, key_valid_days: days.value })
      key.value = ''
      return true
    } catch (e) {
      refused(e)
      return false
    }
  }

  return { key, days, error, code, dayOptions, saving, reset, connect, replaceKey }
}
