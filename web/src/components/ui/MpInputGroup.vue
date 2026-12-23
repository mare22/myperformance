<script setup lang="ts">
import MpIcon from './MpIcon.vue'
import type { IconName } from './icons'
import type { Tone } from './types'

/**
 * theme: `.mp-input-group` (forms.css) - a value with its icon or unit; the group owns the edge, the
 * MpInput inside goes bare. Slots `leading` / `trailing` take a ghost sm MpButton (clear, show
 * password) instead of the icon / unit.
 */
defineProps<{
  icon?: IconName
  unit?: string
  size?: 'lg'
  /** focus colour */
  tone?: Tone
}>()
</script>

<template>
  <div class="mp-input-group" :data-size="size" :data-tone="tone">
    <span v-if="icon || $slots.leading" class="mp-input-group__leading">
      <slot name="leading"><MpIcon v-if="icon" :name="icon" /></slot>
    </span>
    <slot />
    <span v-if="unit || $slots.trailing" class="mp-input-group__trailing">
      <slot name="trailing"><span class="mp-input-group__unit">{{ unit }}</span></slot>
    </span>
  </div>
</template>
