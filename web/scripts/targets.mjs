// The touch-target probe both screenshot tools run at phone widths (shots.mjs against the real
// API, preview.mjs against the mock one - so signed-out screens are probed too). It is passed to
// page.evaluate(), which sends its source text, so it must not use anything from this module.
/**
 * Runs in the page (touch context): every visible control whose hit area is under 44 x 44 px
 * (every control >= 44 px on touch). The hit area is the element's box grown by a
 * negative-inset absolute ::after (the theme's way to widen a target without moving the paint).
 */
export function smallTargets() {
  const sel = 'a[href], button, [role="button"], [role="tab"], [role="switch"], [role="radio"], [role="checkbox"], input:not([type="hidden"]), select, textarea, summary';
  const out = [];
  for (const el of document.querySelectorAll(sel)) {
    const r = el.getBoundingClientRect();
    if (r.width === 0 || r.height === 0 || el.closest('[inert], [aria-hidden="true"]')) continue;
    const cs = getComputedStyle(el);
    if (cs.visibility === 'hidden' || cs.pointerEvents === 'none') continue;
    // an input that is only the invisible cover of a larger row is measured as that row
    let w = r.width;
    let h = r.height;
    const after = getComputedStyle(el, '::after');
    if (after.content !== 'none' && after.position === 'absolute') {
      const px = (v) => (v.endsWith('px') ? Math.min(0, parseFloat(v)) : 0);
      w -= px(after.left) + px(after.right);
      h -= px(after.top) + px(after.bottom);
    }
    if (w >= 43.5 && h >= 43.5) continue;
    const name = (el.getAttribute('aria-label') || el.textContent || el.getAttribute('name') || '').trim().replace(/\s+/g, ' ').slice(0, 24);
    out.push(`${el.tagName.toLowerCase()}.${String(el.className).trim().split(/\s+/)[0] || ''} "${name}" ${Math.round(w)}x${Math.round(h)}`);
    if (out.length >= 10) break;
  }
  return out;
}
