import { reactive } from 'vue'
import type { IconName } from '../components/ui/icons'

/**
 * Toasts: confirming a write, undo, "a session arrived", an offline notice. `MpToastStack` (in the app
 * layout) draws them. `toast({ title, text?, tone?, icon?, action?, duration? })` returns a function that
 * dismisses it; `duration` 0 keeps it until dismissed (default 5 s, or 8 s with an action).
 */
export interface ToastAction {
  label: string
  run: () => void
}
export interface Toast {
  id: number
  title: string
  text?: string
  tone?: 'ok' | 'info' | 'watch' | 'danger' | 'coach'
  /** in place of the tone's own icon: that of `watch` says there is no connection */
  icon?: IconName
  action?: ToastAction
  duration: number
}

export const toasts = reactive<Toast[]>([])
let next = 1

export function dismissToast(id: number): void {
  const i = toasts.findIndex((t) => t.id === id)
  if (i >= 0) toasts.splice(i, 1)
}

/** Drops every toast: a screen without a toast stack must not leave its confirmations for the next one. */
export function clearToasts(): void {
  toasts.splice(0)
}

export function toast(input: Omit<Toast, 'id' | 'duration'> & { duration?: number }): () => void {
  const id = next++
  const duration = input.duration ?? (input.action ? 8000 : 5000)
  toasts.push({ ...input, id, duration })
  // at most three at once: the oldest goes
  while (toasts.length > 3) toasts.shift()
  if (duration > 0) setTimeout(() => dismissToast(id), duration)
  return () => dismissToast(id)
}
