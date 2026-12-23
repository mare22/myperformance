/**
 * The Strava API, as TypeScript. A field added to App\Domain\Strava\StravaStatus
 * is added here in the same change.
 */

/** Why the connect button is hidden. */
export type StravaUnavailable =
  /** no Strava API application credentials on the server yet */
  | 'not_configured'

/** Codes on the account and in a refusal's `code` (409/422/429/502); the screen translates them. */
export type StravaErrorCode =
  | 'not_configured'
  | 'not_connected'
  | 'session_required'
  | 'state_mismatch'
  | 'access_denied'
  | 'scope_missing'
  | 'code_rejected'
  | 'strava_account_in_use'
  | 'token_invalid'
  | 'deauthorized'
  | 'rate_limited'
  | 'strava_unreachable'
  | 'strava_unavailable'
  | 'strava_error'
  | 'sync_failed'

export interface StravaAccountView {
  athlete_id: string
  scopes: string[]
  connected_at: string | null
  disconnected_at: string | null
  last_synced_at: string | null
  /** a code: token_invalid / deauthorized (connect again), or the last failed run's */
  last_error: StravaErrorCode | null
  last_error_at: string | null
}

/**
 * `ok`; `waiting`: a run would stop at the safety margin (the window is nearly spent); `blocked`:
 * Strava answered 429. `until` is when the window resets (UTC ISO).
 */
export interface StravaRateLimit {
  state: 'ok' | 'waiting' | 'blocked'
  window: 'short' | 'daily' | null
  until: string | null
}

export interface StravaRunView {
  id: number
  /** connect | webhook | manual | scheduled | backfill */
  mode: string | null
  status: 'running' | 'ok' | 'partial' | 'failed'
  started_at: string | null
  finished_at: string | null
  requests: number | null
  /** "rate_limited (short) until <ISO>", "run_cap", an error code, or null */
  note: string | null
  counts: {
    summaries?: number
    details?: number
    streams?: number
    deleted?: number
    pending_details?: number
    pending_streams?: number
    rows_changed?: number
  }
}

/** GET /api/v1/strava */
export interface StravaStatus {
  configured: boolean
  /** false: hide the connect button and say `reason` */
  available: boolean
  reason: StravaUnavailable | null
  connected: boolean
  /** the row as it is, also after a disconnect (then connected is false) */
  account: StravaAccountView | null
  /** what the backfill still owes; null when not connected */
  pending: { details: number; streams: number } | null
  /** the backfill's denominators: every activity from Strava, and those that get streams; null when not connected */
  backfill: { activities: number; streams: number } | null
  /** Strava's limits in words (the application's, shared by every account); null without credentials */
  rate_limit: StravaRateLimit | null
  last_run: StravaRunView | null
  scopes_required: string[]
}

/** DELETE /api/v1/strava */
export interface StravaDisconnectResult extends StravaStatus {
  /** whether Strava confirmed the revocation (the tokens are forgotten here either way) */
  revoked_at_strava: boolean
}

/** What Strava put in the callback's query string (/settings/strava/callback?...). */
export interface StravaCallbackQuery {
  code?: string
  state: string
  scope?: string
  error?: string
}
