import { createI18n } from 'vue-i18n'
import sr from './sr.json'
import en from './en.json'

export const LOCALES = ['sr', 'en'] as const
export type Locale = (typeof LOCALES)[number]
export type MessageSchema = typeof sr

export function isLocale(value: string): value is Locale {
  return (LOCALES as readonly string[]).includes(value)
}

/**
 * Serbian plurals have three forms (1 dan · 2-4 dana · 5+ dana; 11-14 dana; 21 dan): a message
 * written "dan | dana | dana" picks one of them. Two-form messages fall back to one/other.
 */
function serbianPlural(choice: number, choicesLength: number): number {
  const n = Math.abs(choice)
  if (choicesLength < 3) return n === 1 ? 0 : 1
  const mod10 = n % 10
  const mod100 = n % 100
  if (mod10 === 1 && mod100 !== 11) return 0
  if (mod10 >= 2 && mod10 <= 4 && (mod100 < 12 || mod100 > 14)) return 1
  return 2
}

/** Serbian (Latin) is the default; English is the fallback for a missing key. */
export const i18n = createI18n<[MessageSchema], Locale, false>({
  legacy: false,
  locale: 'sr',
  fallbackLocale: 'en',
  messages: { sr, en },
  pluralRules: { sr: serbianPlural },
})
