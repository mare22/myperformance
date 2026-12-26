<script setup lang="ts">
/**
 * theme: `.mp-check-list` (forms.css) - MpCheck rows stacked at 52 px with hairlines.
 * `variant="tasks"` (a to-do list, Shopping): 56 px rows, a bigger box, a ticked row dimmed and struck.
 */
defineProps<{ variant?: 'tasks'; tone?: import('./types').Tone }>()
</script>

<template>
  <div class="mp-check-list" :data-variant="variant" :data-tone="tone"><slot /></div>
</template>
