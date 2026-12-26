import { createRouter, type RouteRecordRaw, type Router, type RouterHistory } from 'vue-router'
import type { Section, Tab } from '../navigation'
import type { Access } from './guards'
// with their extension: node's test runner reads this file as it is (scripts/test-addresses.mjs)
import { ENTRY_KINDS, STATS_TABS, entryKind, statsLink, type StatsTab } from './links.ts'
import { oldAddresses, oldQuery } from './oldAddresses.ts'

/**
 * Every screen is a lazy route. Signed-in screens render inside AppLayout (sidebar, tab bar);
 * `layout: 'bare'` screens (sign-in steps) render on their own. `tab` says which tab bar item a
 * screen belongs to, `section` which sidebar link.
 * A resource is a path parameter (/training/:id), a view a search parameter.
 */
const routes: RouteRecordRaw[] = [
  // ---- Training module ----
  {
    path: '/',
    name: 'today',
    component: () => import('../screens/today/TodayScreen.vue'),
    meta: { titleKey: 'screens.today.title', tab: 'home' },
  },
  {
    path: '/training',
    name: 'feed',
    component: () => import('../screens/training/FeedScreen.vue'),
    meta: { titleKey: 'screens.feed.title', tab: 'training' },
  },
  {
    path: '/training/:id(\\d+)',
    name: 'activity',
    component: () => import('../screens/training/ActivityScreen.vue'),
    props: true,
    meta: { titleKey: 'screens.activity.title', tab: 'training' },
  },
  { path: '/stats', redirect: statsLink('running') },
  {
    path: `/stats/:tab(${STATS_TABS.join('|')})`,
    name: 'stats',
    component: () => import('../screens/stats/StatsScreen.vue'),
    props: true,
    meta: { titleKey: 'screens.stats.title', tab: 'training', section: 'stats' },
  },
  // an address under Statistika that names no tab it has opens the first one
  { path: '/stats/:other(.*)', redirect: statsLink('running') },
  {
    // one exercise of the Strength tab: the same screen as the tab, which draws it alone on a phone
    // and beside its list on a wide window
    path: '/strength/exercises/:id(\\d+)',
    name: 'strength-exercise',
    component: () => import('../screens/stats/StatsScreen.vue'),
    props: { tab: 'strength' satisfies StatsTab },
    meta: { titleKey: 'strength.exercise.title', tab: 'training', section: 'stats' },
  },
  {
    path: '/records',
    name: 'records',
    component: () => import('../screens/records/RecordsScreen.vue'),
    meta: { titleKey: 'screens.records.title', tab: 'training', section: 'records' },
  },
  // ---- Nutrition: Dnevnik · Plan · Namirnice · Recepti; Kupovina from Plan ----
  {
    path: '/nutrition',
    name: 'nutrition',
    component: () => import('../screens/nutrition/DiaryScreen.vue'),
    meta: { titleKey: 'nutrition.diary.title', tab: 'nutrition' },
  },
  {
    path: '/nutrition/:date(\\d{4}-\\d{2}-\\d{2})',
    name: 'nutrition-day',
    component: () => import('../screens/nutrition/DiaryScreen.vue'),
    props: true,
    meta: { titleKey: 'nutrition.diary.title', tab: 'nutrition' },
  },
  {
    path: '/nutrition/plan',
    name: 'nutrition-plan',
    component: () => import('../screens/nutrition/MealPlanScreen.vue'),
    meta: { titleKey: 'nutrition.plan.title', tab: 'nutrition' },
  },
  {
    path: '/nutrition/shopping',
    name: 'nutrition-shopping',
    component: () => import('../screens/nutrition/ShoppingScreen.vue'),
    meta: { titleKey: 'nutrition.shopping.title', tab: 'nutrition' },
  },
  {
    path: '/nutrition/foods',
    name: 'nutrition-foods',
    component: () => import('../screens/nutrition/FoodsScreen.vue'),
    meta: { titleKey: 'nutrition.foods.title', tab: 'nutrition' },
  },
  {
    path: '/nutrition/foods/new',
    name: 'nutrition-food-new',
    component: () => import('../screens/nutrition/FoodNewScreen.vue'),
    meta: { titleKey: 'nutrition.food.new', tab: 'nutrition' },
  },
  {
    path: '/nutrition/foods/:id(\\d+)',
    name: 'nutrition-food',
    component: () => import('../screens/nutrition/FoodScreen.vue'),
    props: true,
    meta: { titleKey: 'nutrition.food.title', tab: 'nutrition' },
  },
  {
    path: '/nutrition/recipes',
    name: 'nutrition-recipes',
    component: () => import('../screens/nutrition/RecipesScreen.vue'),
    meta: { titleKey: 'nutrition.recipes.title', tab: 'nutrition' },
  },
  {
    path: '/nutrition/recipes/new',
    name: 'nutrition-recipe-new',
    component: () => import('../screens/nutrition/RecipeNewScreen.vue'),
    meta: { titleKey: 'nutrition.recipe.new', tab: 'nutrition' },
  },
  {
    path: '/nutrition/recipes/:id(\\d+)',
    name: 'nutrition-recipe',
    component: () => import('../screens/nutrition/RecipeScreen.vue'),
    props: true,
    meta: { titleKey: 'nutrition.recipe.title', tab: 'nutrition' },
  },
  // ---- Trener: the coach chat; a new conversation, then one by its id ----
  {
    path: '/coach',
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
    path: '/coach/:id(\\d{1,18})',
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
    path: '/plan/season',
    name: 'plan-season',
    component: () => import('../screens/plan/SeasonScreen.vue'),
    meta: { titleKey: 'plan.season', tab: 'plan' },
  },
  {
    path: '/plan/week/:n(\\d{1,3})',
    name: 'plan-week',
    component: () => import('../screens/plan/PlanScreen.vue'),
    props: true,
    meta: { titleKey: 'nav.plan', tab: 'plan' },
  },
  // ---- Wellness: Telo (what is open, the diary, a record's page), its full-page forms, the morning check-in ----
  {
    path: '/body',
    name: 'body',
    component: () => import('../screens/wellness/BodyScreen.vue'),
    meta: { titleKey: 'wellness.body.title', tab: 'home', section: 'body' },
  },
  {
    path: '/body/:id(\\d+)',
    name: 'body-entry',
    component: () => import('../screens/wellness/body/BodyEntryScreen.vue'),
    props: true,
    meta: { titleKey: 'wellness.body.title', tab: 'home', section: 'body' },
  },
  {
    path: '/body/closed',
    name: 'body-closed',
    component: () => import('../screens/wellness/body/BodyClosedScreen.vue'),
    meta: { titleKey: 'wellness.body.closed.title', tab: 'home', section: 'body' },
  },
  {
    // chromeless, like every form of Telo: "Upis" asks what the entry is about
    path: '/body/new',
    name: 'body-new',
    component: () => import('../screens/wellness/body/BodyChooserScreen.vue'),
    meta: { titleKey: 'wellness.body.chooser.title', layout: 'bare' },
  },
  {
    path: `/body/new/:kind(${ENTRY_KINDS.join('|')})`,
    name: 'body-new-entry',
    component: () => import('../screens/wellness/body/BodyEntryFormScreen.vue'),
    props: (to) => ({ kind: entryKind(to.params.kind) }),
    meta: { titleKey: 'wellness.body.chooser.title', layout: 'bare' },
  },
  {
    // a new row in a record; ?log=<row> edits one, ?reopen=1 is "Vratilo se"
    path: '/body/:id(\\d+)/log',
    name: 'body-log',
    component: () => import('../screens/wellness/body/BodyLogScreen.vue'),
    props: true,
    meta: { titleKey: 'wellness.body.title', layout: 'bare' },
  },
  {
    // the record's own fields; for a note, the note
    path: '/body/:id(\\d+)/edit',
    name: 'body-entry-edit',
    component: () => import('../screens/wellness/body/BodyEntryFormScreen.vue'),
    props: true,
    meta: { titleKey: 'wellness.body.title', layout: 'bare' },
  },
  {
    // the step after a saved morning check-in, while something is open
    path: '/body/morning',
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
  // before the catch-all, which shows Today for anything it is given
  ...oldAddresses,
  { path: '/:pathMatch(.*)*', redirect: '/' },
]

/** The router over a history: the browser's in the app (index.ts), one in memory in scripts/test-addresses.mjs. */
export function routerOver(history: RouterHistory): Router {
  const router = createRouter({
    history,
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
  router.beforeEach(oldQuery)
  return router
}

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
