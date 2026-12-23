<script setup lang="ts">
import { useId } from 'vue'

/** theme: `.mp-auth__step` (auth.css) - one numbered step of the two-step setup, inside an MpAuthCard. */
defineProps<{ n?: number | string; title: string; lead?: string; as?: 'section' | 'form' }>()
const id = `step-${useId()}`
</script>

<template>
  <component :is="as ?? 'section'" class="mp-auth__step" :aria-labelledby="id">
    <h2 :id="id" class="mp-auth__step-title"><span v-if="n !== undefined" class="mp-auth__step-num">{{ n }}</span>{{ title }}</h2>
    <p v-if="lead" class="mp-auth__lead">{{ lead }}</p>
    <slot />
  </component>
</template>
