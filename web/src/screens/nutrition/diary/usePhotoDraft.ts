import axios from 'axios'
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { toApiError } from '../../../api/errors'
import { discardPhoto, uploadPhoto, type PhotoRef, type PhotoView } from '../../../api/nutrition'
import type { PhotoTile } from '../../../components/ui'
import { PhotoError, preparePhoto } from '../../../lib/photo'

/**
 * Photos on their way to a meal (the diary's add panel, the meal's edit sheet). Each picture is made
 * ready on the device (lib/photo.ts: upright JPEG, 2048 px, no metadata) and sent at once, so by
 * the time the sentence is typed it is there; Save waits for what is still going up (`settled`).
 *
 * Photos need the network: nothing here goes through the offline outbox or into storage. A
 * picture's bytes live in this tab's memory only, for a retry; offline, a picture waits as
 * `failed` with `offline` and goes up by itself when the network is back (`online`). A sentence
 * without photos keeps the outbox's offline behaviour.
 *
 * An upload no meal took is deleted when it is removed here or when the screen goes away
 * (`discardPhoto`, best effort); the server sweeps the rest after a day. `release()` forgets the
 * uploads a save took, without deleting them.
 */

export type DraftKind = 'meal' | 'food_label'

export interface DraftPhoto {
  key: string
  kind: DraftKind
  state: 'preparing' | 'uploading' | 'done' | 'failed'
  /** 0-1 while it goes up */
  progress: number
  /** an object URL of the prepared picture (null until it is ready) */
  preview: string | null
  /** the server's photo once it is up */
  photo: PhotoView | null
  /** why it failed: decode | offline | network | unsupported_type | too_large | not_an_image | too_many_pending | failed */
  error: string | null
}

/** at most this many photos per meal (the API's limit: each reaches the coach as an image, and six keep it inside one tool answer) */
export const MAX_PHOTOS = 6

export function usePhotoDraft(opts: { room?: () => number } = {}) {
  const items = ref<DraftPhoto[]>([])
  const blobs = new Map<string, Blob>()
  const aborts = new Map<string, AbortController>()
  let seq = 0

  const entry = (key: string) => items.value.find((p) => p.key === key)
  const busy = computed(() => items.value.some((p) => p.state === 'preparing' || p.state === 'uploading'))
  const failed = computed(() => items.value.filter((p) => p.state === 'failed'))
  const done = computed(() => items.value.filter((p) => p.state === 'done' && p.photo))
  /** the newest reason a picture did not go up (one alert says it) */
  const error = computed(() => [...failed.value].reverse().find((p) => p.error)?.error ?? null)
  const tiles = computed<PhotoTile[]>(() =>
    items.value.map((p) => ({
      key: p.key,
      src: p.preview ?? '',
      kind: p.kind,
      state: p.state === 'failed' ? 'failed' : p.state === 'done' ? undefined : 'uploading',
      progress: p.state === 'preparing' ? 0 : p.progress,
    })),
  )

  /** Take pictures: as many as there is room for. Answers how many were left out. */
  function add(files: File[]): { added: number; left: number } {
    const room = Math.max(0, (opts.room?.() ?? MAX_PHOTOS) - items.value.length)
    const take = files.slice(0, room)
    for (const file of take) {
      const key = `photo-${++seq}`
      items.value.push({ key, kind: 'meal', state: 'preparing', progress: 0, preview: null, photo: null, error: null })
      void prepare(key, file)
    }
    return { added: take.length, left: files.length - take.length }
  }

  async function prepare(key: string, file: File): Promise<void> {
    try {
      const { blob } = await preparePhoto(file)
      const p = entry(key)
      if (!p) return
      blobs.set(key, blob)
      p.preview = URL.createObjectURL(blob)
      await send(key)
    } catch (e) {
      const p = entry(key)
      if (!p) return
      p.state = 'failed'
      p.error = e instanceof PhotoError ? 'decode' : 'decode'
    }
  }

  function codeOf(error: unknown): string {
    const e = toApiError(error)
    if (e.status === null) return navigator.onLine === false ? 'offline' : 'network'
    if (e.status === 413) return 'too_large'
    return e.fields.file?.[0] ?? e.fields.kind?.[0] ?? (e.status >= 500 || e.status === 429 ? 'network' : 'failed')
  }

  async function send(key: string): Promise<void> {
    const p = entry(key)
    const blob = blobs.get(key)
    if (!p || !blob) return
    if (navigator.onLine === false) {
      p.state = 'failed'
      p.error = 'offline'
      return
    }
    const ctrl = new AbortController()
    aborts.set(key, ctrl)
    p.state = 'uploading'
    p.progress = 0
    p.error = null
    try {
      const r = await uploadPhoto(blob, p.kind, {
        signal: ctrl.signal,
        onProgress: (f) => {
          const q = entry(key)
          if (q) q.progress = f
        },
      })
      const q = entry(key)
      if (!q) {
        discardPhoto(r.photo.id)
        return
      }
      // the same picture twice (pasted, then dropped): the server answers the one it has; one square
      if (r.deduped && items.value.some((x) => x.key !== key && x.photo?.id === r.photo.id)) {
        drop(key, false)
        return
      }
      q.photo = r.photo
      q.progress = 1
      q.state = 'done'
    } catch (error) {
      const q = entry(key)
      if (!q || axios.isCancel(error)) return
      q.state = 'failed'
      q.error = codeOf(error)
    } finally {
      aborts.delete(key)
    }
  }

  /** Send a picture that did not go up again (one that could not even be read goes). */
  function retry(key: string): void {
    const p = entry(key)
    if (!p || p.state !== 'failed') return
    if (!blobs.has(key)) remove(key)
    else void send(key)
  }

  function drop(key: string, discard: boolean): void {
    aborts.get(key)?.abort()
    aborts.delete(key)
    const p = entry(key)
    if (!p) return
    if (discard && p.photo) discardPhoto(p.photo.id)
    if (p.preview) URL.revokeObjectURL(p.preview)
    blobs.delete(key)
    items.value = items.value.filter((x) => x.key !== key)
  }

  /** Take a picture out (an upload no meal took is deleted). */
  function remove(key: string): void {
    drop(key, true)
  }

  /** Forget pictures a save took (kept on the server, now on their meal). */
  function release(keys?: string[]): void {
    for (const p of [...items.value]) if (!keys || keys.includes(p.key)) drop(p.key, false)
  }

  /** Throw everything away (uploads no meal took are deleted). */
  function clear(): void {
    for (const p of [...items.value]) drop(p.key, true)
  }

  function toggleKind(key: string): void {
    const p = entry(key)
    if (p) p.kind = p.kind === 'meal' ? 'food_label' : 'meal'
  }

  /** The uploaded photos as a meal body names them. */
  function refs(keys?: string[]): PhotoRef[] {
    const seen = new Set<number>()
    return done.value
      .filter((p) => (!keys || keys.includes(p.key)) && !seen.has(p.photo!.id) && seen.add(p.photo!.id))
      .map((p) => ({ id: p.photo!.id, kind: p.kind }))
  }

  /** Resolves once nothing is being prepared or sent. */
  function settled(): Promise<void> {
    if (!busy.value) return Promise.resolve()
    return new Promise((resolve) => {
      const stop = watch(busy, (b) => {
        if (b) return
        stop()
        resolve()
      })
    })
  }

  // the network is back: what waited for it goes up
  function online(): void {
    for (const p of items.value) if (p.state === 'failed' && (p.error === 'offline' || p.error === 'network')) void send(p.key)
  }
  onMounted(() => window.addEventListener('online', online))
  onBeforeUnmount(() => {
    window.removeEventListener('online', online)
    clear()
  })

  return { items, tiles, busy, failed, done, error, add, retry, remove, release, clear, toggleKind, refs, settled }
}
