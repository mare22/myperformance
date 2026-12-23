<script setup lang="ts">
import { onBeforeUnmount, onMounted, ref, shallowRef, watch } from 'vue'
import type { GeoJSONSource, Map as MapLibreMap } from 'maplibre-gl'
import { BASEMAP_MAX_ZOOM, basemapColors, basemapStyle, registerBasemap } from '../../../lib/basemap'

/**
 * The MapLibre canvas inside MpMap's `ground` slot: the app's own basemap (self-hosted PMTiles,
 * signed-in only; lib/basemap.ts) with the route drawn as map layers in the theme's route colour,
 * the start and the finish, and a marker that follows the charts' pointer (`marker`). Colours come
 * from the theme's `.mp-map` classes (basemapColors), never from here.
 *
 * `interactive` false = inert: no handler is on and the canvas takes no pointer, so a finger on the
 * map scrolls the page (the phone default, behind the screen's toggle). Wheel zoom is never on: a
 * wheel scrolls the page; zoom is the +/- buttons, a double click or a pinch once unlocked.
 * Emits `failed` when WebGL is not there, so the screen can fall back to the SVG. An install
 * without a basemap archive (`basemap` false) draws the same route on the plain ground.
 */
const props = defineProps<{
  track: Array<[number, number]>
  bounds: [number, number, number, number] | null
  basemap: boolean
  marker?: [number, number] | null
  interactive: boolean
  /** room at the bottom for what sits over the map (the glass card of numbers, the map buttons):
   *  MpMap's measured `overlay-size` plus a gutter; a change refits until the user moves the map */
  padBottom?: number
}>()
const emit = defineEmits<{ failed: [] }>()

const container = ref<HTMLElement | null>(null)
const map = shallowRef<MapLibreMap | null>(null)
let ready = false
let disposed = false
/** the user panned or zoomed: a later overlay resize no longer moves the view under them */
let moved = false

const lngLat = (p: [number, number]): [number, number] => [p[1], p[0]]
const TOP = 36
/** never more padding than the canvas has (MapLibre refuses the fit): at least 80 px stay for the route */
const padding = () => {
  const h = container.value?.clientHeight ?? 0
  const bottom = props.padBottom ?? 56
  return { top: TOP, bottom: h > 0 ? Math.max(0, Math.min(bottom, h - TOP - 80)) : bottom, left: 28, right: 28 }
}

function fit(animate = true): void {
  const m = map.value
  if (!m) return
  const b = props.bounds
  const box: [[number, number], [number, number]] = b
    ? [[b[0], b[1]], [b[2], b[3]]]
    : boundsOf(props.track)
  m.fitBounds(box, { padding: padding(), animate, maxZoom: 16 })
}
function boundsOf(track: Array<[number, number]>): [[number, number], [number, number]] {
  let w = Infinity
  let s = Infinity
  let e = -Infinity
  let n = -Infinity
  for (const [lat, lon] of track) {
    w = Math.min(w, lon)
    e = Math.max(e, lon)
    s = Math.min(s, lat)
    n = Math.max(n, lat)
  }
  return [[w, s], [e, n]]
}

function setInteractive(on: boolean): void {
  const m = map.value
  if (!m) return
  const handlers = [m.dragPan, m.touchZoomRotate, m.doubleClickZoom, m.keyboard, m.boxZoom]
  for (const h of handlers) {
    if (on) h.enable()
    else h.disable()
  }
  m.scrollZoom.disable()
  m.dragRotate.disable()
  m.touchPitch.disable()
  m.touchZoomRotate.disableRotation()
}

function point(p: [number, number] | null | undefined) {
  return {
    type: 'FeatureCollection' as const,
    features: p ? [{ type: 'Feature' as const, properties: {}, geometry: { type: 'Point' as const, coordinates: lngLat(p) } }] : [],
  }
}

onMounted(async () => {
  if (!container.value || props.track.length < 2) return
  try {
    const maplibre = await import('maplibre-gl')
    await import('maplibre-gl/dist/maplibre-gl.css')
    await registerBasemap(maplibre)
    if (disposed || !container.value) return
    const colors = basemapColors(container.value)
    const m = new maplibre.Map({
      container: container.value,
      style: basemapStyle({ colors, tiles: props.basemap }),
      attributionControl: false,
      maxZoom: BASEMAP_MAX_ZOOM,
      dragRotate: false,
      pitchWithRotate: false,
      touchPitch: false,
      scrollZoom: false,
      fadeDuration: 0,
      bounds: props.bounds ? [[props.bounds[0], props.bounds[1]], [props.bounds[2], props.bounds[3]]] : boundsOf(props.track),
      fitBoundsOptions: { padding: padding(), maxZoom: 16 },
    })
    map.value = m
    setInteractive(props.interactive)
    // a move with an originalEvent is the user's (fitBounds has none)
    const touched = (e: { originalEvent?: unknown }) => {
      if (e.originalEvent) moved = true
    }
    m.on('dragstart', touched)
    m.on('zoomstart', touched)
    m.on('error', (e) => {
      // a tile that fails is a hole in the ground; only a map that never loaded is a failure
      if (!ready) {
        console.warn('map:', e.error?.message ?? e)
      }
    })
    m.on('load', () => {
      ready = true
      const line = { type: 'Feature' as const, properties: {}, geometry: { type: 'LineString' as const, coordinates: props.track.map(lngLat) } }
      m.addSource('route', { type: 'geojson', data: line })
      m.addSource('ends', {
        type: 'geojson',
        data: {
          type: 'FeatureCollection',
          features: [
            { type: 'Feature', properties: { end: 0 }, geometry: { type: 'Point', coordinates: lngLat(props.track[0]!) } },
            { type: 'Feature', properties: { end: 1 }, geometry: { type: 'Point', coordinates: lngLat(props.track[props.track.length - 1]!) } },
          ],
        },
      })
      m.addSource('marker', { type: 'geojson', data: point(props.marker) })
      const layout = { 'line-cap': 'round' as const, 'line-join': 'round' as const }
      m.addLayer({ id: 'route-glow', type: 'line', source: 'route', layout, paint: { 'line-color': colors.route, 'line-width': 10, 'line-opacity': 0.16, 'line-blur': 2 } })
      m.addLayer({ id: 'route', type: 'line', source: 'route', layout, paint: { 'line-color': colors.route, 'line-width': 3 } })
      m.addLayer({
        id: 'ends',
        type: 'circle',
        source: 'ends',
        paint: {
          'circle-radius': 5,
          'circle-color': ['case', ['==', ['get', 'end'], 1], colors.route, colors.land],
          'circle-stroke-color': ['case', ['==', ['get', 'end'], 1], colors.land, colors.route],
          'circle-stroke-width': 2.5,
        },
      })
      m.addLayer({ id: 'marker-halo', type: 'circle', source: 'marker', paint: { 'circle-radius': 13, 'circle-color': colors.route, 'circle-opacity': 0.22 } })
      m.addLayer({ id: 'marker', type: 'circle', source: 'marker', paint: { 'circle-radius': 6, 'circle-color': colors.route, 'circle-stroke-color': colors.land, 'circle-stroke-width': 2 } })
    })
  } catch (e) {
    console.warn('map:', e instanceof Error ? e.message : e)
    emit('failed')
  }
})

watch(
  () => props.marker,
  (p) => {
    const src = ready ? (map.value?.getSource('marker') as GeoJSONSource | undefined) : undefined
    src?.setData(point(p))
  },
)
watch(
  () => props.interactive,
  (on) => setInteractive(on),
)
// the overlay grew or shrank (a resize, the glass card wrapping onto a second row): fit again,
// unless the user has moved the map
watch(
  () => props.padBottom,
  () => {
    if (!moved) fit(false)
  },
)

onBeforeUnmount(() => {
  disposed = true
  map.value?.remove()
  map.value = null
})

defineExpose({
  zoomIn: () => {
    moved = true
    map.value?.zoomIn()
  },
  zoomOut: () => {
    moved = true
    map.value?.zoomOut()
  },
  fit: () => {
    moved = false
    fit(true)
  },
})
</script>

<template>
  <!-- MapLibre makes its container position: relative; the outer box is what fills the frame -->
  <div class="absolute inset-0" :class="interactive ? '' : 'pointer-events-none'">
    <div ref="container" class="w-full h-full" />
  </div>
</template>
