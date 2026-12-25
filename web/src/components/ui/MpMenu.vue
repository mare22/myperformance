<script setup lang="ts">
import { nextTick, onBeforeUnmount, ref, watch } from 'vue'
import { rove } from './exerciseLayout'

/**
 * theme: `.mp-menu` (overlays.css) - a menu that opens over the page beside the button it belongs
 * to, with MpMenuItem rows in the slot. v-model:open; `label` is its accessible name, `trigger` the
 * button's element. `size="lg"`: 48 px rows with any pointer (the exercise editor). It is placed by
 * its container (`.mp-exercise`) or with `data-anchored` / `data-side` (theme, overlays.css).
 * Opening scrolls it into view and gives the focus to the chosen row, else the first; the arrow
 * keys, Home and End move. A tap on a row, Escape and Tab close it and give the focus back to the
 * button; so does a tap outside, which keeps the focus where it lands.
 */
const props = defineProps<{ label: string; trigger?: HTMLElement | null; size?: 'lg' }>()
const open = defineModel<boolean>('open', { default: false })
const menu = ref<HTMLElement | null>(null)

const rows = () => [...(menu.value?.querySelectorAll<HTMLButtonElement>('[role^="menuitem"]') ?? [])]

function close(): void {
  open.value = false
  props.trigger?.focus({ preventScroll: true })
}
function onKey(event: KeyboardEvent): void {
  if (event.key === 'Escape') {
    event.preventDefault()
    event.stopPropagation() // the editor under the menu listens to Escape too
    close()
  } else if (event.key === 'Tab') {
    close()
  } else {
    const items = rows()
    const next = rove(event.key, items.indexOf(document.activeElement as HTMLButtonElement), items.map((item) => !item.disabled))
    if (next === null) return
    event.preventDefault()
    items[next]?.focus()
  }
}
function onPick(event: MouseEvent): void {
  if ((event.target as Element).closest('[role^="menuitem"]')) close()
}
function onOutside(event: PointerEvent): void {
  const target = event.target as Node
  if (!menu.value?.contains(target) && !props.trigger?.contains(target)) open.value = false
}

watch(
  open,
  async (isOpen) => {
    document.removeEventListener('pointerdown', onOutside, true)
    if (!isOpen) return
    document.addEventListener('pointerdown', onOutside, true)
    await nextTick()
    const items = rows()
    const chosen = items.find((item) => item.ariaChecked === 'true' && !item.disabled)
    ;(chosen ?? items.find((item) => !item.disabled))?.focus({ preventScroll: true })
    menu.value?.scrollIntoView({ block: 'nearest' })
  },
  { immediate: true },
)
onBeforeUnmount(() => document.removeEventListener('pointerdown', onOutside, true))
</script>

<template>
  <div v-if="open" ref="menu" class="mp-menu" role="menu" :aria-label="label" :data-size="size" @keydown="onKey" @click="onPick"><slot /></div>
</template>
