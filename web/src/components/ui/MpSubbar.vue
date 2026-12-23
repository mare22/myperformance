<script setup lang="ts">
/**
 * theme: `.mp-subbar` (shell.css) - the sticky filter row under the top bar (glass, scrolls
 * sideways, bleeds to the gutter). Chips / segmented controls in the slot; slot `end` is pushed to
 * the right (after `.mp-subbar__spacer`).
 */
</script>

<template>
  <div class="mp-subbar">
    <slot />
    <template v-if="$slots.end"><span class="mp-subbar__spacer" /><slot name="end" /></template>
  </div>
</template>
