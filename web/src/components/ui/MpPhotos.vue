<script setup lang="ts">
import { useI18n } from 'vue-i18n'
import MpIcon from './MpIcon.vue'
import type { PhotoTile } from './types'

/**
 * theme: `.mp-photos` (sport.css) - the pictures of a meal as squares: the dish, or a nutrition
 * label (`kind="food_label"`: an accent frame, and in a small strip a mark in the corner).
 * `size="sm"`: the strip under a meal in the day, only to look. `removable` adds the remove dot
 * (28 px on a 44 px hit; emits `remove` with the key), `kindToggle` the 44 px row under each square
 * that says what it is and switches it (emits `kind`), `addLabel` the dashed add tile: a `<label>`
 * holding a `type="file"` input (`accept="image/*" multiple`: an iPhone offers the camera or the
 * library), emits `files` with what was picked. A tap on a square emits `open` with its index; on a
 * failed one, `retry` with its key. Words: `ui.photos.*`.
 */
const props = withDefaults(
  defineProps<{
    items: PhotoTile[]
    label: string
    size?: 'sm'
    removable?: boolean
    kindToggle?: boolean
    addLabel?: string
    addDisabled?: boolean
    accept?: string
    multiple?: boolean
  }>(),
  { accept: 'image/*', multiple: true },
)
const emit = defineEmits<{ open: [index: number]; remove: [key: string | number]; kind: [key: string | number]; retry: [key: string | number]; files: [files: File[]] }>()
const { t } = useI18n()

function openLabel(tile: PhotoTile, i: number): string {
  const n = i + 1
  if (tile.state === 'failed') return t('ui.photos.retry', { n })
  const base = t('ui.photos.open', { n, total: props.items.length })
  return tile.kind === 'food_label' ? `${base} (${t('ui.photos.kind.food_label').toLowerCase()})` : base
}
function kindLabel(tile: PhotoTile, i: number): string {
  return t(tile.kind === 'food_label' ? 'ui.photos.kindIsLabel' : 'ui.photos.kindIsMeal', { n: i + 1 })
}
function tap(tile: PhotoTile, i: number): void {
  if (tile.state === 'failed') emit('retry', tile.key)
  else emit('open', i)
}
function picked(event: Event): void {
  const input = event.target as HTMLInputElement
  const files = [...(input.files ?? [])]
  input.value = ''
  if (files.length) emit('files', files)
}
</script>

<template>
  <ul class="mp-photos" :data-size="size" :aria-label="label">
    <li
      v-for="(tile, i) in items"
      :key="tile.key"
      class="mp-photos__item"
      :data-kind="tile.kind === 'food_label' ? 'food_label' : undefined"
      :data-state="tile.state"
      :style="tile.state === 'uploading' ? { '--mp-progress': String(Math.max(0, Math.min(1, tile.progress ?? 0))) } : undefined"
    >
      <button class="mp-photos__open" type="button" :aria-label="openLabel(tile, i)" @click="tap(tile, i)">
        <img v-if="tile.src" class="mp-photos__img" :src="tile.src" alt="" loading="lazy" decoding="async" draggable="false" />
      </button>
      <span v-if="size === 'sm' && tile.kind === 'food_label'" class="mp-photos__badge"><MpIcon name="regular-receipt" /></span>
      <span
        v-if="tile.state === 'uploading'"
        class="mp-photos__status"
        role="progressbar"
        :aria-label="t('ui.photos.uploading')"
        aria-valuemin="0"
        aria-valuemax="100"
        :aria-valuenow="Math.round((tile.progress ?? 0) * 100)"
      />
      <span v-else-if="tile.state === 'failed'" class="mp-photos__status"><MpIcon name="regular-arrow-clockwise" /></span>
      <button v-if="removable" class="mp-photos__remove" type="button" :aria-label="t('ui.photos.remove', { n: i + 1 })" @click="emit('remove', tile.key)"><MpIcon name="bold-x" /></button>
      <button
        v-if="kindToggle"
        class="mp-photos__kind"
        type="button"
        :data-kind="tile.kind === 'food_label' ? 'food_label' : 'meal'"
        :aria-label="kindLabel(tile, i)"
        @click="emit('kind', tile.key)"
      >
        <MpIcon :name="tile.kind === 'food_label' ? 'regular-receipt' : 'regular-bowl-food'" /><span>{{ t(tile.kind === 'food_label' ? 'ui.photos.kind.food_label' : 'ui.photos.kind.meal') }}</span>
      </button>
    </li>
    <li v-if="addLabel">
      <label class="mp-photos__add" :aria-disabled="addDisabled ? 'true' : undefined">
        <input class="mp-photos__input" type="file" :accept="accept" :multiple="multiple" :disabled="addDisabled" @change="picked" />
        <MpIcon name="regular-camera-plus" />{{ addLabel }}
      </label>
    </li>
  </ul>
</template>
