<script setup lang="ts">
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import type { RouteLocationRaw } from 'vue-router'
import type { MaxCard, PercentRow } from '../../api/strength'
import { MpBignum, MpButton, MpCard, MpCardNote, MpField, MpInput, MpInputGroup, MpTable, type TableColumn } from '../../components/ui'
import { num, parseDecimal, pct } from '../../lib/format'
import { liftAlt, liftDate, liftKg, liftName } from './strength'

/**
 * One lift's max card: a one-rep max only from a single on file (a tested max or a logged
 * one-rep set, heaviest wins) with the
 * 40-100 % table to read in the gym ("55-60 % od maksimale"), rounded to the bar's step with the
 * plates per side; without a single, the heaviest set ("5 × 70 kg") labelled not a one-rep max
 * and no table - never an estimate. The heavy-set line (>= 80 %) and when it was last lifted are
 * descriptions, not verdicts. The same card on Statistika -> Snaga and on the lift's history.
 */
const props = defineProps<{
  card: MaxCard
  today: string
  /** the bar's rounding step (kg) for the percentage calculator */
  step?: number
  /** the table open at first (the history page); on the tab it opens on a tap */
  open?: boolean
  /** the lift's history (the card header's action) */
  to?: RouteLocationRaw
  /** "Upiši testirani maksimum" for this lift */
  canTest?: boolean
  /** a tile among others (Statistika): the why of a missing table is said once, not on every card */
  compact?: boolean
}>()
const emit = defineEmits<{ test: [] }>()
const { t } = useI18n()

const showTable = ref(!!props.open)
const one = computed(() => props.card.one_rm)
const title = computed(() => liftName(props.card))
const kgUnit = computed(() => t('strength.units.kg'))

const source = computed(() => {
  const d = props.card.one_rm_dates
  if (!d) return ''
  const parts: string[] = []
  if (d.tested.length) parts.push(t('strength.max.tested', { dates: d.tested.map((x) => liftDate(x, props.today)).join(', ') }))
  if (d.logged.length) parts.push(t(d.tested.length ? 'strength.max.liftedToo' : 'strength.max.logged', { dates: d.logged.map((x) => liftDate(x, props.today)).join(', ') }))
  return parts.join(' · ')
})
const ratio = computed(() => (props.card.bodyweight_ratio !== null ? t('strength.max.ratio', { r: num(props.card.bodyweight_ratio, 2) }) : null))

const heavyLine = computed(() => {
  const h = props.card.heavy
  if (!h) return null
  const last = h.last
  const head = t('strength.max.heavyLast', { kg: liftKg(h.threshold_kg), pct: pct(h.pct / 100, 0) })
  if (!last) return `${head}: ${t('strength.max.heavyNone')}`
  const ago = last.days_ago === null ? '' : last.days_ago <= 0 ? t('strength.max.today') : t('strength.max.daysAgo', { n: last.days_ago }, last.days_ago)
  return `${head}: ${liftDate(last.local_date, props.today)}${ago ? ` · ${ago}` : ''}`
})
const sinceLine = computed(() => {
  const s = props.card.heavy?.since
  if (!s) return null
  return t('strength.max.since', { set: `${num(s.reps)} × ${liftKg(s.weight_kg)} ${kgUnit.value}`, pct: pct(s.pct / 100, 0) })
})
const caveats = computed(() =>
  props.card.caveats
    .filter((c) => c.code !== 'no_single')
    .map((c) => {
      if (c.code === 'heavier_set') return t('strength.max.caveat.heavier_set', { set: `${num(props.card.heaviest.reps)} × ${liftKg(props.card.heaviest.weight_kg)} ${kgUnit.value}` })
      return t(`strength.max.caveat.${c.code}`)
    }),
)

type Row = { key: number; pct: string; kg: string; plates: string | null; heavy: boolean }
const hasPlates = computed(() => props.card.percentages.some((p) => p.plates !== null))
function platesText(p: PercentRow): string | null {
  if (p.plates === null) return null
  return p.plates.length ? p.plates.map((x) => liftKg(x)).join(' + ') : t('strength.max.emptyBar')
}
const rows = computed<Row[]>(() =>
  [...props.card.percentages].reverse().map((p) => ({ key: p.pct, pct: pct(p.pct / 100, 0), kg: liftKg(p.kg), plates: platesText(p), heavy: p.heavy })),
)
const columns = computed<TableColumn<Row>[]>(() => {
  const cols: TableColumn<Row>[] = [
    { key: 'pct', label: t('strength.max.col.pct'), title: true },
    { key: 'kg', label: t('strength.max.col.kg'), num: true, unit: kgUnit.value },
  ]
  if (hasPlates.value) cols.push({ key: 'plates', label: t('strength.max.col.plates'), num: true, variant: 'muted' })
  return cols
})

// "57,5 %": the calculator for a percentage between the table's steps
const typed = ref('')
const calc = computed(() => {
  const o = one.value
  const v = parseDecimal(typed.value)
  if (!o || v === null || Number.isNaN(v) || v <= 0 || v > 120) return null
  const exact = (o.weight_kg * v) / 100
  const step = props.step ?? 2.5
  const rounded = Math.floor(exact / step + 0.5) * step
  return t('strength.max.calcResult', { exact: liftKg(Math.round(exact * 10) / 10), kg: liftKg(rounded) })
})
</script>

<template>
  <MpCard :title="title" :subtitle="liftAlt(card) ?? undefined" icon="duotone-trophy" tone="strength" :action-label="to ? t('strength.max.history') : undefined" :action-to="to">
    <template v-if="one">
      <MpBignum :value="liftKg(one.weight_kg)" :unit="kgUnit" :label="t('strength.max.oneRm')" :status="{ text: one.source === 'tested' ? t('strength.max.badgeTested') : t('strength.max.badgeLogged'), tone: 'strength' }" />
      <MpCardNote>{{ [source, ratio].filter(Boolean).join(' · ') }}</MpCardNote>
      <MpCardNote v-if="heavyLine">{{ heavyLine }}</MpCardNote>
      <MpCardNote v-if="sinceLine">{{ sinceLine }}</MpCardNote>
    </template>
    <template v-else>
      <MpBignum :value="`${num(card.heaviest.reps)} × ${liftKg(card.heaviest.weight_kg)}`" :unit="kgUnit" :label="t('strength.max.heaviest')" />
      <MpCardNote>{{ t('strength.max.notOneRm', { date: liftDate(card.heaviest.local_date, today) }) }}</MpCardNote>
      <MpCardNote v-if="!compact">{{ t('strength.max.noTable') }}</MpCardNote>
    </template>
    <MpCardNote v-for="c in caveats" :key="c">{{ c }}</MpCardNote>

    <template v-if="one && card.percentages.length">
      <MpButton v-if="!open" variant="ghost" size="sm" :icon-end="showTable ? 'bold-caret-up' : 'bold-caret-down'" :pressed="showTable" @click="showTable = !showTable">{{ t('strength.max.percentages') }}</MpButton>
      <template v-if="showTable">
        <MpTable :columns="columns" :rows="rows" :row-key="(r) => r.key" :row-state="(r) => (r.heavy && r.key === card.heavy?.pct ? 'today' : undefined)" density="compact" :caption="t('strength.max.tableCaption', { kg: liftKg(one.weight_kg) })" />
        <MpField :label="t('strength.max.calc')" :hint="calc ?? t('strength.max.calcHint', { step: liftKg(step ?? 2.5) })">
          <MpInputGroup unit="%" tone="strength">
            <MpInput v-model="typed" inputmode="decimal" autocomplete="off" num :placeholder="num(57.5, 1)" />
          </MpInputGroup>
        </MpField>
      </template>
    </template>
    <template v-if="canTest" #footer>
      <MpButton variant="secondary" size="sm" icon="regular-plus" @click="emit('test')">{{ t('strength.max.addTest') }}</MpButton>
    </template>
  </MpCard>
</template>
