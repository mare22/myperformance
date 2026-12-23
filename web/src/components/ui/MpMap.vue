<script setup lang="ts">
import { onBeforeUnmount, ref, watch } from 'vue'

/**
 * theme: `.mp-map` (sport.css) - the route hero of one activity. The ground is the app's own (slot
 * `ground`: a MapLibre canvas over self-hosted PMTiles, an <img> of our tiles, or nothing - never a
 * third-party tile server, a route starts at home); the route layer stays SVG (`route`: path data in
 * `viewBox`, km marks, start/end) so the strokes scale. Slot `overlay` (badges or a glass card) sits
 * at the bottom (`overlaySide="top"` for the top). `attribution` names the tiles.
 * `overlay-size` reports, on every resize, how many px of the map's height the overlay covers from
 * its side (0 without one), so a ground can keep the route out from under it (fit padding).
 */
const props = defineProps<{
  h?: 'sm' | 'md' | 'lg' | 'xl'
  variant?: 'bleed'
  viewBox?: string
  route?: {
    d: string
    tone?: string
    start?: [number, number]
    end?: [number, number]
    kms?: Array<{ x: number; y: number; label: string; fastest?: boolean }>
  }
  overlaySide?: 'top'
  attribution?: string
}>()
const emit = defineEmits<{ 'overlay-size': [px: number] }>()

const root = ref<HTMLElement | null>(null)
const overlay = ref<HTMLElement | null>(null)
let observer: ResizeObserver | null = null
function measure(): void {
  const box = root.value?.getBoundingClientRect()
  const o = overlay.value?.getBoundingClientRect()
  if (!box || !o || o.height === 0) return emit('overlay-size', 0)
  emit('overlay-size', Math.round(props.overlaySide === 'top' ? o.bottom - box.top : box.bottom - o.top))
}
watch(
  [root, overlay],
  ([r, o]) => {
    observer?.disconnect()
    observer = null
    if (!r || typeof ResizeObserver === 'undefined') return
    observer = new ResizeObserver(measure)
    observer.observe(r)
    if (o) observer.observe(o)
    measure()
  },
  { flush: 'post' },
)
onBeforeUnmount(() => observer?.disconnect())
</script>

<template>
  <div ref="root" class="mp-map" :data-h="h" :data-variant="variant" :data-overlay="overlaySide">
    <slot name="ground" />
    <svg v-if="route" class="mp-map__route" :viewBox="viewBox ?? '0 0 390 260'" preserveAspectRatio="xMidYMid slice" aria-hidden="true">
      <path class="mp-map__path-shadow" :d="route.d" />
      <path class="mp-map__path" :d="route.d" :data-tone="route.tone" />
      <g v-for="km in route.kms ?? []" :key="km.label" class="mp-map__km" :data-state="km.fastest ? 'fastest' : undefined" :transform="`translate(${km.x} ${km.y})`"><circle /><text>{{ km.label }}</text></g>
      <circle v-if="route.start" class="mp-map__start" :cx="route.start[0]" :cy="route.start[1]" />
      <circle v-if="route.end" class="mp-map__end" :cx="route.end[0]" :cy="route.end[1]" />
    </svg>
    <div v-if="$slots.overlay" ref="overlay" class="mp-map__overlay" :data-side="overlaySide"><slot name="overlay" /></div>
    <span v-if="attribution" class="mp-map__attrib">{{ attribution }}</span>
  </div>
</template>
