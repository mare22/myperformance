import { defineStore } from 'pinia'
import { ref } from 'vue'
import { i18n, isLocale, type Locale } from '../i18n'

export { LOCALES } from '../i18n'

const STORAGE_KEY = 'mp.locale'

function stored(): Locale | null {
  try {
    const value = localStorage.getItem(STORAGE_KEY)
    return value !== null && isLocale(value) ? value : null
  } catch {
    return null
  }
}

/** The UI language. Kept on this device; loading the signed-in user sets it to the account's own (stores/auth.ts). */
export const useLocaleStore = defineStore('locale', () => {
  const current = ref<Locale>(stored() ?? i18n.global.locale.value)

  function apply(locale: Locale): void {
    i18n.global.locale.value = locale
    document.documentElement.lang = locale === 'sr' ? 'sr-Latn' : 'en'
  }

  function set(value: string): void {
    if (!isLocale(value)) return
    current.value = value
    apply(value)
    try {
      localStorage.setItem(STORAGE_KEY, value)
    } catch {
      // private mode or blocked storage: the choice lasts for this visit only
    }
  }

  apply(current.value)

  return { current, set }
})
