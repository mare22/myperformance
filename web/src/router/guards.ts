import type { RouteLocationRaw, Router } from 'vue-router'
import { http } from '../api/http'
import { toApiError } from '../api/errors'
import { useAuthStore } from '../stores/auth'

/**
 * Who may open which screen (route meta `access`):
 *  - 'guest'     login: signed-out only
 *  - 'challenge' the two-factor code after a correct password: signed-out, with a pending login
 *  - 'setup'     turning two-factor on (from Podešavanja): signed in, two-factor off
 *  - 'password'  replacing a temporary password: signed in, password_change_required
 *  - 'user'      (default) everything else: signed in with an own password
 * Signed out -> /login; signed in with a temporary password -> /setup-password. The API enforces
 * the same rules (401, 403 "password_change_required"); this only spares the user a screen that
 * cannot load. Two-factor is the user's choice: nothing sends anyone to its setup.
 * An account that has not been through the first-run setup (`onboarded: false`) is sent to
 * /onboarding from every screen of the app, until the setup is finished or skipped there. The
 * Strava callback stays reachable (the setup connects Strava and Strava answers there), and so
 * do the sign-in steps' own rules below. Only the screen is steered: the API gates nothing on it.
 */
export type Access = 'guest' | 'challenge' | 'setup' | 'password' | 'user'

/** A path inside the app to go back to after login; anything else (other sites, //host) is home. */
export function safeRedirect(value: unknown): string {
  const path = Array.isArray(value) ? value[0] : value
  if (typeof path !== 'string' || !path.startsWith('/') || path.startsWith('//') || path.startsWith('/\\')) {
    return '/'
  }
  return /^\/(login|two-factor|setup-2fa|setup-password)(\/|\?|$)/.test(path) ? '/' : path
}

function withRedirect(name: string, fullPath: string): RouteLocationRaw {
  return fullPath === '/' ? { name } : { name, query: { redirect: fullPath } }
}

export function installAuthGuards(router: Router): void {
  router.beforeEach(async (to) => {
    const auth = useAuthStore()
    await auth.ensureLoaded()

    const access: Access = to.meta.access ?? 'user'
    const user = auth.user

    if (!user) {
      if (access === 'guest') return true
      if (access === 'challenge') return auth.challengePending ? true : { name: 'login', query: to.query }
      return withRedirect('login', to.fullPath)
    }

    if (user.password_change_required) {
      if (access === 'password') return true
      const target = access === 'user' ? to.fullPath : safeRedirect(to.query.redirect)
      return withRedirect('setup-password', target)
    }

    if (access === 'user') {
      // strictly false: an answer without the field never holds anybody in the setup
      const firstRun = user.onboarded === false && to.name !== 'onboarding' && to.name !== 'settings-strava-callback'
      return firstRun ? { name: 'onboarding' } : true
    }
    // the setup is for an account without two-factor; with it on there is nothing to set up
    if (access === 'setup' && !user.two_factor_enabled) return true
    return safeRedirect(to.query.redirect)
  })

  // The session can end under an open screen (expired, signed out elsewhere, a console reset),
  // and a password can become temporary: follow the server.
  http.interceptors.response.use(undefined, (error: unknown) => {
    const { status, code } = toApiError(error)
    const auth = useAuthStore()
    const here = router.currentRoute.value

    if (status === 401 && auth.user) {
      auth.forget()
      void router.replace(withRedirect('login', (here.meta.access ?? 'user') === 'user' ? here.fullPath : '/'))
    } else if (status === 403 && code === 'password_change_required' && auth.user) {
      auth.markPasswordChangeRequired()
      void router.replace(withRedirect('setup-password', here.fullPath))
    }

    return Promise.reject(error)
  })
}
