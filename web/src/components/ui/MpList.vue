<script setup lang="ts">
/**
 * theme: `.mp-list` (lists.css) - a group of MpRows: a card with hairlines (inside an MpCard it drops
 * its own border). `title` + `count` make the head; slot `foot` the "Prikaži sve" button; `empty`
 * the empty message state. `variant`: `plain` (hairlines only) or `separated` (each row a card).
 */
defineProps<{
  title?: string
  count?: string | number
  variant?: 'plain' | 'separated'
  empty?: boolean
}>()
</script>

<template>
  <div class="mp-list" :data-variant="variant" :data-state="empty ? 'empty' : undefined">
    <div v-if="title" class="mp-list__head">
      <span class="mp-section__eyebrow">{{ title }}</span><span v-if="count !== undefined" class="mp-list__count">{{ count }}</span>
    </div>
    <slot />
    <div v-if="$slots.foot" class="mp-list__foot"><slot name="foot" /></div>
  </div>
</template>
