import axios, { type InternalAxiosRequestConfig } from 'axios'

/**
 * The CSRF token cookie (App\Http\Middleware\ValidateCsrfToken). Served over https the API names
 * it __Host-XSRF-TOKEN, which no other host under the same domain can set or shadow; over plain
 * http, where a browser may refuse that prefix, XSRF-TOKEN. The prefixed one wins when both
 * exist, so a plain cookie planted by another host is never the one sent back.
 */
const XSRF_COOKIES = ['__Host-XSRF-TOKEN', 'XSRF-TOKEN'] as const

/** The token as the API expects it back in X-XSRF-TOKEN, or null before the cookie exists. */
function xsrfToken(cookies: string = document.cookie): string | null {
  const jar = cookies.split('; ')
  for (const name of XSRF_COOKIES) {
    const cookie = jar.find((c) => c.startsWith(`${name}=`))
    if (cookie) return decodeURIComponent(cookie.slice(name.length + 1))
  }
  return null
}

/**
 * The one HTTP client. Sanctum SPA auth: the session cookie rides along (withCredentials) and
 * the CSRF cookie is copied into X-XSRF-TOKEN on every request (all of them are same-origin).
 */
export const http = axios.create({
  baseURL: '/api/v1',
  withCredentials: true,
  // axios reads one fixed cookie name; the interceptor below reads whichever the API set
  withXSRFToken: false,
  timeout: 20_000,
  headers: {
    Accept: 'application/json',
    'X-Requested-With': 'XMLHttpRequest',
  },
})

http.interceptors.request.use((config) => {
  const token = xsrfToken()
  if (token !== null) config.headers.set('X-XSRF-TOKEN', token)
  return config
})

// 419 = the CSRF token no longer matches the session (it expired, or another tab signed in or
// out). Fetch a fresh token and send the request once more. The flag survives axios' config merge.
type RetriableConfig = InternalAxiosRequestConfig & { mpCsrfRetried?: boolean }

http.interceptors.response.use(undefined, async (error: unknown) => {
  const config = axios.isAxiosError(error) ? (error.config as RetriableConfig | undefined) : undefined
  if (axios.isAxiosError(error) && error.response?.status === 419 && config && !config.mpCsrfRetried) {
    config.mpCsrfRetried = true
    await http.get('/sanctum/csrf-cookie', { baseURL: '/' })
    return http.request(config)
  }
  return Promise.reject(error)
})
