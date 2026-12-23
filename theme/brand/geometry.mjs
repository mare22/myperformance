// Geometry for the MyPerformance mark: pure functions that return SVG path data; no DOM, no library.
//
// The mark is one stroke along a polyline that grows from a hairline at its tail to full width at
// its head, with sharp mitred peaks, so it reads as a path climbing and leaving an afterglow behind it.

export const r1 = (n) => Math.round(n * 10) / 10;
const fmt = (n) => String(r1(n)).replace(/^(-?)0\./, '$1.');
const pt = (x, y) => `${fmt(x)} ${fmt(y)}`;

/* ---------- polyline strokes with mitre joins (sharp peaks) ---------- */

/**
 * A stroke along a polyline whose width changes per vertex. Joins are mitred
 * (sharp), so peaks stay peaks; both ends get a round cap drawn as one arc
 * command. Returns path data: one M, straight edges, two A, Z - nothing else.
 * @param {number[][]} points  [[x, y], ...] centreline, tail first, head last
 * @param {number[]} widths   width at each vertex
 */
export function polylineStroke(points, widths) {
  const n = points.length;
  const seg = [];
  for (let i = 0; i < n - 1; i++) {
    const [x0, y0] = points[i], [x1, y1] = points[i + 1];
    const dx = x1 - x0, dy = y1 - y0, l = Math.hypot(dx, dy);
    seg.push({ nx: -dy / l, ny: dx / l });
  }
  // offset edge of segment i on side s (+1 left / -1 right)
  const edge = (i, s) => {
    const a = points[i], b = points[i + 1], { nx, ny } = seg[i];
    const wa = widths[i] / 2 * s, wb = widths[i + 1] / 2 * s;
    return [[a[0] + nx * wa, a[1] + ny * wa], [b[0] + nx * wb, b[1] + ny * wb]];
  };
  const intersect = (p, q, r, s2) => {
    const [x1, y1] = p, [x2, y2] = q, [x3, y3] = r, [x4, y4] = s2;
    const den = (x1 - x2) * (y3 - y4) - (y1 - y2) * (x3 - x4);
    if (Math.abs(den) < 1e-9) return q;
    const t = ((x1 - x3) * (y3 - y4) - (y1 - y3) * (x3 - x4)) / den;
    return [x1 + t * (x2 - x1), y1 + t * (y2 - y1)];
  };
  const side = (s) => {
    const out = [edge(0, s)[0]];
    for (let i = 0; i < n - 2; i++) {
      const [a, b] = edge(i, s), [c, d] = edge(i + 1, s);
      out.push(intersect(a, b, c, d));
    }
    out.push(edge(n - 2, s)[1]);
    return out;
  };
  const left = side(1), right = side(-1);
  // left = +normal = travel rotated +90deg (SVG y-down); from there a sweep of 0
  // (counter-clockwise) bulges forward at the head and backward at the tail
  const rh = widths[n - 1] / 2, rt = widths[0] / 2;
  let d = `M${pt(...left[0])}`;
  for (let i = 1; i < n; i++) d += `L${pt(...left[i])}`;
  d += `A${fmt(rh)} ${fmt(rh)} 0 0 0 ${pt(...right[n - 1])}`;
  for (let i = n - 2; i >= 0; i--) d += `L${pt(...right[i])}`;
  d += `A${fmt(rt)} ${fmt(rt)} 0 0 0 ${pt(...left[0])}Z`;
  return d;
}
