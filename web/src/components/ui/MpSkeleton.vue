<script setup lang="ts">
/**
 * theme: `.mp-skeleton` (feedback.css) - one placeholder shape. Match the real layout (a row is
 * MpSkeletonRow); put `aria-busy="true"` on the container being loaded.
 */
defineProps<{
  shape: 'text' | 'title' | 'num' | 'tile' | 'circle' | 'chip' | 'btn' | 'row' | 'card' | 'chart'
  w?: 'short' | 'medium'
}>()
</script>

<template>
  <span class="mp-skeleton" :data-shape="shape" :data-w="w" aria-hidden="true" />
</template>
