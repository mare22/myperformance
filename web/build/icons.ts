import { existsSync, readFileSync } from 'node:fs'
import { join, resolve } from 'node:path'
import type { Plugin } from 'vite'

/**
 * The Phosphor sprite, built at build time from the icons the app uses.
 *
 * The list is `src/components/ui/icons.ts` (ICONS): every `MpIcon` name is typed against it, so an
 * icon the app draws is in the sprite, and an icon missing from Phosphor fails the build. The
 * sprite (one `<symbol id="ph-<weight>-<name>">` per icon, the format of theme/scripts/lib.mjs
 * buildSprite) and the brand sprite (theme/brand/sprite.svg: #mp-mark, #mp-word-*) are pasted once
 * at the top of <body> in index.html - nothing is fetched at run time, nothing comes from a CDN.
 */

const WEIGHTS = ['thin', 'light', 'regular', 'bold', 'fill', 'duotone'] as const
const ICON_RE = /'((?:thin|light|regular|bold|fill|duotone)-[a-z0-9]+(?:-[a-z0-9]+)*)'/g

function readIconList(registryFile: string): string[] {
  const source = readFileSync(registryFile, 'utf8')
  const start = source.indexOf('export const ICONS')
  if (start < 0) throw new Error(`[mp-icons] no "export const ICONS" in ${registryFile}`)
  const end = source.indexOf('] as const', start)
  const names = [...source.slice(start, end).matchAll(ICON_RE)].map((m) => m[1]!)
  return [...new Set(names)].sort()
}

function buildSprite(names: string[], phosphorAssets: string): string {
  const symbols: string[] = []
  const missing: string[] = []
  for (const key of names) {
    const i = key.indexOf('-')
    const weight = key.slice(0, i) as (typeof WEIGHTS)[number]
    const name = key.slice(i + 1)
    const file = join(phosphorAssets, weight, weight === 'regular' ? `${name}.svg` : `${name}-${weight}.svg`)
    if (!existsSync(file)) {
      missing.push(key)
      continue
    }
    const inner = readFileSync(file, 'utf8')
      .replace(/^[\s\S]*?<svg[^>]*>/, '')
      .replace(/<\/svg>\s*$/, '')
    symbols.push(`<symbol id="ph-${key}" viewBox="0 0 256 256">${inner}</symbol>`)
  }
  if (missing.length) throw new Error(`[mp-icons] not in @phosphor-icons/core: ${missing.join(', ')}`)
  // 0x0 and absolutely positioned, not display:none: Safari/Firefox do not resolve a gradient or
  // filter defined inside a hidden SVG.
  return `<svg xmlns="http://www.w3.org/2000/svg" width="0" height="0" style="position:absolute;overflow:hidden" aria-hidden="true" focusable="false">${symbols.join('')}</svg>`
}

export function mpIcons(options: { root: string; themeRoot: string }): Plugin {
  const registry = resolve(options.root, 'src/components/ui/icons.ts')
  const phosphor = resolve(options.root, 'node_modules/@phosphor-icons/core/assets')
  const brand = resolve(options.themeRoot, 'brand/sprite.svg')

  return {
    name: 'mp-icons',
    configureServer(server) {
      // dev: a new icon in the list reloads the page with a fresh sprite
      server.watcher.add(registry)
      server.watcher.on('change', (file) => {
        if (resolve(file) === registry) server.ws.send({ type: 'full-reload' })
      })
    },
    transformIndexHtml: {
      order: 'pre',
      handler(html) {
        const sprite = buildSprite(readIconList(registry), phosphor)
        const brandSprite = existsSync(brand) ? readFileSync(brand, 'utf8').trim() : ''
        return html.replace(/<body([^>]*)>/, `<body$1>\n    ${brandSprite}\n    ${sprite}`)
      },
    },
  }
}
