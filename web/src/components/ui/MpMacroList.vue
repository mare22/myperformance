<script setup lang="ts">
/** theme: `.mp-macro-list` / `.mp-macro-cols` (sport.css) - macros stacked, or three side by side (`cols`). */
defineProps<{ cols?: boolean }>()
</script>

<template>
  <div :class="cols ? 'mp-macro-cols' : 'mp-macro-list'"><slot /></div>
</template>
