<script setup lang="ts">
import { computed, onBeforeUnmount, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import MpButton from './MpButton.vue'
import MpIcon from './MpIcon.vue'
import type { ViewerPhoto } from './types'
import { useOverlay } from './useOverlay'

/**
 * theme: `.mp-viewer` (overlays.css) - pictures full screen, one at a time. A photo is never
 * opened as a raw file: the installed app has no back button, so it opens here and closes here.
 * v-model:open, v-model:index. The bar: the position, the picture's `caption` (a nutrition label's
 * in the accent), close. Prev/next on the edges (none for one picture), ← → on a keyboard, a
 * horizontal swipe on touch (the stage keeps pinch-zoom). Escape closes this viewer only, also
 * above a sheet. Slot `actions` (`{ photo, index }`): buttons under the picture.
 */
const props = defineProps<{ photos: ViewerPhoto[]; label: string }>()
const open = defineModel<boolean>('open', { default: false })
const index = defineModel<number>('index', { default: 0 })
const { t } = useI18n()
const panel = ref<HTMLElement | null>(null)

const count = computed(() => props.photos.length)
const at = computed(() => Math.min(Math.max(0, index.value), Math.max(0, count.value - 1)))
const photo = computed(() => props.photos[at.value] ?? null)
// a viewer whose last picture went (deleted) closes itself
watch(count, (n) => {
  if (open.value && n === 0) open.value = false
  else if (index.value > n - 1) index.value = Math.max(0, n - 1)
})

function go(step: number): void {
  const next = at.value + step
  if (next >= 0 && next < count.value) index.value = next
}

// Escape and the arrows belong to the viewer while it is open, before any sheet under it hears them
// (useOverlay's own Escape is off here: a sheet below would close at the same keypress)
useOverlay(open, panel, () => (open.value = false), () => false)
function onKey(event: KeyboardEvent): void {
  if (event.key === 'Escape') open.value = false
  else if (event.key === 'ArrowLeft') go(-1)
  else if (event.key === 'ArrowRight') go(1)
  else return
  event.preventDefault()
  event.stopImmediatePropagation()
}
watch(
  open,
  (isOpen) => {
    if (isOpen) window.addEventListener('keydown', onKey, true)
    else window.removeEventListener('keydown', onKey, true)
  },
  { immediate: true },
)
onBeforeUnmount(() => window.removeEventListener('keydown', onKey, true))

// a horizontal swipe on the stage moves; a vertical one or a pinch is the browser's
let start: { x: number; y: number; id: number } | null = null
function down(event: PointerEvent): void {
  if (event.pointerType === 'mouse' || !event.isPrimary) return
  start = { x: event.clientX, y: event.clientY, id: event.pointerId }
}
function up(event: PointerEvent): void {
  if (!start || event.pointerId !== start.id) return
  const dx = event.clientX - start.x
  const dy = event.clientY - start.y
  start = null
  if (Math.abs(dx) > 48 && Math.abs(dx) > Math.abs(dy) * 1.5) go(dx < 0 ? 1 : -1)
}
</script>

<template>
  <Teleport to="body">
    <div v-if="open && photo" ref="panel" class="mp-viewer" role="dialog" aria-modal="true" :aria-label="label" tabindex="-1">
      <header class="mp-viewer__bar">
        <span class="mp-viewer__count mp-num">{{ at + 1 }} / {{ count }}</span>
        <span class="mp-viewer__caption" :data-kind="photo.kind === 'food_label' ? 'food_label' : undefined">{{ photo.caption }}</span>
        <MpButton variant="ghost" icon="regular-x" :label="t('ui.close')" @click="open = false" />
      </header>
      <div class="mp-viewer__stage" @pointerdown="down" @pointerup="up" @pointercancel="start = null">
        <img :key="photo.key" class="mp-viewer__img" :src="photo.src" :alt="photo.alt" draggable="false" />
      </div>
      <template v-if="count > 1">
        <button class="mp-viewer__nav" data-dir="prev" type="button" :aria-label="t('ui.viewer.prev')" :disabled="at === 0" @click="go(-1)"><MpIcon name="regular-caret-left" /></button>
        <button class="mp-viewer__nav" data-dir="next" type="button" :aria-label="t('ui.viewer.next')" :disabled="at === count - 1" @click="go(1)"><MpIcon name="regular-caret-right" /></button>
      </template>
      <footer v-if="$slots.actions" class="mp-viewer__actions"><slot name="actions" :photo="photo" :index="at" /></footer>
    </div>
  </Teleport>
</template>
