<script setup lang="ts">
import type { RouteLocationRaw } from 'vue-router'
import MpIcon from './MpIcon.vue'
import MpInfo from './MpInfo.vue'
import type { Tone } from './types'
import { useAction } from './useAction'

/**
 * theme: `.mp-section` (cards.css) - the header above a group of cards: eyebrow (in a tone), title,
 * the "i" (`info`, emits `info`) and an action (`actionLabel`: a link with `actionTo`, a button that
 * emits `action` without it) or slot `action`.
 * `size="sm"`: eyebrow only. `variant="rule"`: the eyebrow, a hairline to the end of the row and the
 * action as a quiet link after it ("Muscles ─── All ›"); it takes an eyebrow, not a title.
 * `variant="bar"`: a title with what it counts in grey (`count`: "7 exercises" "31 sets") and slot
 * `action` with MpButtons: ghost ones ("Open all", "Edit"), or Cancel and Save while editing;
 * `sticky` keeps those two under the top bar while what they save is scrolled.
 */
const props = defineProps<{
  eyebrow?: string
  eyebrowTone?: Tone
  title?: string
  /** the grey words after the title, only with `variant="bar"` */
  count?: string
  info?: string
  infoOpen?: boolean
  actionLabel?: string
  actionTo?: RouteLocationRaw
  size?: 'sm'
  variant?: 'rule' | 'bar'
  sticky?: boolean
  titleTag?: 'h2' | 'h3'
}>()
const emit = defineEmits<{ info: []; action: [] }>()
const link = useAction({ get to() { return props.actionTo } }, 'button')

function act(event: MouseEvent): void {
  if (link.isLink.value) link.navigate(event)
  else emit('action')
}
</script>

<template>
  <div class="mp-section" :data-size="size" :data-variant="variant" :data-sticky="sticky ? '' : undefined">
    <div class="mp-section__text">
      <span v-if="eyebrow" class="mp-section__eyebrow" :data-tone="eyebrowTone">{{ eyebrow }}</span>
      <component :is="titleTag ?? 'h2'" v-if="title" class="mp-section__title">
        <span>{{ title }}</span>
        <span v-if="count" class="mp-section__count">{{ count }}</span>
        <MpInfo v-if="info" :label="info" :expanded="infoOpen" @click="emit('info')" />
      </component>
    </div>
    <slot name="action">
      <component :is="link.tag.value" v-if="actionLabel" class="mp-section__action" :href="link.href.value" :type="link.isLink.value ? undefined : 'button'" @click="act">
        {{ actionLabel }} <MpIcon name="regular-caret-right" />
      </component>
    </slot>
  </div>
</template>
