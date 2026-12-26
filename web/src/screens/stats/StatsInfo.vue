<script setup lang="ts">
import { useI18n } from 'vue-i18n'
import { MpInfoSheet, MpSheet } from '../../components/ui'
import type { InfoContent } from './stats'

/**
 * The "i" of a Statistics card: one sheet per tab, its content picked by the card that opened it.
 * Everything in it comes from the payload (bands, thresholds, tiers, caveats) put into words.
 */
defineProps<{ content: InfoContent | null }>()
const open = defineModel<boolean>('open', { default: false })
const { t } = useI18n()
</script>

<template>
  <MpSheet v-model:open="open" variant="info" :title="content?.term ?? ''">
    <MpInfoSheet
      v-if="content"
      :term="content.term"
      :def="content.def"
      :icon="content.icon"
      :tone="content.tone"
      :how-label="t('screens.stats.info.how')"
      :bands-label="content.bandsLabel ?? t('screens.stats.info.bands')"
      :bands="content.bands"
      :caveats-label="t('screens.stats.info.caveats')"
      :caveats="content.caveats"
      :source="content.source"
    >
      <template v-if="content.how" #how>{{ content.how }}</template>
    </MpInfoSheet>
  </MpSheet>
</template>
