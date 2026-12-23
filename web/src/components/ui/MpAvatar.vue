<script setup lang="ts">
import type { RouteLocationRaw } from 'vue-router'
import MpIcon from './MpIcon.vue'
import type { IconName } from './icons'
import type { Tone } from './types'
import { useAction } from './useAction'

/**
 * theme: `.mp-avatar` (chips.css) - initials, a photo or an icon (the coach is chat-circle duotone in
 * `tone="coach"`, never a sparkle). With `to`/`href` it is a link (give it a `label`).
 */
const props = defineProps<{
  size?: 'xs' | 'sm' | 'md' | 'lg' | 'xl'
  tone?: Tone
  initials?: string
  src?: string
  icon?: IconName
  state?: 'online' | 'offline'
  variant?: 'more'
  label?: string
  to?: RouteLocationRaw
  href?: string
}>()
const action = useAction(props, 'span')
</script>

<template>
  <component
    :is="action.tag.value"
    class="mp-avatar"
    :href="action.href.value"
    :data-size="size"
    :data-tone="tone"
    :data-state="state"
    :data-variant="variant"
    :aria-label="label"
    @click="action.navigate"
  >
    <img v-if="src" :src="src" alt="" />
    <MpIcon v-else-if="icon" :name="icon" />
    <template v-else>{{ initials }}</template>
  </component>
</template>
