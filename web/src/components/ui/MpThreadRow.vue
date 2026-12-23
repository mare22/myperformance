<script setup lang="ts">
import type { RouteLocationRaw } from 'vue-router'
import { isMissing, num } from '../../lib/format'
import MpIcon from './MpIcon.vue'
import MpIconTile from './MpIconTile.vue'
import type { IconName } from './icons'
import type { Tone } from './types'
import { useAction } from './useAction'

/**
 * theme: `.mp-thread__item` (lists.css) - one row of an MpThread. `log`: a tile with the rating
 * (`value`; a note icon when nothing was rated), the day (`head`) with `meta` on its line, and the
 * text in the default slot, which wraps freely and keeps its line breaks. `event`: a slim muted row
 * with a small `icon` (opened, closed). `empty`: a day without an entry, a dashed tile and muted
 * words. With `to` the row is a link; the `action` slot stands beside it, so a button there is never
 * inside a link.
 */
const props = withDefaults(
  defineProps<{
    head: string
    variant?: 'log' | 'event' | 'empty'
    /** the rating; null = the entry has none, which is not a 0 */
    value?: number | null
    tone?: Tone
    /** after the day, on the same line ("nije bilo treninga"); wraps */
    meta?: string
    /** the small icon of an `event` */
    icon?: IconName
    to?: RouteLocationRaw
  }>(),
  { variant: 'log' },
)
const action = useAction(props, 'div')
</script>

<template>
  <li class="mp-thread__item" :data-tone="tone">
    <component
      :is="action.tag.value"
      class="mp-thread__row"
      :href="action.href.value"
      :data-variant="variant === 'log' ? undefined : variant"
      @click="action.navigate"
    >
      <template v-if="variant === 'event'"><MpIcon v-if="icon" :name="icon" /></template>
      <span v-else-if="variant === 'empty'" class="mp-icon-tile mp-thread__tile" data-size="md" data-state="empty" />
      <MpIconTile v-else-if="isMissing(value)" class="mp-thread__tile" icon="duotone-notebook" tone="neutral" size="md" />
      <MpIconTile v-else class="mp-thread__tile" size="md">{{ num(value) }}</MpIconTile>
      <span class="mp-thread__main">
        <span class="mp-thread__line"><strong class="mp-thread__head">{{ head }}</strong><template v-if="meta"> · {{ meta }}</template></span>
        <span v-if="$slots.default" class="mp-thread__text"><slot /></span>
      </span>
    </component>
    <span v-if="$slots.action" class="mp-thread__action"><slot name="action" /></span>
  </li>
</template>
