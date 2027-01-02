import { onBeforeUnmount, onMounted, reactive } from 'vue'
import { axisOf, rubber, settle, type RowGesture } from '../../lib/swipe'

/**
 * Rows whose actions slide in from the right over them (`.mp-meal__swipe`, MpMeal; the row itself
 * never moves, so its name stays readable): one state for the whole page, so only one row is ever
 * open. The decisions are lib/swipe.ts; this feeds them pointer events.
 *  - The actions start following the pointer once the drag is sideways (pointer capture from then
 *    on); a vertical drag lets go and the browser scrolls (the wrapper has `touch-action: pan-y`).
 *  - While a row is open, a press anywhere outside it closes it and the click that follows does
 *    nothing else (a toast's button still works); Escape closes it too.
 *  - After a drag the click that ends it is swallowed (`consumeClick`), so a swipe never opens the
 *    edit sheet, and one that starts on an action never runs it.
 *  - `gesture()` says how the last press began, for the day column's own swipe (`dayMayTake`).
 *  - `peek(key)` brings a row's actions in a little and back once (the one-time hint; the
 *    theme's `data-peek`).
 * The listeners on the document are there only while a component using it is mounted.
 */

type Key = string | number

const state = reactive({
  open: null as Key | null,
  /** the open row's actions, px */
  width: 0,
  drag: null as { key: Key; x: number } | null,
  peek: null as Key | null,
})

interface Drag {
  key: Key
  el: HTMLElement
  id: number
  x0: number
  y0: number
  base: number
  width: number
  x: number
  sideways: boolean
  lastX: number
  lastT: number
  v: number
}

let drag: Drag | null = null
let last: RowGesture | null = null
/** the click after a drag belongs to the drag */
let dragClick = false
/** the click after the press that closed a row does nothing else */
let closingClick = false
let users = 0
let peekTimer = 0

function openElement(): HTMLElement | null {
  return document.querySelector<HTMLElement>('.mp-meal__swipe[data-open]')
}

function close(): void {
  const el = openElement()
  // the actions go inert: focus inside them would be lost, so it goes back to the row
  if (el && document.activeElement instanceof HTMLElement && el.querySelector('.mp-meal__swipe-actions')?.contains(document.activeElement)) {
    el.querySelector<HTMLElement>('.mp-meal__item, .mp-meal__hit')?.focus({ preventScroll: true })
  }
  state.open = null
  state.width = 0
}

function open(key: Key, width: number): void {
  state.open = key
  state.width = width
}

function onPress(event: PointerEvent): void {
  dragClick = false
  closingClick = false
  const target = event.target instanceof Element ? event.target : null
  last = { onRow: !!target?.closest('.mp-meal__swipe'), hadOpen: state.open !== null }
  if (state.open === null) return
  const shown = openElement()
  if (shown && target && shown.contains(target)) return
  close()
  if (shown && !target?.closest('.mp-toast')) closingClick = true
}

function onClick(event: MouseEvent): void {
  if (!closingClick) return
  closingClick = false
  event.preventDefault()
  event.stopPropagation()
}

function onKey(event: KeyboardEvent): void {
  closingClick = false
  if (event.key === 'Escape' && state.open !== null) close()
}

function move(event: PointerEvent): void {
  const d = drag
  if (!d || event.pointerId !== d.id) return
  const dx = event.clientX - d.x0
  if (!d.sideways) {
    const axis = axisOf(dx, event.clientY - d.y0)
    if (axis === 'y') return release()
    if (axis === null) return
    d.sideways = true
    try {
      d.el.setPointerCapture(event.pointerId)
    } catch {
      // an old browser without capture: the window listeners still follow the pointer
    }
    if (state.open !== null && state.open !== d.key) close()
    state.peek = null
  }
  const dt = Math.max(1, event.timeStamp - d.lastT)
  d.v = 0.7 * ((event.clientX - d.lastX) / dt) + 0.3 * d.v
  d.lastX = event.clientX
  d.lastT = event.timeStamp
  d.x = rubber(d.base + dx, d.width)
  state.drag = { key: d.key, x: d.x }
}

function up(event: PointerEvent): void {
  const d = drag
  if (!d || event.pointerId !== d.id) return
  release()
  if (!d.sideways) return
  dragClick = true
  window.setTimeout(() => (dragClick = false), 400)
  if (settle(d.x, d.v, d.width) === 'open') open(d.key, d.width)
  else if (state.open === d.key) close()
}

function cancel(event: PointerEvent): void {
  if (drag && event.pointerId === drag.id) release()
}

function release(): void {
  drag = null
  state.drag = null
  window.removeEventListener('pointermove', move)
  window.removeEventListener('pointerup', up)
  window.removeEventListener('pointercancel', cancel)
}

/**
 * A press on a row's `.mp-meal__swipe` (the row, or its actions when open - a right swipe there
 * closes it): may become a swipe.
 */
function down(event: PointerEvent, key: Key): void {
  if (drag || (event.pointerType === 'mouse' && event.button !== 0)) return
  const el = event.currentTarget as HTMLElement | null
  const width = el?.querySelector<HTMLElement>(':scope > .mp-meal__swipe-actions')?.offsetWidth ?? 0
  if (!el || !width) return
  const base = state.open === key ? -width : 0
  drag = { key, el, id: event.pointerId, x0: event.clientX, y0: event.clientY, base, width, x: base, sideways: false, lastX: event.clientX, lastT: event.timeStamp, v: 0 }
  window.addEventListener('pointermove', move)
  window.addEventListener('pointerup', up)
  window.addEventListener('pointercancel', cancel)
}

/** True when this click was the end of a drag (and is used up). */
function consumeClick(): boolean {
  const was = dragClick
  dragClick = false
  return was
}

function peek(key: Key): void {
  if (state.open !== null || drag) return
  state.peek = key
  window.clearTimeout(peekTimer)
  peekTimer = window.setTimeout(() => {
    if (state.peek === key) state.peek = null
  }, 1400)
}

/** The row's offset for the theme (`--mp-swipe-x`), or nothing when it rests closed. */
function offset(key: Key): Record<string, string> | undefined {
  if (state.drag?.key === key) return { '--mp-swipe-x': `${state.drag.x}px` }
  if (state.open === key) return { '--mp-swipe-x': `${-state.width}px` }
  return undefined
}

export function useSwipeRows() {
  onMounted(() => {
    if (users++ > 0) return
    document.addEventListener('pointerdown', onPress, true)
    document.addEventListener('click', onClick, true)
    document.addEventListener('keydown', onKey, true)
  })
  onBeforeUnmount(() => {
    if (--users > 0) return
    document.removeEventListener('pointerdown', onPress, true)
    document.removeEventListener('click', onClick, true)
    document.removeEventListener('keydown', onKey, true)
    release()
    state.open = null
    state.peek = null
  })
  return {
    state,
    down,
    close,
    peek,
    offset,
    consumeClick,
    isOpen: (key: Key) => state.open === key,
    isDragging: (key: Key) => state.drag?.key === key,
    /** how the last press began (for the day column's swipe) */
    gesture: (): RowGesture | null => last,
  }
}
