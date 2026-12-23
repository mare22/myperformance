/** GET /api/v1/sources: where activities come from. */
import type { StravaRunView, StravaStatus } from '../strava/types'

export type SourceProvider = 'strava' | 'garmin'

export interface GarminAccountView {
  connected_at: string | null
  disconnected_at: string | null
  last_synced_at: string | null
  /** key_invalid (paste a new key), garmin_paused, or the last failed run's code */
  last_error: string | null
  last_error_at: string | null
  /** the switch anchor: Garmin imports activities from here on */
  import_from: string | null
  /** when the Personal API key the user pasted stops working (as they chose it) */
  key_expires_at: string | null
}

export interface GarminStatus {
  configured: true
  available: boolean
  reason: 'not_enabled' | null
  connected: boolean
  account: GarminAccountView | null
  pending: { details: number; streams: number } | null
  backfill: { activities: number; streams: number } | null
  /** `paused`: Garmin asked to wait (or a token would come too soon) until `until` */
  rate_limit: { state: 'ok' | 'paused'; window: 'paused' | null; until: string | null } | null
  last_run: StravaRunView | null
  /** where the user creates the key (Garmin Connect) */
  key_page: string
  /** the validities Garmin offers for a key, in days */
  key_valid_days: number[]
}

export interface SourcesStatus {
  active: SourceProvider | null
  providers: { strava: StravaStatus; garmin: GarminStatus }
  /** where a switch made now would import from (the newest activity either source brought in) */
  switch: { anchor: string | null }
}

export interface GarminConnectBody {
  api_key: string
  key_valid_days: number
  replace?: boolean
}

export interface GarminConnectResult extends SourcesStatus {
  /** after a switch from Strava: whether Strava confirmed the deauthorization (null: nothing to revoke) */
  revoked_at_strava: boolean | null
}
