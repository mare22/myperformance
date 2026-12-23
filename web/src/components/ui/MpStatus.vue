<script setup lang="ts">
import type { Tone } from './types'

/**
 * theme: `.mp-status` (chips.css) - a glowing dot and a word ("U opsegu"). `ok | watch | info` or a
 * metric tone; no tone = grey ("Nije ocenjeno"). There is no red status.
 */
defineProps<{
  tone?: Exclude<Tone, 'danger' | 'worse'>
  size?: 'sm'
  variant?: 'bare'
}>()
</script>

<template>
  <span class="mp-status" :data-tone="tone" :data-size="size" :data-variant="variant"><slot /></span>
</template>
