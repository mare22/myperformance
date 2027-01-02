import { computed, onBeforeUnmount, shallowReactive, watch, type Ref } from 'vue'

/**
 * Where the toasts stand. MpToastStack draws them at the foot of the screen, which an open sheet
 * covers; so every open sheet offers a place of its own (`.mp-sheet__toasts`), the stack moves into
 * the one opened last and goes back when it closes. In the sheet a toast is also within reach of Tab
 * and of a screen reader, which an open dialog keeps to itself.
 */
const hosts = shallowReactive<HTMLElement[]>([])

/** the place in the sheet on top; null = no sheet is open */
export const toastHost = computed<HTMLElement | null>(() => hosts[hosts.length - 1] ?? null)

function drop(el: HTMLElement | null | undefined): void {
  const i = el ? hosts.indexOf(el) : -1
  if (i >= 0) hosts.splice(i, 1)
}

/** `el` is there only while its sheet is open. */
export function useToastHost(el: Ref<HTMLElement | null>): void {
  watch(el, (now, before) => {
    drop(before)
    if (now) hosts.push(now)
  })
  onBeforeUnmount(() => drop(el.value))
}
