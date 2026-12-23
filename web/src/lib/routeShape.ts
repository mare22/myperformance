import type { RouteShape } from '../components/ui/types'

/**
 * The API's route picture (`shape`: flat [x0, y0, x1, y1, ...] in a 0..1000 box, y already
 * flipped for SVG, the route centred; `shape_breaks`: point indices where the pen lifts) as the
 * `RouteShape` the activity card draws. Never coordinates: a shape is not a map.
 *
 * The route is fitted into a `width` x `height` viewBox (the card's 200 x 120 by default), so
 * its start and end dots (r = 3 user units in the theme) keep their size whatever the route's
 * extent. Null when there is nothing to draw.
 */
export function routeShape(
  shape: number[] | null | undefined,
  breaks: number[] | null | undefined = [],
  { width = 200, height = 120, pad = 6 }: { width?: number; height?: number; pad?: number } = {},
): RouteShape | null {
  if (!shape || shape.length < 4) return null
  const n = Math.floor(shape.length / 2)
  let minX = Infinity
  let minY = Infinity
  let maxX = -Infinity
  let maxY = -Infinity
  for (let i = 0; i < n; i++) {
    const x = shape[2 * i]!
    const y = shape[2 * i + 1]!
    minX = Math.min(minX, x)
    maxX = Math.max(maxX, x)
    minY = Math.min(minY, y)
    maxY = Math.max(maxY, y)
  }
  const spanX = Math.max(maxX - minX, 1)
  const spanY = Math.max(maxY - minY, 1)
  const scale = Math.min((width - 2 * pad) / spanX, (height - 2 * pad) / spanY)
  const offX = (width - spanX * scale) / 2
  const offY = (height - spanY * scale) / 2
  const r = (v: number) => Math.round(v * 10) / 10
  const point = (i: number): [number, number] => [r(offX + (shape[2 * i]! - minX) * scale), r(offY + (shape[2 * i + 1]! - minY) * scale)]
  const lifts = new Set(breaks ?? [])
  let d = ''
  for (let i = 0; i < n; i++) {
    const [x, y] = point(i)
    d += `${i === 0 || lifts.has(i) ? 'M' : 'L'}${x} ${y}`
  }
  return { d, viewBox: `0 0 ${width} ${height}`, start: point(0), end: point(n - 1) }
}
