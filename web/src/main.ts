import { createApp } from 'vue'
import { createPinia } from 'pinia'
import { VueQueryPlugin } from '@tanstack/vue-query'
import App from './App.vue'
import { router } from './router'
import { i18n } from './i18n'
import { queryClient } from './api/queryClient'
import { startOutbox } from './lib/useOutbox'
// the theme (theme/src/app.css) and nothing else
import './styles/app.css'

createApp(App)
  .use(createPinia())
  .use(i18n)
  .use(router)
  .use(VueQueryPlugin, { queryClient })
  .mount('#app')

// writes kept offline (food, sets) go out at launch, on reconnect and back in the front
startOutbox()
