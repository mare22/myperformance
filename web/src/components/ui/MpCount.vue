<script setup lang="ts">
import { flag, type Tone } from './types'

/**
 * theme: `.mp-count` (chips.css) - unread / pending counts. `attached` pins it to the top-right of a
 * `relative` parent (wrap the icon button in `<span class="relative inline-flex">`).
 */
defineProps<{
  variant?: 'soft' | 'dot'
  tone?: Tone
  attached?: boolean
}>()
</script>

<template>
  <span class="mp-count" :data-variant="variant" :data-tone="tone" :data-attached="flag(attached)"><slot /></span>
</template>
