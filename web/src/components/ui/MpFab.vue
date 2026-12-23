<script setup lang="ts">
import type { RouteLocationRaw } from 'vue-router'
import MpIcon from './MpIcon.vue'
import type { IconName } from './icons'
import type { Tone } from './types'
import { useAction } from './useAction'

/**
 * theme: `.mp-fab` (actions.css) - the one "add" action of a screen that has no primary button in
 * view; fixed above the tab bar. Put it inside the shell (the page then keeps its last row clear).
 * `text` makes it extended (icon + word); without it `label` is the accessible name.
 */
const props = defineProps<{
  icon: IconName
  text?: string
  label?: string
  tone?: Tone
  to?: RouteLocationRaw
  href?: string
}>()
const action = useAction(props, 'button')
</script>

<template>
  <component
    :is="action.tag.value"
    class="mp-fab"
    :href="action.href.value"
    :type="action.isLink.value ? undefined : 'button'"
    :data-variant="text ? 'extended' : undefined"
    :data-tone="tone"
    :aria-label="text ? undefined : label"
    @click="action.navigate"
  >
    <MpIcon :name="icon" />{{ text }}
  </component>
</template>
