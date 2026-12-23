<script setup lang="ts">
import { useI18n } from 'vue-i18n'
import { MpButton, MpCardNote, MpSheet } from '../../components/ui'

/**
 * "Obradi" with no AI set up: what it would do, that it runs on the athlete's own Claude account
 * (a subscription token or an API key - never someone else's), and the way to Podešavanja -> AI.
 */
const open = defineModel<boolean>('open', { required: true })
const { t } = useI18n()
</script>

<template>
  <MpSheet v-model:open="open" :title="t('obradi.setup.title')" :subtitle="t('obradi.setup.subtitle')" icon="duotone-chat-circle-dots" tone="coach">
    <div class="flex flex-col gap-3">
      <MpCardNote>{{ t('obradi.setup.what') }}</MpCardNote>
      <MpCardNote>{{ t('obradi.setup.own') }}</MpCardNote>
      <MpCardNote>{{ t('obradi.setup.manual') }}</MpCardNote>
    </div>
    <template #footer>
      <MpButton variant="ghost" @click="open = false">{{ t('obradi.setup.later') }}</MpButton>
      <MpButton variant="primary" icon="regular-gear" :to="{ name: 'settings-ai' }" @click="open = false">{{ t('obradi.setup.go') }}</MpButton>
    </template>
  </MpSheet>
</template>
