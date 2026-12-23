<script setup lang="ts">
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { MpCard, MpInfoSheet, MpList, MpMedal, MpMedalRow, MpRow, MpSheet } from '../../../components/ui'
import type { ActivityBestEffort } from '../../../api/training/types'
import { duration, num, pace } from '../../../lib/format'
import { medalTone, useTrainingWords } from '../shared'

/**
 * Best efforts (Strava): the medals Strava gave when the session was run (gold = a personal best
 * then, silver and bronze the second and third) as tappable medals that open that distance's
 * history on Rekordi, then every effort of the session with its time, pace and its place today
 * among all efforts of that distance on file. `medals` renders the row alone (the headline area),
 * `list` the card.
 */
const props = defineProps<{ efforts: ActivityBestEffort[]; part: 'medals' | 'list' }>()
const { t } = useI18n()
const words = useTrainingWords()
const info = ref(false)

const ranked = computed(() => props.efforts.filter((e) => medalTone(e.pr_rank)).sort((a, b) => (a.pr_rank ?? 9) - (b.pr_rank ?? 9) || (b.distance_m ?? 0) - (a.distance_m ?? 0)))
function place(e: ActivityBestEffort): string | undefined {
  if (e.is_best) return t('screens.activity.efforts.best')
  if (e.rank !== null) return t('screens.activity.efforts.rank', { rank: num(e.rank), of: num(e.of) })
  return undefined
}
/** Rekordi opens on that distance's history (`?d=`). */
const to = (e: ActivityBestEffort) => ({ name: 'records', query: { d: e.name } })
</script>

<template>
  <MpMedalRow v-if="part === 'medals' && ranked.length">
    <MpMedal
      v-for="e in ranked.slice(0, 4)"
      :key="e.name"
      :tone="medalTone(e.pr_rank)!"
      :label="words.effortName(e.name)"
      :value="duration(e.elapsed_time_s)"
      :date="place(e)"
      :to="to(e)"
    />
  </MpMedalRow>
  <template v-else-if="part === 'list' && efforts.length">
    <MpCard :title="t('screens.activity.sections.efforts')" :window="String(efforts.length)" icon="duotone-medal" tone="gold" :info="t('screens.activity.efforts.info')" :info-open="info" @info="info = true">
      <MpList variant="plain">
        <MpRow
          v-for="e in efforts"
          :key="e.name"
          :to="to(e)"
          :dot="medalTone(e.pr_rank) ?? 'neutral'"
          :title="words.effortName(e.name)"
          :sub="[e.pace_s_per_km === null ? null : `${pace(e.pace_s_per_km)} /km`, place(e), e.pr_rank ? t('screens.activity.efforts.prRank', { n: e.pr_rank }) : null].filter(Boolean).join(' · ')"
          :trailing="e.elapsed_time_s === null ? null : duration(e.elapsed_time_s)"
        />
      </MpList>
    </MpCard>
    <MpSheet v-model:open="info" :title="t('screens.activity.sections.efforts')" variant="info">
      <MpInfoSheet :term="t('screens.activity.sections.efforts')" icon="duotone-medal" tone="gold" :def="t('screens.activity.efforts.def')" />
    </MpSheet>
  </template>
</template>
