import axios from 'axios'

/** What a failed request means to a screen: status, the API's `code`, field errors, Retry-After. */
export interface ApiError {
  /** HTTP status, or null when the server was not reached at all. */
  status: number | null
  /** The API's machine-readable reason ("password_change_required", "session_ended"...), if any. */
  code: string | null
  /** Laravel validation errors by field (422). */
  fields: Record<string, string[]>
  /** Seconds until a throttled request may be retried (429). */
  retryAfter: number | null
}

export function toApiError(error: unknown): ApiError {
  if (!axios.isAxiosError(error) || !error.response) {
    return { status: null, code: null, fields: {}, retryAfter: null }
  }

  const { status, data, headers } = error.response
  const body = (typeof data === 'object' && data !== null ? data : {}) as {
    code?: unknown
    errors?: unknown
  }
  const retry = Number(headers['retry-after'])

  return {
    status,
    code: typeof body.code === 'string' ? body.code : null,
    fields: isFieldErrors(body.errors) ? body.errors : {},
    retryAfter: Number.isFinite(retry) && retry > 0 ? retry : null,
  }
}

function isFieldErrors(value: unknown): value is Record<string, string[]> {
  return typeof value === 'object' && value !== null && !Array.isArray(value)
}
