/**
 * This browser's notification subscription: Declarative Web Push, and no service worker anywhere
 * in the app (a stale worker survives a rebuild and serves an old bundle).
 * The pushed JSON *is* the notification (`web_push: 8030`), shown by the browser with nothing of
 * ours running. Safari has it (iOS 18.4+, macOS 18.5+). A browser without it could be reached only
 * through a service worker, so it gets no notifications; detection is by feature, never by user
 * agent, so one that gains `window.pushManager` works with no change.
 *
 * Two iOS facts shape this:
 * - `window.pushManager` exists only in a web app added to the Home Screen (iOS 18.4+); in a
 *   Safari tab it is absent, so "not supported" there is mostly "not installed yet".
 * - The permission prompt must come from a real tap. Asked on mount it is suppressed for good.
 */

import { http } from '../http'
import type { PushPayload, PushSupport, SubscribeResult } from './types'

/** The declarative API hangs off `window`; the classic one only off a service worker (not used). */
function manager(): PushManager | null {
  return (window as unknown as { pushManager?: PushManager }).pushManager ?? null
}

function isStandalone(): boolean {
  return (
    window.matchMedia?.('(display-mode: standalone)').matches ||
    (navigator as unknown as { standalone?: boolean }).standalone === true
  )
}

function isAppleTouch(): boolean {
  return /iPhone|iPad|iPod/.test(navigator.userAgent) || (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1)
}

/** What this browser can do right now (no prompt, no request). */
export async function pushSupport(): Promise<PushSupport> {
  const mgr = manager()
  if (typeof Notification === 'undefined' || !mgr) {
    return isAppleTouch() && !isStandalone() ? 'needs-install' : 'unsupported'
  }
  if (Notification.permission === 'denied') return 'denied'
  try {
    if (await mgr.getSubscription()) return 'on'
  } catch {
    /* fall through */
  }
  return 'ready'
}

function keyToBytes(base64url: string): Uint8Array<ArrayBuffer> {
  const padded = base64url.replace(/-/g, '+').replace(/_/g, '/')
  const raw = atob(padded + '='.repeat((4 - (padded.length % 4)) % 4))
  const bytes = new Uint8Array(new ArrayBuffer(raw.length))
  for (let i = 0; i < raw.length; i += 1) bytes[i] = raw.charCodeAt(i)
  return bytes
}

/**
 * Turn notifications on in this browser. Call it from a click handler only. Throws the API's
 * refusal (toApiError: `not_configured`, `endpoint_not_allowed`, `too_many_devices`).
 */
export async function enablePush(config: Pick<PushPayload, 'public_key'>): Promise<{ state: PushSupport; result?: SubscribeResult }> {
  const mgr = manager()
  if (!mgr || typeof Notification === 'undefined') return { state: isAppleTouch() && !isStandalone() ? 'needs-install' : 'unsupported' }
  if (!config.public_key) return { state: 'unsupported' }

  const permission = await Notification.requestPermission()
  if (permission !== 'granted') return { state: permission === 'denied' ? 'denied' : 'ready' }

  const key = keyToBytes(config.public_key)
  let subscription = await mgr.getSubscription()
  // a subscription made with another server key cannot be used by this server: make a new one
  if (subscription && !sameKey(subscription.options.applicationServerKey, key)) {
    await subscription.unsubscribe()
    subscription = null
  }
  subscription ??= await mgr.subscribe({ userVisibleOnly: true, applicationServerKey: key })

  const json = subscription.toJSON()
  const { data } = await http.post<SubscribeResult>('/push/subscriptions', {
    endpoint: json.endpoint,
    keys: json.keys,
    label: navigator.userAgent.slice(0, 120),
  })
  return { state: 'on', result: data }
}

/** Turn notifications off in this browser (the server forgets it, then the browser does). */
export async function disablePush(): Promise<PushSupport> {
  const subscription = await manager()?.getSubscription()
  if (subscription) {
    await http.post('/push/subscriptions/remove', { endpoint: subscription.endpoint })
    await subscription.unsubscribe()
  }
  return manager() ? 'ready' : 'unsupported'
}

/** sha256(endpoint), first 16 hex: which row of `devices` is this browser. */
export async function endpointHash(): Promise<string | null> {
  const subscription = await manager()?.getSubscription()
  if (!subscription || !crypto?.subtle) return null
  const digest = await crypto.subtle.digest('SHA-256', new TextEncoder().encode(subscription.endpoint))
  return Array.from(new Uint8Array(digest), (b) => b.toString(16).padStart(2, '0')).join('').slice(0, 16)
}

function sameKey(current: ArrayBuffer | null | undefined, wanted: Uint8Array): boolean {
  if (!current) return true // the browser does not say: keep it
  const a = new Uint8Array(current)
  return a.length === wanted.length && a.every((v, i) => v === wanted[i])
}
