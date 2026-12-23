<script setup lang="ts">
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import type { RecordsPayload, UpcomingRace } from '../../api/training'
import { MpBignum, MpCard, MpChart, MpEmpty, MpInfoSheet, MpList, MpRow, MpSheet, type DeltaProps } from '../../components/ui'
import { dateFull, dateWeekday, distance, duration, num } from '../../lib/format'
import { capital } from '../today/today'
import { bestForDistance, estimateLines, noPredictionReason } from './records'

/**
 * The next race (theme tpl-plan race card + tpl-statistika "Procena trke"): the countdown, today's
 * prediction with its range and goal, the delta from the personal best at that distance (named),
 * and the prediction band per upcoming race (preset `racePrediction`, drawn when it adds something
 * to the number: a second race, or a personal best to set the band against). Every model, input and
 * caveat sits behind the "i"; a race the models cannot predict says so in words.
 */
const props = defineProps<{ data: RecordsPayload }>()
const { t, te } = useI18n()
const sheet = ref(false)

const upcoming = computed(() => props.data.races.upcoming)
const race = computed<UpcomingRace | null>(() => upcoming.value[0] ?? null)
const p = computed(() => race.value?.prediction ?? null)
const predictable = computed(() => !!race.value && race.value.predictable && !!p.value?.predictable && p.value.consensus_s !== null)

const subtitle = computed(() => {
  const r = race.value
  if (!r) return ''
  const when = capital(dateFull(r.local_date))
  return r.days_until > 0 ? `${when} · ${t('screens.records.race.in', { n: r.days_until }, r.days_until)}` : when
})
const pb = computed(() => (race.value ? bestForDistance(props.data.bests, race.value.distance_m) : null))
const number = computed(() => {
  const r = race.value!
  const pr = p.value!
  const delta: DeltaProps | undefined = pb.value?.best
    ? { change: pr.consensus_s! - pb.value.best.elapsed_time_s, better: 'lower', format: (v) => duration(v), base: t('screens.records.race.fromPb') }
    : undefined
  const base = [
    pr.range_s ? t('screens.records.race.range', { lo: duration(pr.range_s[0]), hi: duration(pr.range_s[1]) }) : null,
    r.distance_m ? `${distance(r.distance_m)}\u00a0km` : null,
  ]
    .filter(Boolean)
    .join(' · ')
  return {
    value: duration(pr.consensus_s),
    goal: r.goal_time_s ? t('screens.records.race.goal', { t: duration(r.goal_time_s) }) : undefined,
    delta,
    base: base || undefined,
  }
})

/** One lane per predictable upcoming race: band = the range, point = the consensus, diamond = the PB. */
const targets = computed(() =>
  upcoming.value
    .filter((r) => r.predictable && r.prediction.predictable && r.prediction.consensus_s !== null)
    .map((r) => {
      const best = bestForDistance(props.data.bests, r.distance_m)?.best
      return {
        name: r.name,
        km: r.distance_m ? r.distance_m / 1000 : undefined,
        pred: r.prediction.consensus_s,
        low: r.prediction.range_s?.[0],
        high: r.prediction.range_s?.[1],
        pb: best?.elapsed_time_s,
      }
    }),
)

const caveats = computed(() => {
  const pr = p.value
  if (!pr) return []
  const list = [t('screens.records.race.models')]
  if (pr.submaximal_inputs_only) list.push(t('screens.records.race.submaximalOnly'))
  if (pr.used_recent_form) list.push(t('screens.records.race.form', { days: pr.form_window_days }))
  if (pr.target.gain_m > 0) list.push(t('screens.records.race.course', { gain: num(pr.target.gain_m, 0), km: num(pr.target.flat_equivalent_km, 1) }))
  return list
})
const models = computed(() => (p.value ? estimateLines(t, te, p.value, duration) : []))
const later = computed(() => upcoming.value.slice(1))
</script>

<template>
  <MpCard
    v-if="race"
    tone="prediction"
    icon="duotone-flag-checkered"
    :title="race.name"
    :subtitle="subtitle"
    :info="predictable ? t('screens.records.race.info') : undefined"
    :info-open="sheet"
    @info="sheet = true"
  >
    <template v-if="predictable">
      <MpBignum size="sm" variant="tone" :label="t('screens.records.race.prediction')" :value="number.value" :goal="number.goal" :delta="number.delta" :base="number.base" />
      <MpChart v-if="targets.length > 1 || targets.some((x) => x.pb !== undefined)" preset="racePrediction" :data="{ targets }" :opts="{ window: t('screens.records.race.chartWindow') }" :label="t('screens.records.race.chart')" />
    </template>
    <MpEmpty v-else size="sm" icon="duotone-hourglass-medium" tone="prediction" :title="t('screens.records.race.noPrediction')" :text="noPredictionReason(t, race)" />
    <MpList v-if="later.length" :title="t('screens.records.race.upcoming')">
      <MpRow
        v-for="r in later"
        :key="r.id"
        icon="duotone-flag-checkered"
        tone="prediction"
        :title="r.name"
        :sub="[capital(dateWeekday(r.local_date)), r.distance_m ? `${distance(r.distance_m)}\u00a0km` : null].filter(Boolean).join(' · ')"
        :trailing="r.prediction.consensus_s !== null ? duration(r.prediction.consensus_s) : null"
      />
    </MpList>
  </MpCard>

  <MpSheet v-model:open="sheet" variant="info" :title="t('screens.records.race.term')">
    <MpInfoSheet
      :term="t('screens.records.race.term')"
      icon="duotone-flag-checkered"
      tone="prediction"
      :def="t('screens.records.race.def')"
      :how-label="t('screens.records.race.modelsLabel')"
      :caveats-label="t('screens.records.race.caveatsLabel')"
      :caveats="caveats"
    >
      <template #how>
        <ul class="flex flex-col gap-1">
          <li v-for="line in models" :key="line">{{ line }}</li>
        </ul>
      </template>
    </MpInfoSheet>
  </MpSheet>
</template>
