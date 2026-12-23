<script setup lang="ts">
import MpIcon from './MpIcon.vue'
import type { IconName } from './icons'
import type { Tone } from './types'

/** theme: `.mp-icon-tile` (icon.css) - the one way a content icon appears, tinted with its tone. */
defineProps<{
  icon?: IconName
  tone?: Tone
  /** sm 32 · md 40 · (default 44) · lg 52 · xl 64 */
  size?: 'sm' | 'md' | 'lg' | 'xl'
  variant?: 'solid' | 'ghost'
}>()
</script>

<template>
  <span class="mp-icon-tile" :data-tone="tone" :data-size="size" :data-variant="variant">
    <slot><MpIcon v-if="icon" :name="icon" /></slot>
  </span>
</template>
