<script setup lang="ts">
import { bool } from './types'
import { useI18n } from 'vue-i18n'
import MpLogo from './MpLogo.vue'

/**
 * theme: `.mp-auth` (auth.css) - the signed-out screens: the aurora on the canvas, the lockup with
 * its glow (slot `brand` replaces it), one card (slot: MpAuthCard), the legal line. `locales` +
 * v-model:locale draw the language switch in the corner.
 */
defineProps<{
  tagline?: string
  legal?: string
  locales?: readonly string[]
  /** a smaller brand (the mark only) for the follow-up steps */
  compact?: boolean
}>()
const locale = defineModel<string>('locale', { default: '' })
const { t } = useI18n()
</script>

<template>
  <main class="mp-auth">
    <div v-if="locales?.length" class="mp-auth__lang" role="group" :aria-label="t('locale.label')">
      <button v-for="code in locales" :key="code" type="button" :lang="code === 'sr' ? 'sr-Latn' : code" :aria-pressed="bool(code === locale)" :aria-label="t(`locale.${code}`)" @click="locale = code">{{ code }}</button>
    </div>
    <div class="mp-auth__inner">
      <div class="mp-auth__brand">
        <slot name="brand">
          <MpLogo v-if="compact" variant="mark" size="lg" />
          <MpLogo v-else variant="stacked" size="lg" glow />
          <span v-if="tagline" class="mp-auth__tagline">{{ tagline }}</span>
        </slot>
      </div>
      <slot />
      <p v-if="legal" class="mp-auth__legal">{{ legal }}</p>
    </div>
  </main>
</template>
