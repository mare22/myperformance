/**
 * Time zones for the setting on the Settings screen: the names this browser knows, a search over
 * them and what a zone looks like on the screen. A zone is its IANA name ("Europe/Belgrade"), which is
 * what the account stores and the server checks against PHP's own list; the names are English
 * everywhere, so the search folds case, accents and the punctuation of the name and nothing more.
 */

/** Every zone this browser can compute with, plus UTC and the ones given (the stored one, the device's). */
export function zoneList(extra: Array<string | null | undefined> = []): string[] {
  let known: string[] = []
  try {
    known = Intl.supportedValuesOf('timeZone')
  } catch {
    // an engine without the list: the zones given are still offered
  }
  const all = new Set<string>(['UTC', ...known])
  for (const zone of extra) if (zone && isZone(zone)) all.add(zone)
  return [...all].sort((a, b) => a.localeCompare(b, 'en'))
}

/** Whether this browser can compute with the zone. */
export function isZone(zone: string): boolean {
  try {
    new Intl.DateTimeFormat('en', { timeZone: zone })
    return true
  } catch {
    return false
  }
}

/** The zone this device is set to, or null when the browser does not say. */
export function deviceZone(): string | null {
  try {
    const zone = new Intl.DateTimeFormat().resolvedOptions().timeZone
    return zone && isZone(zone) ? zone : null
  } catch {
    return null
  }
}

/**
 * Whether two names are one zone: browsers and servers spell some differently ("Asia/Calcutta" and
 * "Asia/Kolkata"), so both are read back through the browser's own spelling first.
 */
export function sameZone(a: string, b: string): boolean {
  if (a === b) return true
  try {
    const name = (zone: string) => new Intl.DateTimeFormat('en', { timeZone: zone }).resolvedOptions().timeZone
    return name(a) === name(b)
  } catch {
    return false
  }
}

/** "New York" of "America/New_York"; the whole name when it has one part ("UTC"). */
export function zoneCity(zone: string): string {
  return zone.slice(zone.lastIndexOf('/') + 1).replaceAll('_', ' ')
}

/** "America" of "America/New_York", "America / Argentina" of "America/Argentina/Salta"; '' for "UTC". */
export function zoneArea(zone: string): string {
  const cut = zone.lastIndexOf('/')
  return cut < 0 ? '' : zone.slice(0, cut).replaceAll('_', ' ').replaceAll('/', ' / ')
}

/** The zone's distance from UTC at that moment, as the browser writes it ("GMT+1", "GMT-3:30"); '' when unknown. */
export function zoneOffset(zone: string, at: Date, locale: string): string {
  try {
    const parts = new Intl.DateTimeFormat(locale, { timeZone: zone, timeZoneName: 'shortOffset' }).formatToParts(at)
    return parts.find((part) => part.type === 'timeZoneName')?.value ?? ''
  } catch {
    return ''
  }
}

/** The wall clock in the zone at that moment ("14:32"); '' when unknown. */
export function zoneClock(zone: string, at: Date, locale: string): string {
  try {
    return new Intl.DateTimeFormat(locale, { timeZone: zone, hour: '2-digit', minute: '2-digit', hourCycle: 'h23' }).format(at)
  } catch {
    return ''
  }
}

function fold(text: string): string {
  return text
    .normalize('NFD')
    .replace(/[̀-ͯ]/g, '')
    .toLowerCase()
    .replace(/[_/,.-]+/g, ' ')
    .replace(/\s+/g, ' ')
    .trim()
}

/**
 * The zones a query names, best first: the city starting with it, then any word of the name
 * starting with it, then the rest. Every word of the query has to be somewhere in the name
 * ("new york", "america new", "buenos"). An empty query finds nothing.
 */
export function searchZones(zones: readonly string[], query: string, limit = 8): string[] {
  const words = fold(query).split(' ').filter(Boolean)
  if (!words.length) return []
  const whole = words.join(' ')
  const found: Array<{ zone: string; rank: number }> = []
  for (const zone of zones) {
    const name = fold(zone)
    if (!words.every((word) => name.includes(word))) continue
    const city = fold(zoneCity(zone))
    const rank = city.startsWith(whole) ? 0 : ` ${name}`.includes(` ${whole}`) ? 1 : 2
    found.push({ zone, rank })
  }
  return found
    .sort((a, b) => a.rank - b.rank || a.zone.localeCompare(b.zone, 'en'))
    .slice(0, limit)
    .map((hit) => hit.zone)
}
