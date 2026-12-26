<script setup lang="ts">
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import type { RecoveryField, TodayPayload, TsbBandKey } from '../../api/training'
import { MpBignum, MpInfoSheet, MpLink, MpReadiness, MpSheet, type DeltaProps, type IconName } from '../../components/ui'
import { date, hoursMinutes, num, signed } from '../../lib/format'
import { formText, trendChange, useLoadDelta } from '../../lib/load'
import { betterOf } from '../../lib/polarity'

/**
 * The Today hero (theme tpl-today `.mp-readiness`): form (TSB) as the big number with its band in
 * words, the morning's sleep / HRV / resting HR against the user's own 28 days. The three come
 * from the morning check-in, so each tile opens it (today's: to write it, or to see and correct
 * what was written), and while it is not in the words end with a link to it. Bands, time
 * constants and tiers come from the payload; the words describe, they never prescribe. A tile's change is green or red by the field's polarity
 * (`betterOf`, shared with the check-in summary).
 */
const props = defineProps<{ data: TodayPayload }>()
const { t } = useI18n()
const loadDelta = useLoadDelta()
const sheet = ref(false)

const form = computed(() => (props.data.form.available ? props.data.form : null))
const band = computed<TsbBandKey | null>(() => form.value?.tsb_band?.key ?? null)
const window = computed(() => {
  const asOf = props.data.form.as_of
  return !asOf || asOf === props.data.today ? t('ui.today') : date(asOf)
})

const number = computed(() => {
  const f = form.value
  if (!f || f.tsb === null) return { value: null as string | null }
  const delta = loadDelta(trendChange(f.trend, 'tsb', 1), 1)
  return {
    value: formText(f.tsb),
    delta,
    status: band.value ? { text: t(`screens.today.tsbBand.${band.value}`), tone: 'info' as const } : undefined,
  }
})

const fields = computed(() => {
  const by: Partial<Record<RecoveryField['key'], RecoveryField>> = {}
  for (const f of props.data.recovery.fields) by[f.key] = f
  return by
})
const baseDays = computed(() => props.data.recovery.fields[0]?.baseline.days ?? 28)

function tile(key: RecoveryField['key'], label: string, icon: IconName, show: (v: number) => string, unit?: string) {
  const f = fields.value[key]
  const value = f && f.today !== null ? show(f.today) : null
  const better = betterOf(f?.polarity)
  return {
    key,
    label,
    icon,
    tone: 'recovery' as const,
    value,
    unit,
    delta: f && f.delta !== null ? { change: f.delta, better, format: key === 'sleep_secs' ? hoursMinutes : (v: number) => num(v, key === 'hrv_rmssd' ? 1 : 0), base: t('screens.today.readiness.base', { days: baseDays.value }) } satisfies DeltaProps : undefined,
    to: { name: 'checkin' },
  }
}
const tiles = computed(() => [
  tile('sleep_secs', t('screens.today.readiness.sleep'), 'duotone-moon-stars', hoursMinutes),
  tile('hrv_rmssd', t('screens.today.readiness.hrv'), 'duotone-pulse', (v) => num(v, 0), 'ms'),
  tile('resting_hr', t('screens.today.readiness.rhr'), 'duotone-heartbeat', (v) => num(v, 0)),
])
const anyDelta = computed(() => tiles.value.some((x) => x.delta))

/** The words: the band in one sentence (its key phrase strong), then the night's sleep, then what is missing. */
const words = computed(() => {
  const out: { strong?: string; text: string[] } = { text: [] }
  if (band.value) {
    out.strong = t(`screens.today.words.${band.value}.strong`)
    out.text.push(t(`screens.today.words.${band.value}.rest`))
  } else if (!form.value) {
    out.text.push(t('screens.today.words.noForm'))
  }
  const sleep = fields.value.sleep_secs
  if (sleep && sleep.delta !== null) {
    const minutes = Math.round(sleep.delta / 60)
    const key = minutes > 0 ? 'sleepMore' : minutes < 0 ? 'sleepLess' : 'sleepSame'
    out.text.push(' ' + t(`screens.today.words.${key}`, { d: `${num(Math.abs(minutes), 0)}\u00a0min`, days: baseDays.value }))
  }
  if (form.value && form.value.as_of !== props.data.today) out.text.push(' ' + t('screens.today.words.asOf', { date: date(form.value.as_of) }))
  // last: the link to the check-in follows this sentence
  if (!props.data.recovery.checked_in) out.text.push(' ' + t('screens.today.words.noCheckin'))
  return out
})

/* ---- the "i": the bands and time constants the API sent, the evidence tier, the limits ---- */
const sheetBands = computed(() => {
  const b = props.data.thresholds.tsb
  const f = (v: number) => signed(v, 0)
  const rows: Array<{ key: TsbBandKey; value: string }> = [
    { key: 'very_fresh', value: t('screens.today.sheet.above', { v: f(b.very_fresh) }) },
    { key: 'fresh', value: t('screens.today.sheet.between', { a: f(b.fresh), b: f(b.very_fresh) }) },
    { key: 'neutral', value: t('screens.today.sheet.between', { a: f(b.neutral), b: f(b.fresh) }) },
    { key: 'loaded', value: t('screens.today.sheet.between', { a: f(b.loaded), b: f(b.neutral) }) },
    { key: 'deep', value: t('screens.today.sheet.below', { v: f(b.loaded) }) },
  ]
  return rows.map((r) => ({ label: t(`screens.today.tsbBand.${r.key}`), value: r.value, tone: r.key === band.value ? ('form' as const) : ('neutral' as const) }))
})
const caveats = computed(() => {
  const list = [t('screens.today.sheet.tier', { tier: props.data.metrics.tsb.tier })]
  const f = form.value
  if (f && !f.ctl_settled) list.push(t('screens.today.sheet.warmup', { days: f.days_of_history, ctl: props.data.thresholds.ctl_days }))
  if (f && f.acwr !== null) list.push(t('screens.today.sheet.acwr', { value: num(f.acwr, 2) }))
  list.push(t('screens.today.sheet.recovery', { days: baseDays.value, n: props.data.recovery.min_baseline_n }))
  return list
})
</script>

<template>
  <MpReadiness
    :title="t('screens.today.readiness.title')"
    :window="window"
    :info="t('screens.today.readiness.info')"
    tone="form"
    :base="anyDelta ? t('screens.today.readiness.base', { days: baseDays }) : undefined"
    :tiles="tiles"
    @info="sheet = true"
  >
    <template #number>
      <MpBignum variant="tone" :label="t('screens.today.readiness.form')" :value="number.value" :delta="number.delta" :status="number.status" />
    </template>
    <template #words>
      <strong v-if="words.strong">{{ words.strong }}</strong>{{ words.text.join('') }}
      <MpLink v-if="!data.recovery.checked_in" :to="{ name: 'checkin' }">{{ t('screens.today.words.checkinLink') }}</MpLink>
    </template>
  </MpReadiness>

  <MpSheet v-model:open="sheet" variant="info" :title="t('screens.today.sheet.term')">
    <MpInfoSheet
      :term="t('screens.today.sheet.term')"
      icon="duotone-battery-charging"
      tone="form"
      :def="t('screens.today.sheet.def')"
      :how-label="t('screens.today.sheet.howLabel')"
      :bands-label="t('screens.today.sheet.bandsLabel')"
      :bands="sheetBands"
      :caveats-label="t('screens.today.sheet.caveatsLabel')"
      :caveats="caveats"
      :source="t('screens.today.sheet.source', { tier: data.metrics.tsb.tier })"
    >
      <template #how>{{ t('screens.today.sheet.how', { ctl: data.thresholds.ctl_days, atl: data.thresholds.atl_days }) }}</template>
    </MpInfoSheet>
  </MpSheet>
</template>
