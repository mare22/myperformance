<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import { useClosedJournalQuery, type JournalEntry } from '../../../api/wellness'
import { MpButton, MpEmpty, MpList, MpRow, MpSkeletonRow } from '../../../components/ui'
import { PageFeed } from '../../../layouts/templates'
import { stretchStart } from '../../../lib/body'
import { dateLong, dateWeekday, num } from '../../../lib/format'
import { bodyIcon, bodyTone, useBodyWords } from './words'

/**
 * "Prošlo" (/telo/proslo, GET /wellness/journal/closed): every injury and illness that is over,
 * the most recently closed first, each a doorway to its page, where the whole thread still is
 * and "Vratilo se" continues it. A row says the days of the stretch that was closed (since the
 * record last came back, when it ever did): the days the API's count beside them is about.
 */
const { t } = useI18n()
const words = useBodyWords()
const query = useClosedJournalQuery()
const data = computed(() => query.data.value ?? null)

/** a day of this year with its weekday, a day of another year with the year */
const day = (iso: string) => (data.value && iso.slice(0, 4) === data.value.today.slice(0, 4) ? dateWeekday(iso) : dateLong(iso))
function sub(entry: JournalEntry): string {
  const from = data.value ? stretchStart(entry, data.value.today) : entry.date
  const parts = [`${day(from)} – ${entry.resolved_on ? day(entry.resolved_on) : t('wellness.body.closed.noDate')}`]
  if (entry.day !== null) parts.push(t('wellness.body.record.lasted', { n: num(entry.day) }, entry.day))
  return parts.join(' · ')
}
</script>

<template>
  <PageFeed :title="t('wellness.body.closed.title')" :back="{ name: 'body' }" :eyebrow="t('wellness.body.title')" eyebrow-tone="recovery" :heading="t('wellness.body.closed.title')">
    <MpList v-if="!data && query.isPending.value"><MpSkeletonRow v-for="n in 3" :key="n" tile /></MpList>
    <MpEmpty v-else-if="!data" variant="card" tone="recovery" icon="duotone-wifi-slash" :title="t('wellness.error')">
      <template #actions><MpButton variant="secondary" icon="regular-arrow-clockwise" @click="query.refetch()">{{ t('common.retry') }}</MpButton></template>
    </MpEmpty>
    <MpEmpty v-else-if="!data.entries.length" variant="card" tone="neutral" icon="duotone-check-circle" :title="t('wellness.body.closed.empty')" :text="t('wellness.body.closed.emptyText')" />
    <MpList v-else>
      <MpRow v-for="entry in data.entries" :key="entry.id" :title="words.title(entry)" :sub="sub(entry)" wrap :icon="bodyIcon(entry.type)" :tone="bodyTone(entry.type)" :to="{ name: 'body-entry', params: { id: entry.id } }" />
    </MpList>
  </PageFeed>
</template>
