<script setup lang="ts">
/** theme: `.mp-card-grid` (cards.css) - an auto-fit grid of cards; `min="360"` for wider cells. */
defineProps<{ min?: '360' }>()
</script>

<template>
  <div class="mp-card-grid" :data-min="min"><slot /></div>
</template>
