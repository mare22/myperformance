<script setup lang="ts">
import type { Tone } from './types'

/**
 * theme: `.mp-thread` (lists.css) - a list of MpThreadRows divided by hairlines. It has no surface of
 * its own: put it in an MpList (whose `foot` takes "Show the whole thread") or an MpCard. `tone` colours
 * every row that does not bring its own.
 */
defineProps<{
  /** what the list is, for a screen reader, when no heading stands above it */
  label?: string
  tone?: Tone
}>()
</script>

<template>
  <ul class="mp-thread" :data-tone="tone" :aria-label="label">
    <slot />
  </ul>
</template>
