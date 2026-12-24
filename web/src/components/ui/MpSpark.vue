<script setup lang="ts">
import { computed, useId } from 'vue'
import { trendRange } from './strengthLayout'
import type { Tone } from './types'

/**
 * theme: `.mp-spark` (charts.css) - a CSS/SVG sparkline (no JS chart): under a KPI number, trailing
 * a list row, a hero trend. `values` in order (null = a gap, never 0); `invert` for pace (faster =
 * up); `band` (low/high in the values' units) draws the normal range, `goal` a line. All values
 * stay numbers. Fewer than two known points = the empty state.
 * `variant="trend"`: the 56 x 24 line beside an exercise - no area, a plain end dot, the tone says
 * the direction (better / neutral / worse). Its scale never gets tighter than `minSpan` of the
 * largest value (a fifth by default), so a series that holds level reads as a flat line.
 */
const props = defineProps<{
  values: Array<number | null>
  label: string
  tone?: Tone
  size?: 'sm' | 'lg'
  variant?: 'trend'
  /** trend only: the least range of the scale, as a share of the largest value */
  minSpan?: number
  invert?: boolean
  band?: { low: number; high: number }
  goal?: number
}>()
const gradient = `sp-${useId()}`

const geometry = computed(() => {
  const n = props.values.length
  const known = props.values.filter((v): v is number => typeof v === 'number' && Number.isFinite(v))
  if (n < 2 || known.length < 2) return null
  const extra = [...(props.band ? [props.band.low, props.band.high] : []), ...(props.goal !== undefined ? [props.goal] : [])]
  const range = props.variant === 'trend' ? trendRange([...known, ...extra], props.minSpan) : { lo: Math.min(...known, ...extra), hi: Math.max(...known, ...extra) }
  const lo = range.lo
  const span = range.hi - lo || 1
  const y = (v: number) => {
    const t = (v - lo) / span
    return 32 - (props.invert ? 1 - t : t) * 24 - 4
  }
  const x = (i: number) => (i / (n - 1)) * 100
  const segments: Array<Array<[number, number]>> = []
  let current: Array<[number, number]> = []
  props.values.forEach((v, i) => {
    if (typeof v === 'number' && Number.isFinite(v)) current.push([x(i), y(v)])
    else if (current.length) {
      segments.push(current)
      current = []
    }
  })
  if (current.length) segments.push(current)
  const r = (p: number) => Math.round(p * 10) / 10
  const line = segments.map((s) => s.map(([px, py], i) => `${i ? 'L' : 'M'}${r(px)} ${r(py)}`).join(' ')).join(' ')
  const area = segments
    .filter((s) => s.length > 1)
    .map((s) => `${s.map(([px, py], i) => `${i ? 'L' : 'M'}${r(px)} ${r(py)}`).join(' ')} V32 H${r(s[0]![0])} Z`)
    .join(' ')
  const lastSeg = segments[segments.length - 1]!
  const last = lastSeg[lastSeg.length - 1]!
  const band = props.band ? { y: r(Math.min(y(props.band.low), y(props.band.high))), h: r(Math.abs(y(props.band.low) - y(props.band.high))) } : null
  const goal = props.goal !== undefined ? r(y(props.goal)) : null
  return { line, area, dot: { x: last[0] / 100, y: last[1] / 32 }, band, goal }
})
</script>

<template>
  <span
    class="mp-spark"
    :data-tone="tone"
    :data-size="size"
    :data-variant="variant"
    :data-state="geometry ? undefined : 'empty'"
    :style="geometry ? { '--x': geometry.dot.x, '--y': geometry.dot.y } : undefined"
    role="img"
    :aria-label="label"
  >
    <svg viewBox="0 0 100 32" preserveAspectRatio="none" aria-hidden="true">
      <defs>
        <linearGradient :id="gradient" x1="0" y1="0" x2="0" y2="1"><stop offset="0" class="mp-spark__stop" data-stop="top" /><stop offset="1" class="mp-spark__stop" data-stop="bottom" /></linearGradient>
      </defs>
      <template v-if="geometry">
        <rect v-if="geometry.band" class="mp-spark__band" x="0" :y="geometry.band.y" width="100" :height="geometry.band.h" />
        <path v-if="geometry.goal !== null" class="mp-spark__goal" :d="`M0 ${geometry.goal} H100`" />
        <path class="mp-spark__area" :fill="`url(#${gradient})`" :d="geometry.area" />
        <path class="mp-spark__line" :d="geometry.line" />
      </template>
      <path v-else class="mp-spark__line" d="M0 20 H100" />
    </svg>
    <i v-if="geometry" class="mp-spark__dot" />
  </span>
</template>
