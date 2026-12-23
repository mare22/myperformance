import type { PushDevice } from '../../api/push'

/**
 * A device's name from what its browser called itself when it subscribed (the user agent, cut at
 * 120 characters): "iPhone · Safari", "Mac · Safari", "Windows · Chrome". Only for the list; the
 * server identifies a device by its endpoint, never by this.
 */
export function deviceName(device: Pick<PushDevice, 'label'>): { name: string | null; kind: 'mobile' | 'tablet' | 'laptop' | 'other' } {
  const ua = device.label ?? ''
  const platform = /iPhone/.test(ua)
    ? { name: 'iPhone', kind: 'mobile' as const }
    : /iPad/.test(ua)
      ? { name: 'iPad', kind: 'tablet' as const }
      : /Android/.test(ua)
        ? { name: 'Android', kind: /Mobile/.test(ua) ? ('mobile' as const) : ('tablet' as const) }
        : /Macintosh|Mac OS X/.test(ua)
          ? { name: 'Mac', kind: 'laptop' as const }
          : /Windows/.test(ua)
            ? { name: 'Windows', kind: 'laptop' as const }
            : /Linux|CrOS/.test(ua)
              ? { name: 'Linux', kind: 'laptop' as const }
              : null
  const browser = /Edg\//.test(ua)
    ? 'Edge'
    : /Firefox\/|FxiOS/.test(ua)
      ? 'Firefox'
      : /Chrome\/|CriOS/.test(ua)
        ? 'Chrome'
        : /Safari\//.test(ua)
          ? 'Safari'
          : null
  const parts = [platform?.name, browser].filter(Boolean)
  return { name: parts.length ? parts.join(' · ') : null, kind: platform?.kind ?? 'other' }
}

/** The push service in plain words: Apple's, Google's, Mozilla's, Microsoft's; else its host. */
export function serviceName(host: string | null): string | null {
  if (!host) return null
  if (/push\.apple\.com$/.test(host)) return 'Apple'
  if (/googleapis\.com$/.test(host)) return 'Google'
  if (/mozilla\.com$|mozaws\.net$/.test(host)) return 'Mozilla'
  if (/notify\.windows\.com$/.test(host)) return 'Microsoft'
  return host
}
