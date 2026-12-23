import { onBeforeUnmount, ref, type Ref } from 'vue'

/**
 * A media query as a ref (desktop layout from 1024 px, a fine pointer): for choices the markup
 * cannot make with CSS alone - how many numbers a card carries, whether a map starts interactive.
 */
export function useMedia(query: string): Ref<boolean> {
  const list = typeof window !== 'undefined' && 'matchMedia' in window ? window.matchMedia(query) : null
  const matches = ref(list?.matches ?? false)
  const onChange = (e: MediaQueryListEvent) => (matches.value = e.matches)
  list?.addEventListener('change', onChange)
  onBeforeUnmount(() => list?.removeEventListener('change', onChange))
  return matches
}

export const DESKTOP = '(min-width: 1024px)'
/** Where the feed column holds the theme's wide activity card (route beside the figures, ~560 px and up). */
export const WIDE_CARD = '(min-width: 1280px)'
