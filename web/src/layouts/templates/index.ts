/**
 * The page templates: a screen picks one and fills its slots with
 * wrappers and data. They own layout only (Tailwind layout utilities); the look is the theme's.
 *  - PageDashboard  Today (tpl-today)
 *  - PageDetail     one activity / session / meal (tpl-activity)
 *  - PageFeed       lists: activities, foods (tpl-training)
 *  - PageAnalytics  filters + charts: Statistics, Records (tpl-stats)
 *  - PageTopbar     the plain top bar the other three start with
 * Sign-in screens use MpAuth + MpAuthCard (tpl-login).
 */
export { default as PageAnalytics } from './PageAnalytics.vue'
export { default as PageDashboard } from './PageDashboard.vue'
export { default as PageDetail } from './PageDetail.vue'
export { default as PageFeed } from './PageFeed.vue'
export { default as PageTopbar } from './PageTopbar.vue'
