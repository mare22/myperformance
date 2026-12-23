<script setup lang="ts">
import type { RouteLocationRaw } from 'vue-router'
import MpIcon from './MpIcon.vue'
import type { IconName } from './icons'
import type { Tone } from './types'
import { useAction } from './useAction'

/**
 * theme: `.mp-link` (actions.css) - an action inside a sentence or a "vidi sve" at the end of a card.
 * Without `to`/`href` it is a `<button class="mp-link">`.
 */
const props = defineProps<{
  to?: RouteLocationRaw
  href?: string
  variant?: 'muted' | 'danger'
  tone?: Tone
  /** trailing icon, e.g. bold-arrow-right */
  icon?: IconName
  disabled?: boolean
}>()
const action = useAction(props, 'button')
</script>

<template>
  <component
    :is="action.tag.value"
    class="mp-link"
    :href="action.href.value"
    :type="action.isLink.value ? undefined : 'button'"
    :data-variant="variant"
    :data-tone="tone"
    :aria-disabled="disabled ? 'true' : undefined"
    @click="action.navigate"
  >
    <slot />
    <MpIcon v-if="icon" :name="icon" />
  </component>
</template>
