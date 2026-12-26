<script setup lang="ts">
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import type { RecordsPayload } from '../../api/training'
import { MpAlert, MpCard, MpEmpty, MpInfoSheet, MpMedal, MpMedalRow, MpSheet } from '../../components/ui'
import { date, dateLong, duration, num } from '../../lib/format'
import { bestEffortName } from './records'

/**
 * "Personal bests" (Strava's medals): one gold medal per standard distance with its all-time best,
 * shortest first; a record set in the last seven days glows "New". A medal is a button: it picks
 * that distance for the history below. What best efforts are and how complete they are sits behind
 * the "i"; a partial coverage is said on the card.
 */
const NEW_DAYS = 7
const props = defineProps<{ data: RecordsPayload }>()
const emit = defineEmits<{ pick: [name: string] }>()
const { t, te } = useI18n()
const sheet = ref(false)

const medals = computed(() =>
  props.data.bests
    .filter((b) => b.best)
    .map((b) => {
      const best = b.best!
      const days = Math.round((Date.parse(props.data.today) - Date.parse(best.local_date)) / 86_400_000)
      return {
        name: b.name,
        label: bestEffortName(t, te, b.name),
        value: duration(best.elapsed_time_s),
        date: date(best.local_date),
        isNew: days >= 0 && days <= NEW_DAYS,
      }
    }),
)
const partial = computed(() => !props.data.coverage.complete || props.data.coverage.pending > 0)
const caveats = computed(() => {
  const c = props.data.coverage
  const list = [t('screens.records.bests.elapsed')]
  if (c.earliest_effort_date) list.push(t('screens.records.bests.since', { date: dateLong(c.earliest_effort_date) }))
  if (partial.value) list.push(t('screens.records.bests.coverage', { n: num(c.enriched_activities, 0), m: num(c.total_activities, 0) }))
  return list
})
</script>

<template>
  <MpCard :title="t('screens.records.bests.title')" icon="duotone-trophy" tone="gold" :window="t('screens.records.window')" :info="t('screens.records.bests.info')" :info-open="sheet" @info="sheet = true">
    <MpMedalRow v-if="medals.length">
      <MpMedal
        v-for="m in medals"
        :key="m.name"
        tone="gold"
        :label="m.label"
        :value="m.value"
        :date="m.date"
        :is-new="m.isNew"
        :new-text="t('screens.records.bests.isNew')"
        @click="emit('pick', m.name)"
      />
    </MpMedalRow>
    <MpEmpty v-else size="sm" icon="duotone-medal" tone="gold" :title="t('screens.records.bests.empty')" :text="t('screens.records.bests.emptyText')" />
    <MpAlert v-if="partial" tone="info" variant="compact" :text="t('screens.records.bests.coverage', { n: num(data.coverage.enriched_activities, 0), m: num(data.coverage.total_activities, 0) })" />
  </MpCard>

  <MpSheet v-model:open="sheet" variant="info" :title="t('screens.records.bests.term')">
    <MpInfoSheet
      :term="t('screens.records.bests.term')"
      icon="duotone-trophy"
      tone="gold"
      :def="t('screens.records.bests.def')"
      :caveats-label="t('screens.records.bests.caveatsLabel')"
      :caveats="caveats"
    />
  </MpSheet>
</template>
