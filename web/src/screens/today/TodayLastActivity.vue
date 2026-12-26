<script setup lang="ts">
import { useI18n } from 'vue-i18n'
import type { FeedRow } from '../../api/training'
import { MpSection } from '../../components/ui'
import FeedCard from '../training/feed/FeedCard.vue'

/**
 * "Last session" (theme tpl-today / tpl-training): the newest activity as the feed draws it -
 * the same FeedCard, so its badge, figures, decimals, medal and foot line read exactly as in
 * Training and on the activity screen. The standard card at every width, as tpl-today has it (the
 * Today column is too narrow for the wide one). The whole card is a doorway to the activity.
 */
defineProps<{ row: FeedRow }>()
const { t } = useI18n()
</script>

<template>
  <div class="flex flex-col gap-3">
    <MpSection size="sm" :eyebrow="t('screens.today.last.eyebrow')" :action-label="t('screens.today.last.all')" :action-to="{ name: 'feed' }" />
    <FeedCard :row="row" />
  </div>
</template>
