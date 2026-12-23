/** The Web Push API, as TypeScript. */

export interface PushDevice {
  id: number
  /** what the browser called itself when it subscribed (user agent, cut) */
  label: string | null
  /** sha256(endpoint), first 16 hex: compare with endpointHash() of this browser's subscription */
  endpoint_hash: string
  /** the push service's host (web.push.apple.com, fcm.googleapis.com, ...) */
  service: string | null
  created_at: string | null
  last_success_at: string | null
  last_failure_at: string | null
  failure_count: number
}

export interface MorningSettings {
  enabled: boolean
  /** HH:MM in `timezone` (the profile's) */
  time: string
  timezone: string
  /** the local date it last went out, or null */
  last_sent_on: string | null
  /** how long after `time` it may still go out (a late one is skipped) */
  window_minutes: number
}

/** GET /api/v1/push (also the body of every push write) */
export interface PushPayload {
  /** the server can send (a VAPID key is configured) */
  supported: boolean
  reason: 'not_configured' | null
  /** applicationServerKey, base64url; null when not supported */
  public_key: string | null
  devices: PushDevice[]
  morning: MorningSettings
  /** the account's, for the stale check of PATCH /push/morning */
  updated_at: string | null
  max_devices: number
}

export interface SubscribeResult extends PushPayload {
  device: PushDevice
  /** this browser was registered already (200, not 201) */
  replayed: boolean
}

export interface MorningPatch {
  enabled?: boolean
  time?: string
  /** as GET sent it; a change since is 409 {code: 'stale', current} */
  updated_at?: string | null
}

/** GET /api/v1/push/morning/preview: what the morning notification would say now (nothing sent). */
export interface MorningPreview {
  title: string
  body: string
  /** where a tap opens: '/checkin' or '/?inbox=open' */
  path: string
  /** the Za upis count on the icon; null when the inbox could not be read */
  badge: number | null
  /** why it would not go out today: the check-in is already logged, or closed in Za upis */
  silent: 'checked_in' | 'checkin_closed' | null
  parts: { pending: number | null; session: string | null; rest: boolean }
}

export interface PushSendResult {
  devices: number
  sent: number
  /** devices the push service said are gone (404/410), deleted */
  removed: number
  failed: number
}

/** What this browser can do (lib side: client.ts pushSupport()). */
export type PushSupport =
  /** a browser without Declarative Web Push (Chrome, Firefox, Android today): no notifications */
  | 'unsupported'
  /** Safari on iPhone/iPad in a tab: add the app to the Home Screen first */
  | 'needs-install'
  /** said no; only the browser's or the phone's settings can undo it */
  | 'denied'
  /** can subscribe (the tap must come from the user) */
  | 'ready'
  /** subscribed in this browser */
  | 'on'
