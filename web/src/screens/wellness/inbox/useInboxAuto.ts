import { onBeforeUnmount, onMounted } from 'vue'
import { useQueryClient } from '@tanstack/vue-query'
import { useRoute } from 'vue-router'
import { fetchInbox, wellnessKeys } from '../../../api/wellness/queries'
import { FOREGROUND_AFTER_MS, autoOpenVeto, inboxSheet, openInbox, queuedKeys, readDevice, sheetOrder } from '../../../lib/inbox'
import { outbox } from '../../../lib/useOutbox'

/** Once per document load (the icon, a notification, a reload), not once per mount of the layout. */
let launched = false

/**
 * The To log sheet opens by itself:
 *
 * - on launch, once per document load; a page loaded out of sight (a desktop restoring its tabs)
 *   launches when it is first looked at, or `seen` would record a question nobody saw;
 * - on a return to the app after FOREGROUND_AFTER_MS away (a quick switch never);
 * - never when the URL already asks for it (`?inbox=`: the sheet's own watcher opens that).
 *
 * Each time it asks the network for the list (never the cache) and opens only when
 * lib/inbox.ts `autoOpenVeto` has nothing against it; the answer goes into the query cache, so the
 * sheet draws it without a second request. No signal: nothing opens, nothing is marked.
 */
export function useInboxAuto(): void {
  const qc = useQueryClient()
  const route = useRoute()
  let deferred = false
  let hiddenAt: number | null = null
  let busy = false

  async function tryOpen(): Promise<void> {
    if (busy || inboxSheet.open) return
    busy = true
    try {
      const payload = await fetchInbox()
      qc.setQueryData(wellnessKeys.inbox(), payload)
      if (inboxSheet.open) return
      const device = readDevice()
      const { items } = sheetOrder(payload, { seen: device.seen, queued: queuedKeys(outbox().entries()) })
      if (autoOpenVeto({ items, device, path: route.path })) return
      openInbox(null)
    } catch {
      /* offline or signed out: the next launch or return asks again */
    } finally {
      busy = false
    }
  }

  function onVisibility(): void {
    if (document.visibilityState === 'hidden') {
      hiddenAt = Date.now()
      return
    }
    const away = hiddenAt === null ? 0 : Date.now() - hiddenAt
    hiddenAt = null
    if (deferred) {
      deferred = false
      void tryOpen()
      return
    }
    if (away >= FOREGROUND_AFTER_MS) void tryOpen()
  }

  onMounted(() => {
    document.addEventListener('visibilitychange', onVisibility)
    if (document.visibilityState === 'hidden') hiddenAt = Date.now()
    if (launched) return
    launched = true
    const asked = route.query.inbox
    if (typeof asked === 'string' && asked !== '') return
    if (document.visibilityState === 'hidden') {
      deferred = true
      return
    }
    void tryOpen()
  })

  onBeforeUnmount(() => document.removeEventListener('visibilitychange', onVisibility))
}
