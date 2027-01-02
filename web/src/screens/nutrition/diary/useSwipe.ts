import { onBeforeUnmount, onMounted, type Ref } from 'vue'

/**
 * A horizontal swipe on an element (the day column: left = the next day, right = the previous).
 * Passive listeners only and no `touch-action` change, so vertical scrolling is never trapped; a
 * swipe counts when it is long (> 64 px), mostly sideways (|dx| > 1.6 |dy|) and quick (< 600 ms).
 * A swipe that starts inside something that scrolls sideways itself (the week strip, a chip row) or
 * in a form control is ignored, and so is one `allow` refuses (asked with dx when the finger lifts:
 * the diary's rows keep a left swipe that opens one, and a gesture that closed one).
 */
export function useSwipe(target: Ref<HTMLElement | null>, handlers: { left: () => void; right: () => void; allow?: (dx: number) => boolean }) {
  let x0 = 0
  let y0 = 0
  let t0 = 0
  let active = false

  const IGNORE = '.mp-daystrip, .mp-chip-row, .mp-subbar, input, textarea, select, .mp-chart'

  function start(event: TouchEvent): void {
    const touch = event.touches[0]
    active = event.touches.length === 1 && !!touch && !(event.target instanceof Element && event.target.closest(IGNORE))
    if (!active || !touch) return
    x0 = touch.clientX
    y0 = touch.clientY
    t0 = Date.now()
  }

  function end(event: TouchEvent): void {
    if (!active) return
    active = false
    const touch = event.changedTouches[0]
    if (!touch) return
    const dx = touch.clientX - x0
    const dy = touch.clientY - y0
    if (Date.now() - t0 > 600 || Math.abs(dx) < 64 || Math.abs(dx) < Math.abs(dy) * 1.6) return
    if (handlers.allow && !handlers.allow(dx)) return
    if (dx < 0) handlers.left()
    else handlers.right()
  }

  function cancel(): void {
    active = false
  }

  onMounted(() => {
    const el = target.value
    if (!el) return
    el.addEventListener('touchstart', start, { passive: true })
    el.addEventListener('touchend', end, { passive: true })
    el.addEventListener('touchcancel', cancel, { passive: true })
  })
  onBeforeUnmount(() => {
    const el = target.value
    if (!el) return
    el.removeEventListener('touchstart', start)
    el.removeEventListener('touchend', end)
    el.removeEventListener('touchcancel', cancel)
  })
}
