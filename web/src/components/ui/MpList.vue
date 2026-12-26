<script setup lang="ts">
import MpIcon from './MpIcon.vue'
import MpInfo from './MpInfo.vue'

/**
 * theme: `.mp-list` (lists.css) - a group of MpRows: a card with hairlines (inside an MpCard it drops
 * its own border). `title` + `count` make the head, or `title` + `info` (the "i", emits `info`); slot
 * `foot` the "Show all" button; `empty` the empty message state; `error` one error line under the
 * rows, for rows with fields that are only right together (`errorId` is what those fields are
 * described by). `variant`: `plain` (hairlines only) or `separated` (each row a card).
 */
defineProps<{
  title?: string
  count?: string | number
  variant?: 'plain' | 'separated'
  empty?: boolean
  /** the "i" button's accessible name ("What the zones mean"); emits `info` */
  info?: string
  infoOpen?: boolean
  error?: string
  errorId?: string
}>()
const emit = defineEmits<{ info: [] }>()
</script>

<template>
  <div class="mp-list" :data-variant="variant" :data-state="empty ? 'empty' : undefined">
    <div v-if="title" class="mp-list__head">
      <span class="mp-section__eyebrow">{{ title }}</span><span v-if="count !== undefined" class="mp-list__count">{{ count }}</span>
      <MpInfo v-if="info" :label="info" :expanded="infoOpen" @click="emit('info')" />
    </div>
    <slot />
    <span v-if="error" :id="errorId" class="mp-list__error" role="alert"><MpIcon name="fill-warning-circle" />{{ error }}</span>
    <div v-if="$slots.foot" class="mp-list__foot"><slot name="foot" /></div>
  </div>
</template>
