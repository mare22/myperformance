import { createRouter, createWebHistory, type RouteRecordRaw } from 'vue-router'
import { BRAND_NAME } from '../brand'
import { i18n } from '../i18n'
import type { Section, Tab } from '../navigation'
import { installAuthGuards, type Access } from './guards'

/**
 * Every screen is a lazy route. Signed-in screens render inside AppLayout (sidebar, tab bar);
 * `layout: 'bare'` screens (sign-in steps) render on their own. `tab` says which tab bar item a
 * screen belongs to, `section` which sidebar link.
 * A resource is a path parameter (/trening/:id), a view a search parameter.
 */
const STATS_TABS = ['trcanje', 'opterecenje', 'zone', 'efikasnost', 'snaga', 'ishrana'] as const
export type StatsTab = (typeof STATS_TABS)[number]

const routes: RouteRecordRaw[] = [
  // ---- Training module ----
  {
    path: '/',
    name: 'today',
    component: () => import('../screens/today/TodayScreen.vue'),
    meta: { titleKey: 'screens.today.title', tab: 'home' },
  },
  {
    path: '/trening',
    name: 'feed',
    component: () => import('../screens/training/FeedScreen.vue'),
    meta: { titleKey: 'screens.feed.title', tab: 'training' },
  },
  {
    path: '/trening/:id(\\d+)',
    name: 'activity',
    component: () => import('../screens/training/ActivityScreen.vue'),
    props: true,
    meta: { titleKey: 'screens.activity.title', tab: 'training' },
  },
  { path: '/statistika', redirect: { name: 'stats', params: { tab: 'trcanje' } } },
  {
    path: `/statistika/:tab(${STATS_TABS.join('|')})`,
    name: 'stats',
    component: () => import('../screens/stats/StatsScreen.vue'),
    props: true,
    meta: { titleKey: 'screens.stats.title', tab: 'training', section: 'stats' },
  },
  // an address under Statistika that names no tab it has opens the first one
  { path: '/statistika/:other(.*)', redirect: { name: 'stats', params: { tab: 'trcanje' } } },
  // ---- Strength: lives under Trening, no tab bar item of its own ----
  {
    path: '/snaga/novi',
    name: 'strength-new',
    component: () => import('../screens/strength/StrengthSessionScreen.vue'),
    meta: { titleKey: 'strength.new.title', tab: 'training' },
  },
  {
    // one exercise of the Strength tab: the same screen as the tab, which draws it alone on a phone
    // and beside its list on a wide window
    path: '/snaga/vezba/:id(\\d+)',
    name: 'strength-exercise',
    component: () => import('../screens/stats/StatsScreen.vue'),
    props: { tab: 'snaga' },
    meta: { titleKey: 'strength.exercise.title', tab: 'training', section: 'stats' },
  },
  {
    // a session by its server id or by the client id it was created with (made offline)
    path: '/snaga/:id(\\d+|[0-9a-fA-F-]{36})',
    name: 'strength-session',
    component: () => import('../screens/strength/StrengthSessionScreen.vue'),
    props: true,
    meta: { titleKey: 'strength.session.title', tab: 'training' },
  },
  {
    path: '/rekordi',
    name: 'records',
    component: () => import('../screens/records/RecordsScreen.vue'),
    meta: { titleKey: 'screens.records.title', tab: 'training', section: 'records' },
  },
  // ---- Nutrition: Dnevnik · Plan · Namirnice · Recepti; Kupovina from Plan ----
  {
    path: '/ishrana',
    name: 'nutrition',
    component: () => import('../screens/nutrition/DiaryScreen.vue'),
    meta: { titleKey: 'nutrition.diary.title', tab: 'nutrition' },
  },
  {
    path: '/ishrana/:date(\\d{4}-\\d{2}-\\d{2})',
    name: 'nutrition-day',
    component: () => import('../screens/nutrition/DiaryScreen.vue'),
    props: true,
    meta: { titleKey: 'nutrition.diary.title', tab: 'nutrition' },
  },
  {
    path: '/ishrana/plan',
    name: 'nutrition-plan',
    component: () => import('../screens/nutrition/MealPlanScreen.vue'),
    meta: { titleKey: 'nutrition.plan.title', tab: 'nutrition' },
  },
  {
    path: '/ishrana/kupovina',
    name: 'nutrition-shopping',
    component: () => import('../screens/nutrition/ShoppingScreen.vue'),
    meta: { titleKey: 'nutrition.shopping.title', tab: 'nutrition' },
  },
  {
    path: '/ishrana/namirnice',
    name: 'nutrition-foods',
    component: () => import('../screens/nutrition/FoodsScreen.vue'),
    meta: { titleKey: 'nutrition.foods.title', tab: 'nutrition' },
  },
  {
    path: '/ishrana/namirnice/nova',
    name: 'nutrition-food-new',
    component: () => import('../screens/nutrition/FoodNewScreen.vue'),
    meta: { titleKey: 'nutrition.food.new', tab: 'nutrition' },
  },
  {
    path: '/ishrana/namirnice/:id(\\d+)',
    name: 'nutrition-food',
    component: () => import('../screens/nutrition/FoodScreen.vue'),
    props: true,
    meta: { titleKey: 'nutrition.food.title', tab: 'nutrition' },
  },
  {
    path: '/ishrana/recepti',
    name: 'nutrition-recipes',
    component: () => import('../screens/nutrition/RecipesScreen.vue'),
    meta: { titleKey: 'nutrition.recipes.title', tab: 'nutrition' },
  },
  {
    path: '/ishrana/recepti/novi',
    name: 'nutrition-recipe-new',
    component: () => import('../screens/nutrition/RecipeNewScreen.vue'),
    meta: { titleKey: 'nutrition.recipe.new', tab: 'nutrition' },
  },
  {
    path: '/ishrana/recepti/:id(\\d+)',
    name: 'nutrition-recipe',
    component: () => import('../screens/nutrition/RecipeScreen.vue'),
    props: true,
    meta: { titleKey: 'nutrition.recipe.title', tab: 'nutrition' },
  },
  // ---- Trener: the coach chat; a new conversation, then one by its id ----
  {
    path: '/trener',
    name: 'coach',
    component: () => import('../screens/coach/CoachScreen.vue'),
    // an old link with ?thread= opens that conversation
    beforeEnter: (to) => {
      const id = typeof to.query.thread === 'string' && /^\d{1,18}$/.test(to.query.thread) ? to.query.thread : null
      return id ? { name: 'coach-thread', params: { id }, replace: true } : true
    },
    meta: { titleKey: 'nav.coach', tab: 'coach' },
  },
  {
    path: '/trener/:id(\\d{1,18})',
    name: 'coach-thread',
    component: () => import('../screens/coach/CoachScreen.vue'),
    props: true,
    meta: { titleKey: 'nav.coach', tab: 'coach' },
  },
  // ---- Plan: the plan, the season, a week by its index ----
  {
    path: '/plan',
    name: 'plan',
    component: () => import('../screens/plan/PlanScreen.vue'),
    meta: { titleKey: 'nav.plan', tab: 'plan' },
  },
  {
    path: '/plan/sezona',
    name: 'plan-season',
    component: () => import('../screens/plan/SeasonScreen.vue'),
    meta: { titleKey: 'plan.season', tab: 'plan' },
  },
  {
    path: '/plan/nedelja/:n(\\d{1,3})',
    name: 'plan-week',
    component: () => import('../screens/plan/PlanScreen.vue'),
    props: true,
    meta: { titleKey: 'nav.plan', tab: 'plan' },
  },
  // ---- Wellness: Telo (what is open, the diary, a record's page), its full-page forms, the morning check-in ----
  {
    path: '/telo',
    name: 'body',
    component: () => import('../screens/wellness/BodyScreen.vue'),
    meta: { titleKey: 'wellness.body.title', tab: 'home', section: 'body' },
  },
  {
    path: '/telo/:id(\\d+)',
    name: 'body-entry',
    component: () => import('../screens/wellness/body/BodyEntryScreen.vue'),
    props: true,
    meta: { titleKey: 'wellness.body.title', tab: 'home', section: 'body' },
  },
  {
    path: '/telo/proslo',
    name: 'body-closed',
    component: () => import('../screens/wellness/body/BodyClosedScreen.vue'),
    meta: { titleKey: 'wellness.body.closed.title', tab: 'home', section: 'body' },
  },
  {
    // chromeless, like every form of Telo: "Upis" asks what the entry is about
    path: '/telo/novo',
    name: 'body-new',
    component: () => import('../screens/wellness/body/BodyChooserScreen.vue'),
    meta: { titleKey: 'wellness.body.chooser.title', layout: 'bare' },
  },
  {
    path: '/telo/novo/:kind(povreda|bolest|beleska)',
    name: 'body-new-entry',
    component: () => import('../screens/wellness/body/BodyEntryFormScreen.vue'),
    props: true,
    meta: { titleKey: 'wellness.body.chooser.title', layout: 'bare' },
  },
  {
    // a new row in a record; ?log=<row> edits one, ?reopen=1 is "Vratilo se"
    path: '/telo/:id(\\d+)/zapis',
    name: 'body-log',
    component: () => import('../screens/wellness/body/BodyLogScreen.vue'),
    props: true,
    meta: { titleKey: 'wellness.body.title', layout: 'bare' },
  },
  {
    // the record's own fields; for a note, the note
    path: '/telo/:id(\\d+)/izmena',
    name: 'body-entry-edit',
    component: () => import('../screens/wellness/body/BodyEntryFormScreen.vue'),
    props: true,
    meta: { titleKey: 'wellness.body.title', layout: 'bare' },
  },
  {
    // the step after a saved morning check-in, while something is open
    path: '/telo/jutro',
    name: 'body-morning',
    component: () => import('../screens/wellness/body/BodyMorningScreen.vue'),
    meta: { titleKey: 'wellness.body.title', layout: 'bare' },
  },
  {
    // chromeless: the morning notification lands here (?date= another day)
    path: '/checkin',
    name: 'checkin',
    component: () => import('../screens/wellness/CheckinScreen.vue'),
    meta: { titleKey: 'wellness.checkin.title', layout: 'bare' },
  },
  // ---- Account ----
  {
    path: '/settings',
    name: 'settings',
    component: () => import('../screens/settings/SettingsScreen.vue'),
    meta: { titleKey: 'settings.title', section: 'settings' },
  },
  {
    // Podešavanja -> O meni: the text the coach reads about the athlete, edited by its sections
    path: '/settings/about',
    name: 'settings-about',
    component: () => import('../screens/settings/AboutSettingsScreen.vue'),
    meta: { titleKey: 'aboutSettings.title', section: 'settings' },
  },
  {
    // Podešavanja -> Profil i zone: the anchors, the zone sets and the nutrition goal
    path: '/settings/profile',
    name: 'settings-profile',
    component: () => import('../screens/settings/ProfileSettingsScreen.vue'),
    meta: { titleKey: 'profileSettings.title', section: 'settings' },
  },
  {
    // Podešavanja -> AI: whose Claude account runs the coach, model and effort, budget, usage
    path: '/settings/ai',
    name: 'settings-ai',
    component: () => import('../screens/settings/AiSettingsScreen.vue'),
    meta: { titleKey: 'aiSettings.title', section: 'settings' },
  },
  {
    // Podešavanja -> Garmin: the key, the last sync, the backfill; connecting it switches from Strava
    path: '/settings/garmin',
    name: 'settings-garmin',
    component: () => import('../screens/settings/GarminSettingsScreen.vue'),
    meta: { titleKey: 'garminSettings.title', section: 'settings' },
  },
  {
    // Podešavanja -> Strava: connect, the last sync, the backfill, Strava's limits
    path: '/settings/strava',
    name: 'settings-strava',
    component: () => import('../screens/settings/StravaSettingsScreen.vue'),
    meta: { titleKey: 'stravaSettings.title', section: 'settings' },
  },
  {
    // Strava sends the browser back here (the redirect URI: APP_URL + this path)
    path: '/settings/strava/callback',
    name: 'settings-strava-callback',
    component: () => import('../screens/settings/StravaCallbackScreen.vue'),
    meta: { titleKey: 'stravaSettings.callback.title', section: 'settings' },
  },
  {
    // Podešavanja -> Obaveštenja: this device, the morning notification, devices, a test
    path: '/settings/notifications',
    name: 'settings-notifications',
    component: () => import('../screens/settings/NotificationsScreen.vue'),
    meta: { titleKey: 'pushSettings.title', section: 'settings' },
  },
  // ---- Sign-in steps (no app frame) ----
  {
    path: '/login',
    name: 'login',
    component: () => import('../screens/auth/LoginScreen.vue'),
    meta: { titleKey: 'auth.login.title', access: 'guest', layout: 'bare' },
  },
  {
    path: '/two-factor',
    name: 'two-factor',
    component: () => import('../screens/auth/TwoFactorChallengeScreen.vue'),
    meta: { titleKey: 'auth.challenge.title', access: 'challenge', layout: 'bare' },
  },
  {
    path: '/setup-2fa',
    name: 'setup-2fa',
    component: () => import('../screens/auth/TwoFactorSetupScreen.vue'),
    meta: { titleKey: 'auth.setup.title', access: 'setup', layout: 'bare' },
  },
  {
    path: '/setup-password',
    name: 'setup-password',
    component: () => import('../screens/auth/PasswordSetupScreen.vue'),
    meta: { titleKey: 'auth.newPassword.title', access: 'password', layout: 'bare' },
  },
  // ---- The first-run setup (no app frame): the welcome, six steps, the end ----
  {
    path: '/onboarding/:step(profile|zones|goal|source|coach|about|done)?',
    name: 'onboarding',
    component: () => import('../screens/onboarding/OnboardingScreen.vue'),
    meta: { titleKey: 'onboarding.title', layout: 'bare' },
  },
  { path: '/:pathMatch(.*)*', redirect: '/' },
]

export const router = createRouter({
  history: createWebHistory(),
  routes,
  scrollBehavior: (to, from, saved) => {
    if (saved) return saved
    // a view change on the same screen (tab, filter in the query) keeps the scroll
    if (to.name === from.name && to.path === from.path) return false
    // so does a link that says it changes only a pane beside the list it is in
    if ((window.history.state as { keepScroll?: unknown } | null)?.keepScroll === true) return false
    return { top: 0 }
  },
})

installAuthGuards(router)

router.afterEach((to) => {
  const key = to.meta.titleKey
  document.title = key ? `${i18n.global.t(key)} · ${BRAND_NAME}` : BRAND_NAME
})

declare module 'vue-router' {
  interface RouteMeta {
    titleKey?: string
    /** Who may open the screen; 'user' (signed in, with an own password) when absent. See router/guards.ts. */
    access?: Access
    /** 'bare': no app frame (sign-in steps, the check-in) */
    layout?: 'app' | 'bare'
    /** the tab bar item the screen belongs to */
    tab?: Tab
    /** the sidebar link ("Više" group, settings) the screen is */
    section?: Section
  }
}
