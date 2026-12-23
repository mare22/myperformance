<script setup lang="ts">
import type { RouteLocationRaw } from 'vue-router'
import { BRAND_NAME } from '../../brand'
import { useAction } from './useAction'

/**
 * theme: `.mp-logo` (brand.css) - the lockup from the brand sprite (#mp-mark, #mp-word-*), never
 * redrawn. `variant`: horizontal (default) · mark · stacked; `size` sm 24 · md 32 · lg 48 · xl 96
 * (mark height); `glow` only where "today" would glow (the sign-in screen). With `to` it is a link.
 */
const props = defineProps<{
  variant?: 'horizontal' | 'mark' | 'stacked'
  size?: 'sm' | 'md' | 'lg' | 'xl'
  mono?: 'accent' | 'white' | 'ink'
  glow?: boolean
  /** the link's accessible name (default: the brand) */
  label?: string
  to?: RouteLocationRaw
  href?: string
}>()
const action = useAction(props, 'span')
</script>

<template>
  <component
    :is="action.tag.value"
    class="mp-logo"
    :href="action.href.value"
    :data-variant="variant"
    :data-size="size"
    :data-mono="mono"
    :data-glow="glow ? '' : undefined"
    :aria-label="action.isLink.value ? (label ?? BRAND_NAME) : undefined"
    @click="action.navigate"
  >
    <svg class="mp-logo__mark" aria-hidden="true"><use href="#mp-mark" /></svg>
    <svg v-if="variant !== 'mark'" class="mp-logo__word" viewBox="0 0 7386 920" :role="action.isLink.value ? undefined : 'img'" :aria-label="action.isLink.value ? undefined : BRAND_NAME" :aria-hidden="action.isLink.value ? 'true' : undefined">
      <use class="mp-logo__my" href="#mp-word-my" /><use class="mp-logo__rest" href="#mp-word-rest" />
    </svg>
  </component>
</template>
