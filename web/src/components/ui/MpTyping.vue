<script setup lang="ts">
import { useI18n } from 'vue-i18n'

/** theme: `.mp-typing` (chat.css) - the coach is writing (three dots + what it is doing: "reading the picture"). */
defineProps<{ text?: string }>()
const { t } = useI18n()
</script>

<template>
  <span class="mp-typing" :aria-label="t('ui.chat.typing')"><i /><i /><i /><span v-if="text" class="mp-typing__text">{{ text }}</span></span>
</template>
