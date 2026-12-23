import type { ApiError } from '../../api/errors'

type Translate = (key: string, values?: Record<string, unknown>) => string

/** The message for failures every auth form shares: no server, throttled, anything else. */
export function describeCommonError(error: ApiError, t: Translate): string {
  if (error.status === null) return t('common.network')
  if (error.status === 429) {
    return error.retryAfter ? t('common.throttled', { seconds: error.retryAfter }) : t('common.throttledShort')
  }
  return t('common.error')
}
