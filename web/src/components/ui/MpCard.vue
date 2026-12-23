<script setup lang="ts">
import { computed } from 'vue'
import type { RouteLocationRaw } from 'vue-router'
import MpButton from './MpButton.vue'
import MpIcon from './MpIcon.vue'
import MpIconTile from './MpIconTile.vue'
import MpInfo from './MpInfo.vue'
import type { IconName } from './icons'
import type { Tone } from './types'
import { useAction } from './useAction'

/**
 * theme: `.mp-card` + THE card header (cards.css). Header from props: icon tile (the
 * card's tone), `title` (+ `subtitle` -> `.mp-card__heading`), `window` (the period, always
 * visible), then one trailing control: `info` (the "i", emits `info`), `actionLabel` (a ghost caret
 * button, emits `action`, or a link with `actionTo`), or the chevron of an interactive card
 * (`to`/`href` make the whole card a doorway). Slots: default (the body), `footer`, `header-end`
 * (a badge before the trailing control), `media` (edge to edge at the top), `header` (replaces it).
 */
const props = defineProps<{
  title?: string
  subtitle?: string
  window?: string
  icon?: IconName
  tone?: Tone
  variant?: 'hero' | 'tone' | 'glass' | 'interactive' | 'inset'
  size?: 'sm' | 'lg'
  state?: 'empty' | 'loading'
  selected?: boolean
  /** the "i" button's accessible name ("Šta je kondicija"); emits `info` */
  info?: string
  infoOpen?: boolean
  actionLabel?: string
  actionTo?: RouteLocationRaw
  as?: 'article' | 'section' | 'div'
  titleTag?: 'h2' | 'h3' | 'h4'
  to?: RouteLocationRaw
  href?: string
}>()
const emit = defineEmits<{ info: []; action: [] }>()
const action = useAction(props, props.as ?? 'article')
const variant = computed(() => props.variant ?? (action.isLink.value ? 'interactive' : undefined))
const hasHeader = computed(() => !!(props.title || props.icon))
</script>

<template>
  <component
    :is="action.tag.value"
    class="mp-card"
    :href="action.href.value"
    :data-variant="variant"
    :data-size="size"
    :data-tone="tone"
    :data-state="state"
    :aria-selected="selected ? 'true' : undefined"
    :aria-busy="state === 'loading' ? 'true' : undefined"
    @click="action.navigate"
  >
    <div v-if="$slots.media" class="mp-card__media"><slot name="media" /></div>
    <slot name="header">
      <header v-if="hasHeader" class="mp-card__header">
        <MpIconTile v-if="icon" :icon="icon" size="sm" />
        <div v-if="subtitle" class="mp-card__heading">
          <component :is="titleTag ?? 'h3'" class="mp-card__title">{{ title }}</component>
          <span class="mp-card__subtitle">{{ subtitle }}</span>
        </div>
        <component :is="titleTag ?? 'h3'" v-else class="mp-card__title">{{ title }}</component>
        <span v-if="window" class="mp-card__window">{{ window }}</span>
        <slot name="header-end" />
        <MpInfo v-if="info" :label="info" :expanded="infoOpen" @click.stop.prevent="emit('info')" />
        <MpButton v-else-if="actionLabel" variant="ghost" size="sm" icon="regular-caret-right" :label="actionLabel" :to="actionTo" @click="emit('action')" />
        <MpIcon v-else-if="action.isLink.value" name="regular-caret-right" class="mp-card__chevron" />
      </header>
    </slot>
    <div v-if="$slots.default" class="mp-card__body"><slot /></div>
    <footer v-if="$slots.footer" class="mp-card__footer"><slot name="footer" /></footer>
  </component>
</template>
