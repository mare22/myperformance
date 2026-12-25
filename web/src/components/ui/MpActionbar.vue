<script setup lang="ts">
import MpIcon from './MpIcon.vue'
import type { IconName } from './icons'
import { flag } from './types'

/**
 * theme: `.mp-actionbar` (actions.css) - the sticky foot of a form taller than the phone (the
 * morning check-in): a glass bar at the bottom of the scrolling column (above the tab bar in the
 * shell, on the safe area on a chromeless screen), a status line on the left (`status` + `icon`,
 * `tone` colours the icon) and the buttons in the default slot. Put it last inside the page.
 * `variant="pair"`: the foot of an editor that takes the whole phone screen: two equal buttons, the
 * bar rides on the keyboard, and the status is only read out.
 */
defineProps<{
  status?: string
  icon?: IconName
  tone?: 'ok' | 'info' | 'watch'
  /** stretch the buttons */
  block?: boolean
  variant?: 'pair'
}>()
</script>

<template>
  <div class="mp-actionbar" :data-block="flag(block)" :data-variant="variant">
    <span class="mp-actionbar__status" :data-tone="tone" role="status" aria-live="polite">
      <MpIcon v-if="icon && status" :name="icon" />
      <slot name="status">{{ status }}</slot>
    </span>
    <slot />
  </div>
</template>
