<script setup lang="ts">
import MpIcon from './MpIcon.vue'

/** theme: `.mp-suggest` (chat.css) - suggested questions; emits `pick`. `wrap` on a data screen. */
defineProps<{ items: string[]; wrap?: boolean; label?: string }>()
const emit = defineEmits<{ pick: [text: string] }>()
</script>

<template>
  <div class="mp-suggest" :data-variant="wrap ? 'wrap' : undefined" role="group" :aria-label="label">
    <button v-for="item in items" :key="item" class="mp-suggest__chip" type="button" @click="emit('pick', item)"><MpIcon name="regular-chat-circle" />{{ item }}</button>
  </div>
</template>
