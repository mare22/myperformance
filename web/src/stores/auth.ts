import { defineStore } from 'pinia'
import { ref } from 'vue'
import * as api from '../api/auth'
import type { ChallengeAnswer, ProfilePatch, User } from '../api/auth'
import { toApiError } from '../api/errors'
import { queryClient } from '../api/queryClient'
import { useLocaleStore } from './locale'

/** Survives a reload during the two-factor step (the pending login lives in the server session). */
const CHALLENGE_KEY = 'mp.auth.challenge'

function readChallenge(): boolean {
  try {
    return sessionStorage.getItem(CHALLENGE_KEY) === '1'
  } catch {
    return false
  }
}

function writeChallenge(pending: boolean): void {
  try {
    if (pending) sessionStorage.setItem(CHALLENGE_KEY, '1')
    else sessionStorage.removeItem(CHALLENGE_KEY)
  } catch {
    // blocked storage: the flag lasts for this page only
  }
}

/**
 * Who is signed in. The server is the truth (session cookie); this keeps the last answer of
 * GET /api/v1/user. `user === null` after loading means signed out.
 */
export const useAuthStore = defineStore('auth', () => {
  const user = ref<User | null>(null)
  const loaded = ref(false)
  const challengePending = ref(readChallenge())
  let loading: Promise<void> | null = null

  function setUser(next: User | null): void {
    user.value = next
    if (next) useLocaleStore().set(next.locale)
  }

  function setChallenge(pending: boolean): void {
    challengePending.value = pending
    writeChallenge(pending)
  }

  /** GET /user. 401 means signed out; any other failure is thrown to the caller. */
  async function refresh(): Promise<User | null> {
    try {
      setUser(await api.fetchUser())
    } catch (error) {
      if (toApiError(error).status !== 401) throw error
      user.value = null
    }
    loaded.value = true
    return user.value
  }

  /** Loads the session once per page; the router guard awaits it before the first screen. */
  function ensureLoaded(): Promise<void> {
    if (loaded.value) return Promise.resolve()
    loading ??= refresh()
      .then(() => undefined)
      .catch(() => {
        // server unreachable: treat as signed out; the login screen says the server is down
        user.value = null
        loaded.value = true
      })
      .finally(() => {
        loading = null
      })
    return loading
  }

  /** 'two_factor' when the password was right and a code is needed next. */
  async function login(email: string, password: string, remember: boolean): Promise<'done' | 'two_factor'> {
    await api.csrfCookie()
    try {
      const { two_factor } = await api.login(email, password, remember)
      if (two_factor) {
        setChallenge(true)
        return 'two_factor'
      }
    } catch (error) {
      // 409: this browser is already signed in (another tab) - just pick that session up
      if (toApiError(error).code !== 'already_authenticated') throw error
    }
    setChallenge(false)
    await refresh()
    return 'done'
  }

  async function completeChallenge(answer: ChallengeAnswer): Promise<void> {
    await api.twoFactorChallenge(answer)
    setChallenge(false)
    await refresh()
  }

  function cancelChallenge(): void {
    setChallenge(false)
  }

  async function logout(): Promise<void> {
    try {
      await api.logout()
    } finally {
      forget()
    }
  }

  /** Drop everything known about the user (after logout, or when the server says 401). */
  function forget(): void {
    user.value = null
    loaded.value = true
    setChallenge(false)
    queryClient.clear()
  }

  async function updateProfile(patch: ProfilePatch): Promise<User> {
    const next = await api.updateUser(patch)
    setUser(next)
    return next
  }

  /** The first-run setup is over: from now on the app opens on Danas. */
  async function completeOnboarding(): Promise<User> {
    const next = await api.completeOnboarding()
    setUser(next)
    return next
  }

  function markTwoFactorEnabled(): void {
    if (user.value) user.value = { ...user.value, two_factor_enabled: true }
  }

  function markTwoFactorDisabled(): void {
    if (user.value) user.value = { ...user.value, two_factor_enabled: false }
  }

  function markPasswordChanged(): void {
    if (user.value) user.value = { ...user.value, password_change_required: false }
  }

  function markPasswordChangeRequired(): void {
    if (user.value) user.value = { ...user.value, password_change_required: true }
  }

  return {
    user,
    loaded,
    challengePending,
    ensureLoaded,
    refresh,
    login,
    completeChallenge,
    cancelChallenge,
    logout,
    forget,
    updateProfile,
    completeOnboarding,
    markTwoFactorEnabled,
    markTwoFactorDisabled,
    markPasswordChanged,
    markPasswordChangeRequired,
  }
})
