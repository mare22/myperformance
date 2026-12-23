<script setup lang="ts">
import type { Tone } from './types'

/** theme: `.mp-spinner` (feedback.css) - a currentColor ring. Give `label` when it stands alone. */
defineProps<{
  size?: 'sm' | 'md' | 'lg' | 'xl'
  tone?: Tone
  label?: string
}>()
</script>

<template>
  <span class="mp-spinner" :data-size="size" :data-tone="tone" :role="label ? 'status' : undefined" :aria-label="label" :aria-hidden="label ? undefined : 'true'" />
</template>
