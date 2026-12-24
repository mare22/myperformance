import { http } from './http'
import type { Locale } from '../i18n'

/**
 * Sanctum SPA auth + Fortify, all JSON under /api/v1 (the CSRF cookie under /sanctum).
 * Login and the two-factor challenge are Fortify's; GET/PATCH /user and POST /user/onboarding
 * are the app's own.
 */

export type WeekStart = 'monday' | 'tuesday' | 'wednesday' | 'thursday' | 'friday' | 'saturday' | 'sunday'

export interface User {
  id: number
  name: string
  email: string
  locale: Locale
  timezone: string
  week_start: WeekStart
  /** Two-factor is on (set up and confirmed): signing in asks for a code after the password. */
  two_factor_enabled: boolean
  /**
   * The password is a temporary one (mp:user-reset-password): it must be replaced first, and
   * until then the API answers 403 "password_change_required".
   */
  password_change_required: boolean
  /**
   * The first-run setup has been finished or skipped. While it is false the app opens on that
   * setup (`/onboarding`) instead of on Danas; the API itself gates nothing on it.
   */
  onboarded: boolean
}

export type ProfilePatch = Partial<Pick<User, 'name' | 'locale' | 'timezone' | 'week_start'>>

export type ChallengeAnswer = { code: string } | { recovery_code: string }

/** Sets the CSRF token cookie that the HTTP client copies into X-XSRF-TOKEN (http.ts). */
export async function csrfCookie(): Promise<void> {
  await http.get('/sanctum/csrf-cookie', { baseURL: '/' })
}

/** `two_factor: true` means the password was right and a code is needed next. */
export async function login(email: string, password: string, remember: boolean): Promise<{ two_factor: boolean }> {
  const { data } = await http.post<{ two_factor: boolean }>('/login', { email, password, remember })
  return data
}

export async function twoFactorChallenge(answer: ChallengeAnswer): Promise<void> {
  await http.post('/two-factor-challenge', answer)
}

export async function logout(): Promise<void> {
  await http.post('/logout')
}

export async function fetchUser(): Promise<User> {
  const { data } = await http.get<{ data: User }>('/user')
  return data.data
}

export async function updateUser(patch: ProfilePatch): Promise<User> {
  const { data } = await http.patch<{ data: User }>('/user', patch)
  return data.data
}

/** The first-run setup is over (finished or skipped); safe to call again. */
export async function completeOnboarding(): Promise<User> {
  const { data } = await http.post<{ data: User }>('/user/onboarding')
  return data.data
}

export async function confirmPassword(password: string): Promise<void> {
  await http.post('/user/confirm-password', { password })
}

export async function updatePassword(body: {
  current_password: string
  password: string
  password_confirmation: string
}): Promise<void> {
  await http.put('/user/password', body)
}

/** Creates the TOTP secret, or keeps the pending one unless `force` (a new QR code). */
export async function enableTwoFactor(force = false): Promise<void> {
  await http.post('/user/two-factor-authentication', force ? { force: true } : {})
}

export async function twoFactorQrCode(): Promise<{ svg: string; url: string }> {
  const { data } = await http.get<{ svg: string; url: string }>('/user/two-factor-qr-code')
  return data
}

export async function twoFactorSecretKey(): Promise<string> {
  const { data } = await http.get<{ secretKey: string }>('/user/two-factor-secret-key')
  return data.secretKey
}

export async function confirmTwoFactor(code: string): Promise<void> {
  await http.post('/user/confirmed-two-factor-authentication', { code })
}

/**
 * Turns two-factor off. The proof goes in the request itself: the current password and a code
 * from the authenticator or an unused recovery code. 422 names the field that was wrong
 * (`password`, `code`, `recovery_code`).
 */
export async function disableTwoFactor(proof: { password: string; code?: string; recovery_code?: string }): Promise<void> {
  await http.delete('/user/two-factor-authentication', { data: proof })
}

export async function recoveryCodes(): Promise<string[]> {
  const { data } = await http.get<string[]>('/user/two-factor-recovery-codes')
  return data
}
