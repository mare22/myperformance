<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import type { PastRace } from '../../api/training'
import { MpCard, MpList, MpRow } from '../../components/ui'
import { dateLong, distance, duration } from '../../lib/format'

/**
 * "Prošle trke": each race with its result and the gap to the goal it was run against, described
 * (no colour verdict). A race without a linked result says why (did not finish, did not start,
 * cancelled, nothing on file) - never a zero time.
 */
const props = defineProps<{ races: PastRace[] }>()
const { t, te } = useI18n()

const rows = computed(() =>
  props.races.map((r) => {
    const res = r.result
    const d = res?.goal_delta_s ?? null
    const sub = [dateLong(r.local_date), r.distance_m ? `${distance(r.distance_m)}\u00a0km` : null].filter(Boolean).join(' · ')
    let trailingSub: string | undefined
    if (res && d !== null) trailingSub = t('screens.records.past.goalDelta', { v: `${d > 0 ? '+' : d < 0 ? '−' : ''}${duration(Math.abs(d))}` })
    else if (!res) trailingSub = r.status && te(`screens.records.past.status.${r.status}`) ? t(`screens.records.past.status.${r.status}`) : t('screens.records.past.noResult')
    return {
      id: r.id,
      title: r.name,
      sub,
      trailing: res ? duration(res.elapsed_time_s) : null,
      trailingSub,
      to: res ? { name: 'activity', params: { id: res.activity_id } } : undefined,
    }
  }),
)
</script>

<template>
  <MpCard :title="t('screens.records.past.title')" icon="duotone-flag-checkered" tone="prediction" :window="t('screens.records.window')">
    <MpList>
      <MpRow v-for="r in rows" :key="r.id" icon="duotone-medal" tone="prediction" :title="r.title" :sub="r.sub" :trailing="r.trailing" :trailing-sub="r.trailingSub" :to="r.to" />
    </MpList>
  </MpCard>
</template>
