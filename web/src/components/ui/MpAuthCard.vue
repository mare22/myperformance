<script setup lang="ts">
import MpIcon from './MpIcon.vue'

/**
 * theme: `.mp-auth__card` (auth.css) - the one card of a sign-in step: the h1 title, the lead, the
 * error block (`error`: the only red here - a failed sign-in, never a number), then the form (slot)
 * and `foot`. `titleId` labels the section; `errorId` lets inputs point at the error.
 */
defineProps<{
  title: string
  lead?: string
  error?: string
  titleId?: string
  errorId?: string
  /** a heading other than h1 (a card inside another screen) */
  titleTag?: 'h1' | 'h2'
}>()
</script>

<template>
  <section class="mp-auth__card" :aria-labelledby="titleId">
    <component :is="titleTag ?? 'h1'" :id="titleId" class="mp-auth__title" tabindex="-1">{{ title }}</component>
    <p v-if="lead || $slots.lead" class="mp-auth__lead"><slot name="lead">{{ lead }}</slot></p>
    <div v-if="error" :id="errorId" class="mp-auth__error" role="alert"><MpIcon name="fill-warning-circle" /><span>{{ error }}</span></div>
    <slot />
    <template v-if="$slots.foot">
      <hr class="mp-divider" />
      <p class="mp-auth__foot"><slot name="foot" /></p>
    </template>
  </section>
</template>
