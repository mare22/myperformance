import { onBeforeUnmount, onMounted } from 'vue'

/**
 * While a screen with a composer is open on a phone: how much of the layout viewport the
 * on-screen keyboard covers, as `--keyboard-inset` on the root, and `data-keyboard="open"` while
 * it is up - the theme then sets the sticky composer on top of the keyboard (chat.css), so the
 * field being typed in is never under it. Read from the visual viewport (iOS pans it instead of
 * resizing the page; Android resizes it), on resize and on scroll. Nothing on a desktop.
 */
export function useKeyboardInset(): void {
  const root = typeof document !== 'undefined' ? document.documentElement : null
  const vv = typeof window !== 'undefined' ? window.visualViewport : null
  let frame = 0

  const measure = () => {
    frame = 0
    if (!root || !vv) return
    const inset = Math.max(0, Math.round(window.innerHeight - vv.height - vv.offsetTop))
    // a browser bar that hides on scroll moves the viewport by less than this
    if (inset > 80) {
      root.style.setProperty('--keyboard-inset', `${inset}px`)
      root.dataset.keyboard = 'open'
    } else {
      root.style.removeProperty('--keyboard-inset')
      delete root.dataset.keyboard
    }
  }
  const schedule = () => {
    if (!frame) frame = requestAnimationFrame(measure)
  }

  onMounted(() => {
    vv?.addEventListener('resize', schedule)
    vv?.addEventListener('scroll', schedule)
    measure()
  })
  onBeforeUnmount(() => {
    vv?.removeEventListener('resize', schedule)
    vv?.removeEventListener('scroll', schedule)
    if (frame) cancelAnimationFrame(frame)
    root?.style.removeProperty('--keyboard-inset')
    if (root) delete root.dataset.keyboard
  })
}
