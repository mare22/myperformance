<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import { MpCard, MpMedal, MpMedalRow, MpSkeleton } from '../../../components/ui'
import { useRecordsQuery } from '../../../api/training/queries'
import { dateLong, duration } from '../../../lib/format'
import { useTrainingWords } from '../shared'

/**
 * The all-time bests beside the feed on desktop (theme tpl-training): the classic distances that
 * have one, each a medal that opens its history on Records. Nothing on file = no card.
 */
const { t } = useI18n()
const words = useTrainingWords()
const records = useRecordsQuery()
const PREFERRED = ['1k', '5k', '10k', 'half-marathon', 'marathon']

const bests = computed(() => {
  const list = (records.data.value?.bests ?? []).filter((b) => b.best)
  const key = (n: string) => n.toLowerCase()
  const preferred = PREFERRED.map((p) => list.find((b) => key(b.name) === p)).filter((b): b is NonNullable<typeof b> => !!b)
  return (preferred.length >= 2 ? preferred : list).slice(0, 4)
})
</script>

<template>
  <MpCard v-if="records.isPending.value || bests.length" :title="t('screens.feed.bests')" :window="t('screens.feed.windows.all')" icon="duotone-trophy" tone="gold" :action-label="t('nav.records')" :action-to="{ name: 'records' }">
    <MpSkeleton v-if="records.isPending.value" shape="row" />
    <MpMedalRow v-else>
      <MpMedal
        v-for="b in bests"
        :key="b.name"
        tone="gold"
        :label="words.effortName(b.name)"
        :value="duration(b.best!.elapsed_time_s)"
        :date="dateLong(b.best!.local_date)"
        :to="{ name: 'records', query: { d: b.name } }"
      />
    </MpMedalRow>
  </MpCard>
</template>
