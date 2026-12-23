<script setup lang="ts">
import type { RouteLocationRaw } from 'vue-router'
import MpIcon from './MpIcon.vue'
import MpInfo from './MpInfo.vue'
import type { Tone } from './types'
import { useAction } from './useAction'

/**
 * theme: `.mp-section` (cards.css) - the header above a group of cards: eyebrow (in a tone), title,
 * the "i" (`info`, emits `info`) and an action link (`actionLabel` + `actionTo`) or slot `action`.
 * `size="sm"`: eyebrow only.
 */
const props = defineProps<{
  eyebrow?: string
  eyebrowTone?: Tone
  title?: string
  info?: string
  infoOpen?: boolean
  actionLabel?: string
  actionTo?: RouteLocationRaw
  size?: 'sm'
  titleTag?: 'h2' | 'h3'
}>()
const emit = defineEmits<{ info: [] }>()
const link = useAction({ get to() { return props.actionTo } }, 'button')
</script>

<template>
  <div class="mp-section" :data-size="size">
    <div class="mp-section__text">
      <span v-if="eyebrow" class="mp-section__eyebrow" :data-tone="eyebrowTone">{{ eyebrow }}</span>
      <component :is="titleTag ?? 'h2'" v-if="title" class="mp-section__title">
        <span>{{ title }}</span>
        <MpInfo v-if="info" :label="info" :expanded="infoOpen" @click="emit('info')" />
      </component>
    </div>
    <slot name="action">
      <component :is="link.tag.value" v-if="actionLabel" class="mp-section__action" :href="link.href.value" :type="link.isLink.value ? undefined : 'button'" @click="link.navigate">
        {{ actionLabel }} <MpIcon name="regular-caret-right" />
      </component>
    </slot>
  </div>
</template>
