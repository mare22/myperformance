import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import { useRoute } from 'vue-router'
import type { NavItem, NavLink } from './components/ui'
import { statsLink } from './router/links'
import { useAuthStore } from './stores/auth'

/**
 * Where the app's navigation goes. Phone: the five tabs of the tab bar (Today, Training, Nutrition,
 * Coach, Plan); a screen belongs to one of them through route meta `tab` (Statistics and Records
 * are part of Training, Body of Today) and is reached from a doorway on that module's screens,
 * since the phone draws no "More" (Statistics: the numbers on Today; Records: the race and bests cards;
 * Body: the Recovery card on Today; Settings: the avatar). Desktop: the sidebar has the same five
 * plus the "More" group, where the screen's own `section` is the current item.
 */
export type Tab = 'home' | 'training' | 'nutrition' | 'coach' | 'plan'
export type Section = 'stats' | 'records' | 'body' | 'settings'

export function useNavigation() {
  const { t } = useI18n()
  const route = useRoute()
  const auth = useAuthStore()

  const tab = computed(() => route.meta.tab)
  const section = computed(() => route.meta.section)

  const tabs = computed<NavItem[]>(() => [
    { to: { name: 'today' }, label: t('nav.home'), icon: 'house', current: tab.value === 'home' },
    { to: { name: 'feed' }, label: t('nav.training'), icon: 'person-simple-run', current: tab.value === 'training' },
    { to: { name: 'nutrition' }, label: t('nav.nutrition'), icon: 'bowl-food', current: tab.value === 'nutrition' },
    { to: { name: 'coach' }, label: t('nav.coach'), icon: 'chat-circle-dots', current: tab.value === 'coach' },
    { to: { name: 'plan' }, label: t('nav.plan'), icon: 'calendar-dots', current: tab.value === 'plan' },
  ])

  // the sidebar marks the most specific item: Statistics, not Training, on /stats
  const sidebarItems = computed<NavItem[]>(() =>
    tabs.value.map((item, i) => ({ ...item, current: item.current && !section.value, kbd: String(i + 1) })),
  )

  const links = computed<NavLink[]>(() => [
    { to: statsLink('running'), label: t('nav.stats'), icon: 'regular-chart-line-up', current: section.value === 'stats' },
    { to: { name: 'records' }, label: t('nav.records'), icon: 'regular-trophy', current: section.value === 'records' },
    { to: { name: 'body' }, label: t('nav.body'), icon: 'regular-notebook', current: section.value === 'body' },
  ])

  const profile = computed(() => {
    const user = auth.user
    if (!user) return undefined
    return {
      to: { name: 'settings' },
      name: user.name,
      sub: user.email,
      initials: initials(user.name),
      label: t('nav.account'),
      current: section.value === 'settings',
    }
  })

  return { tabs, sidebarItems, links, profile }
}

export function initials(name: string): string {
  const parts = name.trim().split(/\s+/).filter(Boolean)
  return ((parts[0]?.[0] ?? '') + (parts.length > 1 ? (parts[parts.length - 1]?.[0] ?? '') : '')).toUpperCase() || '·'
}
