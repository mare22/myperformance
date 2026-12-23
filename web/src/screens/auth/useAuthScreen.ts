import { useI18n } from 'vue-i18n'
import { LOCALES, useLocaleStore } from '../../stores/locale'

/** What every sign-in screen shares: the language switch in the corner (kept on this device). */
export function useAuthScreen() {
  const { t } = useI18n()
  const locale = useLocaleStore()
  return {
    t,
    locales: LOCALES,
    locale,
    tagline: () => t('app.tagline'),
    legal: () => t('app.legal'),
  }
}
