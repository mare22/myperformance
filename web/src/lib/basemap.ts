/**
 * The basemap under an activity's route: a MapLibre style over the app's own PMTiles archive
 * (Protomaps basemap v4 schema, © OpenStreetMap contributors, ODbL), served to signed-in users only
 * from GET /api/v1/tiles/basemap.pmtiles with Range requests (api/config/maps.php). The browser
 * asks nothing of a third party: no tile server, no glyphs (no text layers), no sprite. A tile
 * request is a coordinate and routes start at home.
 *
 * The colours are not chosen here. They are read at runtime from the theme's own `.mp-map`
 * classes (theme/src/components/sport.css: `.mp-map` ground, `__water`, `__park`, `__street`,
 * `__path`), so the canvas matches the SVG ground of the showcase and follows any token change.
 * A probe element with those classes is measured once per call; the browser resolves the
 * tokens and the color-mix() recipes, and a 1 px canvas turns each result into rgba() that
 * MapLibre can parse.
 *
 *   const maplibre = await import('maplibre-gl')       // lazily, only on screens that draw a map
 *   await registerBasemap(maplibre)                    // worker URL + pmtiles:// (once per page)
 *   new maplibre.Map({ container, style: basemapStyle(), attributionControl: false, ... })
 *
 * Draw BASEMAP_ATTRIBUTION visibly next to the map (an ODbL condition), e.g. in `.mp-map__attrib`.
 */
import type { MapOptions, addProtocol, setWorkerUrl } from 'maplibre-gl'
// MapLibre 6 finds its worker next to its own module at run time, which a bundle breaks: Vite
// copies the (self-contained) worker file into assets/ and MapLibre is told where it is.
import maplibreWorkerUrl from 'maplibre-gl/dist/maplibre-gl-worker.mjs?url'

type Style = Exclude<MapOptions['style'], string | undefined>
type Layer = Style['layers'][number]

/** The archive (same origin; cookies ride along, Sanctum knows the page by its Referer). */
const BASEMAP_URL = '/api/v1/tiles/basemap.pmtiles'
/** The archive holds zoom 0-15; MapLibre over-zooms beyond that. */
const BASEMAP_MAX_DATA_ZOOM = 15
/** A few steps of over-zoom stay sharp; past that every tile is one flat colour. */
export const BASEMAP_MAX_ZOOM = 18
export const BASEMAP_ATTRIBUTION = '© OpenStreetMap'

export interface BasemapColors {
  land: string
  water: string
  waterLine: string
  park: string
  street: string
  streetMajor: string
  building: string
  /** The route's own colour (`.mp-map__path`), for a route drawn as a map layer. */
  route: string
}

/** Any CSS colour the browser understands -> "rgba(r, g, b, a)" (MapLibre parses only CSS3 forms). */
function toRgba(css: string, ctx: CanvasRenderingContext2D | null): string {
  if (!ctx) return css
  ctx.clearRect(0, 0, 1, 1)
  ctx.fillStyle = 'transparent'
  ctx.fillStyle = css
  ctx.fillRect(0, 0, 1, 1)
  const [r = 0, g = 0, b = 0, a = 0] = ctx.getImageData(0, 0, 1, 1).data
  return `rgba(${r}, ${g}, ${b}, ${Math.round((a / 255) * 1000) / 1000})`
}

/**
 * The map colours as the theme draws `.mp-map` now. Call it again after a theme change (the
 * result is a snapshot).
 */
export function basemapColors(host: HTMLElement = document.body): BasemapColors {
  const svgNs = 'http://www.w3.org/2000/svg'
  const probe = document.createElement('div')
  probe.className = 'mp-map'
  probe.setAttribute('aria-hidden', 'true')
  // the probe is measured, never seen: CSSOM, not a style attribute (CSP-neutral)
  Object.assign(probe.style, { position: 'absolute', visibility: 'hidden', pointerEvents: 'none', width: '0', height: '0', overflow: 'hidden' })
  const ground = document.createElementNS(svgNs, 'svg')
  ground.setAttribute('class', 'mp-map__ground')
  const path = (cls: string, size?: string): SVGPathElement => {
    const p = document.createElementNS(svgNs, 'path')
    p.setAttribute('class', cls)
    if (size) p.setAttribute('data-size', size)
    return p
  }
  const water = path('mp-map__water')
  const park = path('mp-map__park')
  const street = path('mp-map__street')
  const major = path('mp-map__street', 'major')
  ground.append(water, park, street, major)
  const routeSvg = document.createElementNS(svgNs, 'svg')
  routeSvg.setAttribute('class', 'mp-map__route')
  const route = path('mp-map__path')
  routeSvg.append(route)
  probe.append(ground, routeSvg)
  host.append(probe)
  try {
    const canvas = document.createElement('canvas')
    canvas.width = 1
    canvas.height = 1
    const ctx = canvas.getContext('2d', { willReadFrequently: true })
    const css = (el: Element, prop: 'fill' | 'stroke' | 'backgroundColor') => toRgba(getComputedStyle(el)[prop], ctx)
    const streetColor = css(street, 'stroke')
    return {
      land: css(probe, 'backgroundColor'),
      water: css(water, 'fill'),
      waterLine: css(water, 'stroke'),
      park: css(park, 'fill'),
      street: streetColor,
      streetMajor: css(major, 'stroke'),
      building: streetColor,
      route: css(route, 'stroke'),
    }
  } finally {
    probe.remove()
  }
}

/** Width by zoom, linear between stops. */
const widths = (...stops: Array<[number, number]>) => ['interpolate', ['linear'], ['zoom'], ...stops.flat()] as unknown as number

/**
 * The MapLibre style: land, parks and woods, water, buildings and roads; no labels (no glyphs to
 * fetch), no boundaries, no POIs. The source is the pmtiles:// protocol (registerBasemap).
 * `tiles: false` (an install without an archive): the plain ground only, and nothing is fetched.
 */
export function basemapStyle(options: { url?: string; colors?: BasemapColors; tiles?: boolean } = {}): Style {
  const c = options.colors ?? basemapColors()
  if (options.tiles === false) {
    return { version: 8, sources: {}, layers: [{ id: 'background', type: 'background', paint: { 'background-color': c.land } }] }
  }
  const url = new URL(options.url ?? BASEMAP_URL, window.location.origin).href
  const src = 'basemap'
  const polygon = ['==', ['geometry-type'], 'Polygon']
  const line = ['==', ['geometry-type'], 'LineString']
  const kind = (...kinds: string[]) => ['in', ['get', 'kind'], ['literal', kinds]]

  const layers = [
    { id: 'background', type: 'background', paint: { 'background-color': c.land } },
    { id: 'earth', type: 'fill', source: src, 'source-layer': 'earth', filter: polygon, paint: { 'fill-color': c.land } },
    {
      id: 'landcover', type: 'fill', source: src, 'source-layer': 'landcover',
      filter: kind('forest', 'grassland', 'scrub', 'farmland'), paint: { 'fill-color': c.park, 'fill-opacity': 0.6 },
    },
    {
      id: 'parks', type: 'fill', source: src, 'source-layer': 'landuse',
      filter: ['all', polygon, kind('park', 'forest', 'wood', 'nature_reserve', 'national_park', 'protected_area', 'grass', 'garden',
        'meadow', 'scrub', 'golf_course', 'cemetery', 'recreation_ground', 'playground', 'village_green', 'allotments', 'pitch')],
      paint: { 'fill-color': c.park },
    },
    { id: 'water', type: 'fill', source: src, 'source-layer': 'water', filter: polygon, paint: { 'fill-color': c.water, 'fill-outline-color': c.waterLine } },
    {
      id: 'waterways', type: 'line', source: src, 'source-layer': 'water', filter: line,
      paint: { 'line-color': c.waterLine, 'line-width': widths([9, 0.5], [14, 1.5], [18, 4]) },
    },
    { id: 'buildings', type: 'fill', source: src, 'source-layer': 'buildings', minzoom: 14, filter: polygon, paint: { 'fill-color': c.building } },
    {
      id: 'paths', type: 'line', source: src, 'source-layer': 'roads', minzoom: 13, filter: ['all', line, kind('path')],
      layout: { 'line-cap': 'round' }, paint: { 'line-color': c.street, 'line-width': widths([13, 0.5], [16, 1.2], [18, 2]), 'line-dasharray': [2, 1.5] },
    },
    {
      id: 'streets', type: 'line', source: src, 'source-layer': 'roads', filter: ['all', line, kind('minor_road', 'other')],
      layout: { 'line-cap': 'round', 'line-join': 'round' }, paint: { 'line-color': c.street, 'line-width': widths([11, 0.4], [14, 1.2], [16, 3], [18, 8]) },
    },
    {
      id: 'rail', type: 'line', source: src, 'source-layer': 'roads', minzoom: 11, filter: ['all', line, kind('rail')],
      paint: { 'line-color': c.street, 'line-width': widths([11, 0.5], [16, 1.5]), 'line-dasharray': [3, 2] },
    },
    {
      id: 'roads', type: 'line', source: src, 'source-layer': 'roads', filter: ['all', line, kind('major_road', 'highway')],
      layout: { 'line-cap': 'round', 'line-join': 'round' }, paint: { 'line-color': c.streetMajor, 'line-width': widths([7, 0.5], [12, 1.4], [15, 3.5], [18, 12]) },
    },
  ] as unknown as Layer[]

  return {
    version: 8,
    sources: {
      [src]: { type: 'vector', url: `pmtiles://${url}`, attribution: BASEMAP_ATTRIBUTION, maxzoom: BASEMAP_MAX_DATA_ZOOM },
    },
    layers,
  }
}

let registered: Promise<void> | null = null

/**
 * Prepare MapLibre once per page: its worker's bundled URL (same origin: CSP worker-src 'self')
 * and the pmtiles:// protocol.
 */
export function registerBasemap(maplibre: { addProtocol: typeof addProtocol; setWorkerUrl: typeof setWorkerUrl }): Promise<void> {
  registered ??= import('pmtiles').then(({ Protocol }) => {
    maplibre.setWorkerUrl(new URL(maplibreWorkerUrl, window.location.href).href)
    const protocol = new Protocol()
    maplibre.addProtocol('pmtiles', protocol.tile)
  })
  return registered
}
