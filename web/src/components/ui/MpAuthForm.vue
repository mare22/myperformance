<script setup lang="ts">
/** theme: `.mp-auth__form` (auth.css) - the form inside an MpAuthCard (fields, the row, the primary button). */
const emit = defineEmits<{ submit: [] }>()
</script>

<template>
  <form class="mp-auth__form" novalidate @submit.prevent="emit('submit')"><slot /></form>
</template>
