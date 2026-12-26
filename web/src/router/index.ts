import { createWebHistory } from 'vue-router'
import { BRAND_NAME } from '../brand'
import { i18n } from '../i18n'
import { installAuthGuards } from './guards'
import { routerOver } from './routes'

/** The app's router: the addresses are in routes.ts, who may open which screen in guards.ts. */
export const router = routerOver(createWebHistory())

installAuthGuards(router)

router.afterEach((to) => {
  const key = to.meta.titleKey
  document.title = key ? `${i18n.global.t(key)} · ${BRAND_NAME}` : BRAND_NAME
})
