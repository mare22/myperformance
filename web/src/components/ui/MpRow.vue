<script setup lang="ts">
import { bool, flag } from './types'
import { computed } from 'vue'
import type { RouteLocationRaw } from 'vue-router'
import { isMissing } from '../../lib/format'
import MpIcon from './MpIcon.vue'
import MpIconTile from './MpIconTile.vue'
import type { IconName } from './icons'
import type { Tone } from './types'
import { useAction } from './useAction'

/**
 * theme: `.mp-row` (lists.css) - THE list row: a leading icon tile (`icon` + `tone`)
 * or a dot (`dot`: a food row), the title (wraps to two lines) and sub (one line, or two with
 * `wrap`: somebody's own sentence), a trailing
 * number (`trailing`, already formatted; null = dash) with an optional caption, and the chevron when
 * the row is a link. `check` (true/false) shows the round check of a done item instead. Slot `entry`
 * ends the row in a short field instead (one MpInput with its own `aria-label`), after `entryPrefix`,
 * the part of the value that is not typed ("110–"). A row with `to`/`href` is an `<a>`,
 * `as="button"` a button, otherwise a static `<div>`.
 */
const props = withDefaults(
  defineProps<{
    title: string
    sub?: string
    /** the sub may take two lines before it is cut */
    wrap?: boolean
    icon?: IconName
    tone?: Tone
    dot?: Tone
    trailing?: string | null
    trailingUnit?: string
    trailingSub?: string
    trailingTone?: Tone
    /** printed before the field of slot `entry`, already formatted */
    entryPrefix?: string
    check?: boolean
    size?: 'sm' | 'lg'
    state?: 'done' | 'missed' | 'today' | 'loading'
    selected?: boolean
    disabled?: boolean
    as?: 'div' | 'button' | 'label'
    to?: RouteLocationRaw
    href?: string
  }>(),
  { trailing: undefined, check: undefined },
)
const action = useAction(props, props.as ?? 'div')
const trailingMissing = computed(() => props.trailing !== undefined && isMissing(props.trailing))
</script>

<template>
  <component
    :is="action.tag.value"
    class="mp-row"
    :href="action.href.value"
    :type="action.tag.value === 'button' ? 'button' : undefined"
    :data-size="size"
    :data-state="state"
    :data-wrap="flag(wrap)"
    :aria-selected="selected ? 'true' : undefined"
    :aria-disabled="disabled ? 'true' : undefined"
    :aria-busy="state === 'loading' ? 'true' : undefined"
    @click="action.navigate"
  >
    <slot name="leading">
      <MpIconTile v-if="icon" :icon="icon" :tone="tone" size="md" />
      <span v-else-if="dot" class="mp-row__dot" :data-tone="dot" />
    </slot>
    <span class="mp-row__main">
      <span class="mp-row__title"><slot name="title">{{ title }}</slot></span>
      <span v-if="sub || $slots.sub" class="mp-row__sub"><slot name="sub">{{ sub }}</slot></span>
    </span>
    <span v-if="$slots.entry" class="mp-row__entry">
      <span v-if="entryPrefix" class="mp-row__entry-prefix mp-num">{{ entryPrefix }}</span>
      <slot name="entry" />
    </span>
    <slot v-else name="trailing">
      <span v-if="trailing !== undefined" class="mp-row__trailing mp-num" :data-tone="trailingTone">
        <span v-if="trailingMissing" class="mp-dash">—</span>
        <template v-else>{{ trailing }}<span v-if="trailingUnit" class="mp-num__unit">{{ trailingUnit }}</span></template>
        <span v-if="trailingSub" class="mp-row__trailing-sub">{{ trailingSub }}</span>
      </span>
    </slot>
    <span v-if="check !== undefined" class="mp-row__check" :aria-pressed="bool(check)"><MpIcon :name="check ? 'fill-check-circle' : 'regular-check'" /></span>
    <MpIcon v-else-if="action.isLink.value" name="regular-caret-right" class="mp-row__chevron" />
  </component>
</template>
