import { readFileSync } from 'node:fs'
import { resolve } from 'node:path'
import type { Plugin } from 'vite'

/**
 * The brand's head: favicons and the touch icon
 * from theme/brand, copied into the build under /brand/, and the browser's theme colour read from
 * the theme's tokens (`--color-ink-0`, the canvas) - so web/ holds no colour literal.
 */
const FILES = ['favicon.svg', 'favicon-32.png', 'app-icon-180.png', 'app-icon-192.png', 'app-icon-512.png', 'app-icon-maskable-512.png']

function canvasColour(themeRoot: string): string {
  const tokens = readFileSync(resolve(themeRoot, 'src/tokens.css'), 'utf8')
  const match = /--color-ink-0:\s*(#[0-9a-fA-F]{3,8})/.exec(tokens)
  if (!match) throw new Error('[mp-brand-head] --color-ink-0 not found in theme/src/tokens.css')
  return match[1]!
}

export function mpBrandHead(options: { themeRoot: string }): Plugin {
  const brand = resolve(options.themeRoot, 'brand')
  return {
    name: 'mp-brand-head',
    configureServer(server) {
      server.middlewares.use((req, res, next) => {
        const name = req.url?.startsWith('/brand/') ? req.url.slice(7).split('?')[0] : undefined
        if (!name || !FILES.includes(name)) return next()
        res.setHeader('Content-Type', name.endsWith('.svg') ? 'image/svg+xml' : 'image/png')
        res.end(readFileSync(resolve(brand, name)))
      })
    },
    generateBundle() {
      for (const name of FILES) this.emitFile({ type: 'asset', fileName: `brand/${name}`, source: readFileSync(resolve(brand, name)) })
    },
    transformIndexHtml() {
      return [
        { tag: 'link', attrs: { rel: 'icon', href: '/brand/favicon.svg', type: 'image/svg+xml' }, injectTo: 'head' },
        { tag: 'link', attrs: { rel: 'icon', href: '/brand/favicon-32.png', sizes: '32x32', type: 'image/png' }, injectTo: 'head' },
        { tag: 'link', attrs: { rel: 'apple-touch-icon', href: '/brand/app-icon-180.png' }, injectTo: 'head' },
        { tag: 'meta', attrs: { name: 'theme-color', content: canvasColour(options.themeRoot) }, injectTo: 'head' },
      ]
    },
  }
}
