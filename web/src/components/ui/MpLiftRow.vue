<script setup lang="ts">
import { computed } from 'vue'
import type { RouteLocationRaw } from 'vue-router'
import { isMissing } from '../../lib/format'
import MpSpark from './MpSpark.vue'
import type { DirectionTone } from './types'
import { useAction } from './useAction'

/**
 * theme: `.mp-row[data-variant="lift"]` (lists.css) - an exercise in a list: its `title` (and a
 * second line `sub`: how long ago), a small trend line, and the best set - `value` with its
 * `unit`, and under it what it was done for (`valueSub`: "× 5", "ponavljanja", "40 m"). Strings
 * arrive formatted; a null value is the dash.
 * The line is drawn from `trend` (numbers oldest first, null = a gap) only when `direction` says
 * where it goes: up is the "better" tone, level grey, down the "worse" tone, and `trendLabel` is
 * that in words for assistive technology ("raste"). Without a direction the column stays empty,
 * so the values of a list still line up. `selected` raises the row (the exercise open beside the
 * list on a wide screen). A row with `to`/`href` is a link, `as="button"` a button.
 */
const props = defineProps<{
  title: string
  sub?: string
  value: string | null
  unit?: string
  valueSub?: string
  trend?: ReadonlyArray<number | null> | null
  direction?: 'up' | 'level' | 'down' | null
  trendLabel?: string
  selected?: boolean
  as?: 'div' | 'button'
  to?: RouteLocationRaw
  href?: string
}>()
const action = useAction(props, props.as ?? 'div')
const TONES: Record<'up' | 'level' | 'down', DirectionTone> = { up: 'better', level: 'neutral', down: 'worse' }
const line = computed(() => (props.direction && props.trend && props.trend.length > 1 ? { values: [...props.trend], tone: TONES[props.direction] } : null))
</script>

<template>
  <component
    :is="action.tag.value"
    class="mp-row"
    data-variant="lift"
    :href="action.href.value"
    :type="action.tag.value === 'button' ? 'button' : undefined"
    :aria-current="selected ? 'true' : undefined"
    @click="action.navigate"
  >
    <span class="mp-row__main">
      <span class="mp-row__title">{{ title }}</span>
      <span v-if="sub" class="mp-row__sub">{{ sub }}</span>
    </span>
    <span class="mp-row__trend"><MpSpark v-if="line" variant="trend" :values="line.values" :tone="line.tone" :label="trendLabel ?? ''" /></span>
    <span class="mp-row__trailing mp-num">
      <span v-if="isMissing(value)" class="mp-dash">—</span>
      <template v-else>{{ value }}<span v-if="unit" class="mp-num__unit">{{ unit }}</span></template>
      <span v-if="valueSub" class="mp-row__trailing-sub">{{ valueSub }}</span>
    </span>
  </component>
</template>
