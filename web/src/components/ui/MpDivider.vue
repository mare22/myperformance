<script setup lang="ts">
/** theme: `.mp-divider` (cards.css) - a hairline, or a labelled one ("Yesterday"); `dashed` / `inset`. */
defineProps<{ label?: string; variant?: 'dashed' | 'inset' }>()
</script>

<template>
  <div v-if="label" class="mp-divider" :data-variant="variant" role="separator">{{ label }}</div>
  <hr v-else class="mp-divider" :data-variant="variant" />
</template>
