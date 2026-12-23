<script setup lang="ts">
/** theme: `.mp-skeleton-row` + `.mp-skeleton-stack` (feedback.css) - a list row while it loads. */
withDefaults(defineProps<{ tile?: boolean }>(), { tile: true })
</script>

<template>
  <div class="mp-skeleton-row" aria-hidden="true">
    <span v-if="tile" class="mp-skeleton" data-shape="tile" />
    <div class="mp-skeleton-stack">
      <span class="mp-skeleton" data-shape="title" />
      <span class="mp-skeleton" data-shape="text" data-w="short" />
    </div>
  </div>
</template>
