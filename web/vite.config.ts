import { readFileSync } from 'node:fs'
import { fileURLToPath, URL } from 'node:url'
import { defineConfig, type Plugin } from 'vite'
import vue from '@vitejs/plugin-vue'
import tailwindcss from '@tailwindcss/vite'
import { BRAND_NAME } from './src/brand'
import { mpIcons } from './build/icons'
import { mpBrandHead } from './build/brand'

// index.html carries %BRAND%, so the name lives only in src/brand.ts (and APP_NAME on the API).
const brand = (): Plugin => ({
  name: 'mp-brand',
  transformIndexHtml: (html) => html.replaceAll('%BRAND%', BRAND_NAME),
})

const root = fileURLToPath(new URL('.', import.meta.url))
// The theme (tokens, mp- components, fonts, chart presets) lives beside web/ in theme/.
const themeRoot = fileURLToPath(new URL('../theme', import.meta.url))

// The stack (./mp up) serves the API on this machine, at the port mp.env names; `npm run dev`
// proxies to it.
function stackPort(): string {
  try {
    return /^MP_HTTP_PORT=(\d+)$/m.exec(readFileSync(new URL('../mp.env', import.meta.url), 'utf8'))?.[1] ?? '8095'
  } catch {
    return '8095'
  }
}
const api = `http://127.0.0.1:${stackPort()}`

export default defineConfig({
  plugins: [vue(), tailwindcss(), brand(), mpIcons({ root, themeRoot }), mpBrandHead({ themeRoot })],
  // vue-i18n esm-bundler feature flags: Composition API only, no devtools in production
  define: {
    __VUE_I18N_FULL_INSTALL__: true,
    __VUE_I18N_LEGACY_API__: false,
    __INTLIFY_PROD_DEVTOOLS__: false,
  },
  resolve: {
    alias: {
      '@': fileURLToPath(new URL('./src', import.meta.url)),
      '@theme': themeRoot,
    },
  },
  server: {
    host: '127.0.0.1',
    port: 5173,
    proxy: { '/api': api, '/sanctum': api, '/up': api },
    // the theme's CSS, fonts and chart presets are read from ../theme
    fs: { allow: [root, themeRoot] },
  },
  build: {
    outDir: 'dist',
    // empties dist/ in place; the directory itself must survive (mp-nginx bind-mounts it)
    emptyOutDir: true,
    assetsDir: 'assets',
    sourcemap: false,
    // ECharts (charts.ts) and MapLibre load lazily, in their own chunks, only on screens that draw
    chunkSizeWarningLimit: 1100,
  },
})
