/**
 * The one-time hint that a diary row has actions behind a swipe (the first row's come in a little
 * and go back): due until it has been shown - or the athlete opened a row on their own - on this
 * device, kept in localStorage.
 * Without storage (a private window, cleared data) it is shown at most once per page load.
 */
const KEY = 'mp.diary.swipeHint'
let shown = false

export function hintDue(): boolean {
  if (shown) return false
  try {
    return localStorage.getItem(KEY) === null
  } catch {
    return true
  }
}

export function hintShown(): void {
  shown = true
  try {
    localStorage.setItem(KEY, '1')
  } catch {
    // nothing to keep it in: once per page load
  }
}
