/**
 * The page templates: a screen picks one and fills its slots with
 * wrappers and data. They own layout only (Tailwind layout utilities); the look is the theme's.
 *  - PageDashboard  Danas (tpl-danas)
 *  - PageDetail     one activity / session / meal (tpl-aktivnost)
 *  - PageFeed       lists: activities, foods (tpl-trening)
 *  - PageAnalytics  filters + charts: Statistika, Rekordi (tpl-statistika)
 *  - PageTopbar     the plain top bar the other three start with
 * Sign-in screens use MpAuth + MpAuthCard (tpl-prijava).
 */
export { default as PageAnalytics } from './PageAnalytics.vue'
export { default as PageDashboard } from './PageDashboard.vue'
export { default as PageDetail } from './PageDetail.vue'
export { default as PageFeed } from './PageFeed.vue'
export { default as PageTopbar } from './PageTopbar.vue'
