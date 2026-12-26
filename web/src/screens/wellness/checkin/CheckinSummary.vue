<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import type { Baseline, CheckinDayPayload, WellnessField, WellnessFieldKey, WellnessFlag } from '../../../api/wellness'
import { MpBadge, MpBignum, MpCard, MpCardNote, MpKpi, MpKpiGrid, type DeltaProps, type Tone } from '../../../components/ui'
import { dateRange, hoursMinutes, kg, num } from '../../../lib/format'
import { betterOf } from '../../../lib/polarity'

/**
 * What a saved morning says against the 30 days before it:
 * each answered field as a tile with a delta that names its baseline ("vs the 30-day average"), the
 * five scales' sum when all five are answered, and in words how many mornings the baseline is
 * made of - each field has its own n (a morning can skip a field), so the note says the range and
 * a tile whose n is not the most says its own. Under `registry.baseline.min_n` mornings no delta
 * is drawn - the tile says so. A delta is coloured by the field's polarity from the registry
 * (`betterOf`, the same rule as the tiles on Today): a shorter sleep, a lower HRV, a
 * higher resting pulse or a lower 1-5 answer (5 is always good) is red, the other way green;
 * weight has no polarity and is never judged.
 */
const props = defineProps<{ payload: CheckinDayPayload }>()
const { t } = useI18n()

const record = computed(() => props.payload.record)
const minN = computed(() => props.payload.registry.baseline.min_n)
const days = computed(() => props.payload.registry.baseline.days)

function sleepDelta(abs: number): string {
  const minutes = Math.round(abs / 60)
  return minutes < 60 ? `${minutes} min` : `${hoursMinutes(abs)} h`
}

interface Tile {
  key: WellnessFieldKey
  label: string
  value: string
  unit?: string
  tone: Tone
  delta?: DeltaProps
  sub?: string
}

/** The answered fields' baselines (and the composite's), to say how many mornings each average is. */
const counts = computed<number[]>(() => {
  const r = record.value
  if (!r) return []
  const keys: string[] = props.payload.registry.fields.filter((f) => f.active && typeof r[f.key as keyof typeof r] === 'number').map((f) => f.key)
  if (r.composite !== null) keys.push('composite')
  return keys.map((k) => props.payload.baseline[k as keyof typeof props.payload.baseline]?.n).filter((n): n is number => typeof n === 'number' && n > 0)
})
const mostN = computed(() => (counts.value.length ? Math.max(...counts.value) : 0))

function deltaFor(f: WellnessField, value: number, b: Baseline | undefined, format: (abs: number) => string): Pick<Tile, 'delta' | 'sub'> {
  if (!b || b.mean === null || b.n < minN.value) return { sub: t('wellness.checkin.summary.fewMornings', { n: b?.n ?? 0, min: minN.value }) }
  // the card names the baseline once (title + window), so the tiles' pills do not repeat it; a
  // field averaged over fewer mornings than the others says its own n
  const sub = b.n !== mostN.value ? t('wellness.checkin.summary.tileN', { n: b.n }, b.n) : undefined
  return { delta: { change: value - b.mean, better: betterOf(f.polarity), format, base: t('wellness.checkin.summary.base', { days: days.value }), baseParent: true }, sub }
}

const tiles = computed<Tile[]>(() => {
  const r = record.value
  if (!r) return []
  const out: Tile[] = []
  for (const f of props.payload.registry.fields) {
    if (!f.active) continue
    const key = f.key
    const raw = r[key as keyof typeof r]
    if (typeof raw !== 'number') continue
    const b = props.payload.baseline[key]
    const label = t(`wellness.checkin.fields.${key}`)
    if (f.type === 'duration') out.push({ key, label, value: hoursMinutes(raw), unit: 'h', tone: 'recovery', ...deltaFor(f, raw, b, sleepDelta) })
    else if (f.type === 'likert') out.push({ key, label, value: num(raw), unit: '/ 5', tone: 'recovery', ...deltaFor(f, raw, b, (a) => num(a, 1)) })
    else if (key === 'weight_kg') out.push({ key, label, value: kg(raw), unit: 'kg', tone: 'weight', ...deltaFor(f, raw, b, (a) => `${kg(a)} kg`) })
    else {
      const unit = f.unit ? t(`wellness.units.${f.unit}`) : undefined
      const digits = Number.isInteger(raw) ? 0 : 1
      out.push({ key, label, value: num(raw, digits), unit, tone: 'hr', ...deltaFor(f, raw, b, (a) => `${num(a, 0)}${unit ? ` ${unit}` : ''}`) })
    }
  }
  return out
})

const composite = computed(() => {
  const r = record.value
  if (!r || r.composite === null) return null
  const b = props.payload.baseline.composite
  const delta: DeltaProps | undefined =
    b && b.mean !== null && b.n >= minN.value ? { change: r.composite - b.mean, better: betterOf(props.payload.registry.composite.polarity), format: (a) => num(a, 1), base: t('wellness.checkin.summary.base', { days: days.value }) } : undefined
  return { value: num(r.composite), goal: `/ ${props.payload.registry.composite.max}`, delta }
})

/** "The average is from 23 mornings (15 Oct – 13 Nov)", or "from 17–23 mornings" when the fields differ. */
const basis = computed(() => {
  const b = props.payload.baseline.composite ?? props.payload.baseline.fatigue ?? Object.values(props.payload.baseline)[0]
  if (!b) return null
  const ns = counts.value
  if (!ns.length) return t('wellness.checkin.summary.noBaseline', { days: days.value })
  const lo = Math.min(...ns)
  const hi = Math.max(...ns)
  const range = dateRange(b.from, b.to)
  return lo === hi
    ? t('wellness.checkin.summary.basis', { n: num(hi), range }, hi)
    : t('wellness.checkin.summary.basisRange', { min: num(lo), max: num(hi), range }, hi)
})

const flags = computed(() => Object.entries(record.value?.flags ?? {}).filter(([, on]) => on).map(([k]) => k as WellnessFlag))
</script>

<template>
  <MpCard v-if="record" :title="t('wellness.checkin.summary.title')" icon="duotone-check-circle" tone="recovery" :window="t('wellness.checkin.summary.window', { days })">
    <MpBignum
      v-if="composite"
      :value="composite.value"
      :goal="composite.goal"
      :label="t('wellness.checkin.summary.composite')"
      :delta="composite.delta"
      size="sm"
      layout="row"
    />
    <MpBignum v-else :value="num(record.answered)" :goal="t('wellness.checkin.summary.of', { of: record.of })" :label="t('wellness.checkin.summary.answered')" size="sm" layout="row" />
    <MpKpiGrid :cols="2">
      <MpKpi v-for="tile in tiles" :key="tile.key" size="sm" :label="tile.label" :value="tile.value" :unit="tile.unit" :tone="tile.tone" :delta="tile.delta" :sub="tile.sub" />
    </MpKpiGrid>
    <div v-if="flags.length" class="flex flex-wrap gap-2">
      <MpBadge v-for="f in flags" :key="f" tone="coach" variant="outline">{{ t(`wellness.checkin.flags.${f}`) }}</MpBadge>
    </div>
    <MpCardNote v-if="record.note" mono>{{ record.note }}</MpCardNote>
    <MpCardNote v-if="basis">{{ basis }}</MpCardNote>
  </MpCard>
</template>
