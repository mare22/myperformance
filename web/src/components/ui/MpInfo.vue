<script setup lang="ts">
import { bool } from './types'
/**
 * theme: `.mp-info` (cards.css) - the "i" button: explanations live behind it (an MpSheet
 * `variant="info"` with MpInfoSheet), never as prose on the screen. `expanded` while its sheet is open.
 */
defineProps<{ label: string; expanded?: boolean }>()
</script>

<template>
  <button class="mp-info" type="button" :aria-label="label" :aria-expanded="bool(!!expanded)">i</button>
</template>
