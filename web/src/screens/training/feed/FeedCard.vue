<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import { MpActivityCard, type Tone } from '../../../components/ui'
import type { FeedRow } from '../../../api/training/types'
import { climb, distance, duration, hr, kcal, num, pace, pctShares } from '../../../lib/format'
import { routeShape } from '../../../lib/routeShape'
import { sportIcon, sportTone } from '../../../lib/sport'
import { medalTone, useTrainingWords } from '../shared'

/**
 * One session of the feed as the theme's activity card (tpl-training): sport tile, title and when,
 * the workout-type badge, the route picture with the best medal on it, three numbers on phone
 * (five on a wide card), the heart-rate zone bar and the foot line. A figure the sport cannot have
 * (`not_applicable`) is left out; a missing one is a dash. No route picture (treadmill, gym,
 * indoors) = the compact card, never an empty frame.
 */
const props = defineProps<{ row: FeedRow; wide?: boolean }>()
const { t } = useI18n()
const words = useTrainingWords()

const na = computed(() => new Set(props.row.not_applicable))
const shape = computed(() => routeShape(props.row.shape, props.row.shape_breaks))

type Kpi = { label: string; value: string | null; unit?: string; tone?: Tone }
const kpis = computed<Kpi[]>(() => {
  const r = props.row
  const list: Kpi[] = []
  if (!na.value.has('distance')) {
    list.push({ label: t('screens.feed.card.distance'), value: r.distance_m === null ? null : distance(r.distance_m, r.distance_m < 10000 ? 2 : 1), unit: 'km', tone: 'volume' })
    list.push({ label: t('screens.feed.card.time'), value: r.moving_time_s === null ? null : duration(r.moving_time_s), tone: 'time' })
  } else {
    list.push({ label: t('screens.feed.card.duration'), value: r.moving_time_s === null ? null : duration(r.moving_time_s), tone: 'time' })
  }
  if (!na.value.has('pace')) list.push({ label: t('screens.feed.card.pace'), value: r.pace_s_per_km === null ? null : pace(r.pace_s_per_km), unit: '/km', tone: 'pace' })
  else if (!na.value.has('elevation') && !na.value.has('distance')) list.push({ label: t('screens.feed.card.climb'), value: r.elevation_gain_m === null ? null : climb(r.elevation_gain_m), unit: 'm', tone: 'climb' })
  else list.push({ label: t('screens.feed.card.hr'), value: r.avg_hr === null ? null : hr(r.avg_hr), tone: 'hr' })
  // the wide (desktop) card has room for two more
  if (props.wide) {
    if (!list.some((k) => k.tone === 'hr')) list.push({ label: t('screens.feed.card.hr'), value: r.avg_hr === null ? null : hr(r.avg_hr), tone: 'hr' })
    if (!na.value.has('elevation') && !na.value.has('distance') && !list.some((k) => k.tone === 'climb')) {
      list.push({ label: t('screens.feed.card.climb'), value: r.elevation_gain_m === null ? null : climb(r.elevation_gain_m), unit: 'm', tone: 'climb' })
    } else if (!list.some((k) => k.tone === 'fatigue')) {
      list.push({ label: t('screens.feed.card.load'), value: r.load === null ? null : num(r.load), tone: 'fatigue' })
    }
  }
  return list
})

/** Z1..Z5 shares (0-1); undefined when the session has no zone time (no bar, not a bar of zeros). */
const zones = computed(() => {
  const z = props.row.hr_zones
  if (!z) return undefined
  const shares: Array<number | null> = [null, null, null, null, null]
  for (const zone of z) {
    const i = Math.min(zone.zone_index, 4)
    shares[i] = (shares[i] ?? 0) + zone.share_pct / 100
  }
  return shares
})

const footStart = computed(() => {
  const z = props.row.hr_zones
  if (!z) return props.row.derived.metrics ? undefined : t('screens.feed.card.notDerived')
  // the shares of the bar, rounded together (they add up to 100, as on the activity's zone card)
  const shares = zones.value ?? []
  const text = pctShares(shares)
  return shares
    .map((share, i) => ({ i, share: share ?? 0 }))
    .sort((a, b) => b.share - a.share)
    .slice(0, props.wide ? 3 : 2)
    .filter((zone) => zone.share >= 0.01)
    .map((zone) => `Z${zone.i + 1} ${text[zone.i]}`)
    .join(' · ')
})

const footEnd = computed(() => {
  const r = props.row
  const parts: string[] = []
  if (r.medals) {
    const n = r.medals.gold + r.medals.silver + r.medals.bronze
    // one medal sits on the route picture; more (or one without a picture) are counted in words
    if (n > 1 || !shape.value) parts.push(t('screens.feed.card.medals', { n }, n))
  }
  if (r.avg_hr !== null && !kpis.value.some((k) => k.tone === 'hr')) parts.push(t('screens.feed.card.hrShort', { v: hr(r.avg_hr) }))
  if (r.rpe) parts.push(t('screens.feed.card.rpe', { v: num(r.rpe.value, Number.isInteger(r.rpe.value) ? 0 : 1) }))
  if (!shape.value && !na.value.has('distance') && !r.has_gps) parts.push(t('screens.feed.card.noGps'))
  if (r.calories !== null && na.value.has('distance') && !props.wide) parts.push(`${kcal(r.calories)}\u00a0kcal`)
  return parts.join(' · ') || undefined
})

const medal = computed(() => {
  const m = props.row.medals
  const tone = medalTone(m?.top.pr_rank)
  if (!m || !tone || !shape.value) return undefined
  return { tone, label: t(`screens.feed.medal.${m.top.pr_rank}`, { name: words.effortName(m.top.name) }) }
})
</script>

<template>
  <MpActivityCard
    :to="{ name: 'activity', params: { id: row.id } }"
    :title="words.title(row)"
    :subtitle="words.when(row)"
    :icon="sportIcon(row.sport_type)"
    :tone="sportTone(row.sport_type)"
    :badge="words.workoutBadge(row.workout_type)"
    :route="shape"
    :layout="shape ? (wide ? 'wide' : undefined) : 'compact'"
    :kpis="kpis"
    :zones="zones"
    :foot-start="footStart"
    :foot-end="footEnd"
    :medal="medal"
  />
</template>
