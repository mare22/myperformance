import { computed } from 'vue'
import { useRouter, type RouteLocationRaw } from 'vue-router'

/**
 * Wrappers that may be a link or a button (`.mp-btn`, `.mp-row`, `.mp-card[data-variant=interactive]`,
 * `.mp-kpi`, `.mp-topbar__btn` ...) take `to` (an app route) or `href` (anything else) and render a
 * real `<a>`; without either they render their fallback element. An app route is pushed through
 * the router on a plain click (a modified click opens a tab as the browser would).
 */
export interface ActionProps {
  to?: RouteLocationRaw
  href?: string
}

export function useAction(props: ActionProps, fallback: string) {
  const router = useRouter()
  const isLink = computed(() => props.to !== undefined || props.href !== undefined)
  const tag = computed(() => (isLink.value ? 'a' : fallback))
  const href = computed(() => (props.to !== undefined ? router.resolve(props.to).href : props.href))

  function navigate(event: MouseEvent): void {
    if (props.to === undefined) return
    if (event.defaultPrevented || event.button !== 0 || event.metaKey || event.altKey || event.ctrlKey || event.shiftKey) return
    event.preventDefault()
    void router.push(props.to)
  }

  return { isLink, tag, href, navigate }
}
