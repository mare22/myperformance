<script setup lang="ts">
import { computed } from 'vue'
import { delta as deltaParts, deltaGlyph, num, type Better } from '../../lib/format'
import type { Direction } from './types'

/**
 * theme: `.mp-delta` (chips.css) - a change and what it is compared to. `base` is
 * required: a pill without its baseline is a bug ("vs the 28-day average"); `baseParent` hides it only
 * where the parent prints the baseline once for every pill (MpReadiness).
 *
 * Either pass the pieces (`dir`, `tone`, `value` without its sign), or a number: `change` +
 * `better` ('higher' | 'lower' | 'none') + `format` for the amount - then the arrow and the meaning
 * are worked out (a pace going down is better). A null `change` draws nothing.
 */
const props = withDefaults(
  defineProps<{
    base: string
    dir?: Direction
    tone?: 'better' | 'worse' | 'neutral'
    value?: string
    change?: number | null
    better?: Better
    format?: (abs: number) => string
    size?: 'sm' | 'lg'
    variant?: 'bare'
    baseParent?: boolean
  }>(),
  { better: 'none', change: undefined },
)

const parts = computed(() => {
  if (props.value !== undefined) return { dir: props.dir ?? 'flat', tone: props.tone, value: props.value }
  if (props.change === undefined) return null
  return deltaParts(props.change, props.better, props.format ?? ((v) => num(v)))
})
</script>

<template>
  <span
    v-if="parts"
    class="mp-delta"
    :data-dir="parts.dir"
    :data-tone="parts.tone === 'neutral' ? undefined : parts.tone"
    :data-size="size"
    :data-variant="variant"
    :data-base="baseParent ? 'parent' : undefined"
  >
    <span class="mp-delta__value">{{ deltaGlyph(parts.dir) }} {{ parts.value }}</span>
    <span class="mp-delta__base">{{ base }}</span>
  </span>
</template>
