import { ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { toApiError } from '../../api/errors'
import { useStartStravaConnect } from '../../api/strava'
import { onPageRestored } from '../../lib/pageRestored'
import { stravaError } from './strava'

/**
 * Connecting leaves the app for Strava's page and comes back to /settings/strava/callback as a
 * fresh page load, so where the trip started is kept in this tab's session storage: the callback
 * screen then returns there. Only the first-run setup asks to be returned to; a connection
 * started from Podešavanja clears the mark and the callback leaves for Podešavanja -> Strava.
 */
export type StravaReturn = 'onboarding'
const RETURN_KEY = 'mp.strava.return'

export function stravaReturn(): StravaReturn | null {
  try {
    return sessionStorage.getItem(RETURN_KEY) === 'onboarding' ? 'onboarding' : null
  } catch {
    return null
  }
}

export function setStravaReturn(to: StravaReturn | null): void {
  try {
    if (to) sessionStorage.setItem(RETURN_KEY, to)
    else sessionStorage.removeItem(RETURN_KEY)
  } catch {
    // blocked storage: the callback then leaves for Podešavanja -> Strava
  }
}

/**
 * The first step of connecting Strava, in Podešavanja -> Strava and in the first-run setup:
 * ask the server for Strava's authorize URL and send the browser there. `replace` says the
 * athlete agreed to switch from Garmin; `returnTo` where the callback goes when Strava sends
 * the browser back. A refusal is left in `error`, in words, with the server's `code`.
 */
export function useStravaConnect(returnTo: StravaReturn | null = null) {
  const { t, te } = useI18n()
  const start = useStartStravaConnect()
  const error = ref('')
  const code = ref<string | null>(null)
  /** the browser is on its way to Strava: the button stays busy until the page is gone */
  const leaving = ref(false)
  // Back on Strava's page may bring this one back as it was left, with the button still busy
  onPageRestored(() => (leaving.value = false))

  /** False when the server refused (the reason is in `error`); otherwise the page is leaving. */
  async function connect(replace = false): Promise<boolean> {
    error.value = ''
    code.value = null
    try {
      const url = await start.mutateAsync(replace)
      setStravaReturn(returnTo)
      leaving.value = true
      window.location.assign(url)
      return true
    } catch (e) {
      error.value = stravaError(e, t, te)
      code.value = toApiError(e).code
      return false
    }
  }

  return { connect, error, code, pending: start.isPending, leaving }
}
