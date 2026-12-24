<script setup lang="ts">
/**
 * theme: `.mp-records` (strength.css) - lays out MpRecord children. Default: a strip that scrolls
 * sideways (two cards share a narrow row, more keep their width and scroll). `variant="grid"`:
 * record cells, as many in a row as fit, or exactly `cols` (4 on a phone row, 2 in a narrow side
 * column). `label` names the group for assistive technology.
 */
defineProps<{
  variant?: 'grid'
  cols?: 2 | 4
  label?: string
}>()
</script>

<template>
  <div class="mp-records" :data-variant="variant" :data-cols="variant === 'grid' ? cols : undefined" :role="label ? 'group' : undefined" :aria-label="label">
    <slot />
  </div>
</template>
