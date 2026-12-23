<script setup lang="ts">
import type { IconName } from './icons'

/** theme: `.mp-icon` (icon.css) - a Phosphor icon from the sprite, never an inline path. */
defineProps<{
  name: IconName
  /** xs 14 · sm 16 · md 20 · lg 24 · xl 32; default follows the font size */
  size?: 'xs' | 'sm' | 'md' | 'lg' | 'xl'
  /** Only for an icon that carries meaning on its own (then it is an image with this name). */
  label?: string
}>()
</script>

<template>
  <svg v-if="label" class="mp-icon" :data-size="size" role="img" :aria-label="label"><use :href="`#ph-${name}`" /></svg>
  <svg v-else class="mp-icon" :data-size="size" aria-hidden="true"><use :href="`#ph-${name}`" /></svg>
</template>
