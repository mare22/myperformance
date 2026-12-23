<script setup lang="ts">
import { ref } from 'vue'
import MpIcon from './MpIcon.vue'

/**
 * theme: `.mp-dropzone` (forms.css) - a region that also takes pictures: dropped on it (desktop)
 * or pasted anywhere inside it (a textarea included: the `paste` event bubbles here). While a file
 * is dragged over it, an accent dashed frame says `hint`. Emits `files` with the pictures (the
 * clipboard's files, or its file items); a paste that also carries text keeps the text.
 * `disabled` takes nothing.
 */
const props = defineProps<{ hint: string; disabled?: boolean }>()
const emit = defineEmits<{ files: [files: File[]] }>()
const active = ref(false)
let depth = 0

const PICTURE = /\.(jpe?g|png|webp|gif|heic|heif|avif|bmp|tiff?)$/i

function pictures(data: DataTransfer | null): File[] {
  if (!data) return []
  const out = [...data.files].filter((f) => f.type.startsWith('image/') || (f.type === '' && PICTURE.test(f.name)))
  if (out.length) return out
  for (const item of data.items ?? []) {
    if (item.kind !== 'file' || !item.type.startsWith('image/')) continue
    const file = item.getAsFile()
    if (file) out.push(file)
  }
  return out
}
function carriesFiles(event: DragEvent): boolean {
  return !!event.dataTransfer && [...event.dataTransfer.types].includes('Files')
}

function enter(event: DragEvent): void {
  if (props.disabled || !carriesFiles(event)) return
  event.preventDefault()
  depth++
  active.value = true
}
function over(event: DragEvent): void {
  if (props.disabled || !carriesFiles(event)) return
  event.preventDefault()
  if (event.dataTransfer) event.dataTransfer.dropEffect = 'copy'
}
function leave(): void {
  depth = Math.max(0, depth - 1)
  if (depth === 0) active.value = false
}
function drop(event: DragEvent): void {
  depth = 0
  active.value = false
  if (props.disabled || !carriesFiles(event)) return
  event.preventDefault()
  const files = pictures(event.dataTransfer)
  if (files.length) emit('files', files)
}
function paste(event: ClipboardEvent): void {
  if (props.disabled) return
  const files = pictures(event.clipboardData)
  if (!files.length) return
  // a picture alone: nothing else may land in the field (some browsers paste its file name)
  if (!event.clipboardData?.types.includes('text/plain')) event.preventDefault()
  emit('files', files)
}
</script>

<template>
  <div class="mp-dropzone" :data-state="active ? 'active' : undefined" @dragenter="enter" @dragover="over" @dragleave="leave" @drop="drop" @paste="paste">
    <slot />
    <div class="mp-dropzone__hint" aria-hidden="true"><MpIcon name="duotone-images" />{{ hint }}</div>
  </div>
</template>
