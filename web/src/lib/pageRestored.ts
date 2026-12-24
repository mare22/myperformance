import { onScopeDispose } from 'vue'

/**
 * Calls `run` when the browser brings this page back from its back/forward cache: it then goes on
 * with the state it was left in, without a load. For whatever was set because the page was about
 * to be gone. The listener goes with the component (or effect scope) that asked.
 */
export function onPageRestored(run: () => void): void {
  const listener = (event: PageTransitionEvent) => {
    if (event.persisted) run()
  }
  window.addEventListener('pageshow', listener)
  onScopeDispose(() => window.removeEventListener('pageshow', listener))
}
