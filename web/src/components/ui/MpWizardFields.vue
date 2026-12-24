<script setup lang="ts">
/**
 * theme: `.mp-wizard__stack`, `.mp-wizard__fields`, `.mp-wizard__pair` (wizard.css) - how a
 * wizard step lays out what it holds. `stack`: a few options close together. Default: the
 * fields of a card, one under another (`cols="2"` pairs them from 1024 px). `pair`: two short
 * fields side by side at any width.
 */
defineProps<{ variant?: 'stack' | 'pair'; cols?: 2 }>()
</script>

<template>
  <div :class="variant === 'stack' ? 'mp-wizard__stack' : variant === 'pair' ? 'mp-wizard__pair' : 'mp-wizard__fields'" :data-cols="cols">
    <slot />
  </div>
</template>
