<script setup lang="ts">
import type { RouteLocationRaw } from 'vue-router'
import MpIcon from './MpIcon.vue'
import type { IconName } from './icons'
import type { Tone } from './types'
import { useAction } from './useAction'

/** theme: `.mp-topbar__btn` (shell.css) - a 44 px square bar action (back, share, more). */
const props = defineProps<{
  icon: IconName
  label: string
  tone?: Tone
  to?: RouteLocationRaw
  href?: string
}>()
const action = useAction(props, 'button')
</script>

<template>
  <component
    :is="action.tag.value"
    class="mp-topbar__btn"
    :href="action.href.value"
    :type="action.isLink.value ? undefined : 'button'"
    :aria-label="label"
    :data-tone="tone"
    @click="action.navigate"
  >
    <MpIcon :name="icon" />
  </component>
</template>
