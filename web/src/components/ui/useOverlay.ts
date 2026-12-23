import { nextTick, onBeforeUnmount, watch, type Ref } from 'vue'

/**
 * What every panel (sheet, modal, drawer) does while it is open: Escape closes it, focus moves into
 * it and comes back to whatever had it, Tab stays inside, and the page under it does not scroll.
 */
let locks = 0

export function useOverlay(open: Ref<boolean>, panel: Ref<HTMLElement | null>, close: () => void, dismissible: () => boolean = () => true) {
  let returnTo: HTMLElement | null = null

  function focusables(): HTMLElement[] {
    if (!panel.value) return []
    return [...panel.value.querySelectorAll<HTMLElement>('a[href],button:not([disabled]),input:not([disabled]),select:not([disabled]),textarea:not([disabled]),[tabindex]:not([tabindex="-1"])')]
  }

  function onKey(event: KeyboardEvent): void {
    if (event.key === 'Escape' && dismissible()) {
      event.stopPropagation()
      close()
    } else if (event.key === 'Tab') {
      const items = focusables()
      if (!items.length) return
      const first = items[0]!
      const last = items[items.length - 1]!
      if (event.shiftKey && document.activeElement === first) {
        event.preventDefault()
        last.focus()
      } else if (!event.shiftKey && document.activeElement === last) {
        event.preventDefault()
        first.focus()
      }
    }
  }

  function lock(on: boolean): void {
    locks += on ? 1 : -1
    document.documentElement.style.overflow = locks > 0 ? 'hidden' : ''
  }

  watch(
    open,
    async (isOpen, wasOpen) => {
      if (isOpen) {
        returnTo = document.activeElement instanceof HTMLElement ? document.activeElement : null
        lock(true)
        document.addEventListener('keydown', onKey)
        await nextTick()
        const target = panel.value?.querySelector<HTMLElement>('[autofocus]') ?? focusables()[0] ?? panel.value
        target?.focus({ preventScroll: true })
      } else if (wasOpen) {
        lock(false)
        document.removeEventListener('keydown', onKey)
        returnTo?.focus({ preventScroll: true })
      }
    },
    { immediate: true },
  )

  onBeforeUnmount(() => {
    if (open.value) {
      lock(false)
      document.removeEventListener('keydown', onKey)
    }
  })
}
