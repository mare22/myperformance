<script setup lang="ts">
/** theme: `.mp-answers` (chat.css) - the athlete's answers to the coach's form, inside their bubble: a word for each question and what they chose (`skipped` steps back). */
defineProps<{ items: Array<{ key: string; label: string; text: string; skipped?: boolean }> }>()
</script>

<template>
  <dl class="mp-answers">
    <template v-for="item in items" :key="item.key">
      <dt>{{ item.label }}</dt>
      <dd :data-state="item.skipped ? 'skipped' : undefined">{{ item.text }}</dd>
    </template>
  </dl>
</template>
