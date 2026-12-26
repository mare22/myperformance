<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import type { DiaryPayload } from '../../../api/nutrition'
import { MpInfoSheet, MpLink, MpList, MpRow, MpSheet } from '../../../components/ui'
import { grams, kcal, kg, num, pct } from '../../../lib/format'

/**
 * The "i" of the diary's two cards. `energy`: where the day's goal comes from - the user's own base
 * (which outranks any estimate) or Mifflin-St Jeor x the activity factor with its range, the goal
 * row's adjustment, today's training netted at the base's per-minute rate, the inputs and what is
 * missing, and every caveat the API sent. `macros`: how the goal row sets the three macros (or that
 * it sets none). Everything comes from DiaryPayload.goal / .macros, put into words; the link
 * under either goes to where the goal is set (Settings -> Profile and zones).
 */
const props = defineProps<{ day: DiaryPayload | undefined; kind: 'energy' | 'macros' | null }>()
const open = defineModel<boolean>('open', { default: false })
const { t, te } = useI18n()

const MINUS = '−'
const signedKcal = (v: number) => (v > 0 ? '+' : v < 0 ? MINUS : '') + kcal(Math.abs(v))

function caveat(code: string): string {
  const key = `nutrition.diary.caveat.${code}`
  return te(key) ? t(key) : code
}

const goal = computed(() => props.day?.goal)
/** what the estimate lacks, as the API names it -> the word for it (`nutrition.diary.basis.*`) */
const MISSING: Record<string, string> = { weight_kg: 'weight', height_cm: 'height', birth_date: 'age' }

const energyRows = computed(() => {
  const g = goal.value
  if (!g) return []
  const rows: Array<{ key: string; title: string; sub?: string; value: string | null; valueSub?: string }> = []
  const b = g.base
  if (b.source === 'athlete') {
    rows.push({ key: 'base', title: t('nutrition.diary.info.baseOwn'), value: kcal(b.kcal) })
    if (b.estimate_kcal !== null)
      rows.push({
        key: 'estimate',
        title: t('nutrition.diary.info.estimateBeside'),
        sub: t('nutrition.diary.info.estimateHow', { factor: num(b.activity_factor, 1) }),
        value: kcal(b.estimate_kcal),
        valueSub: b.estimate_low !== null && b.estimate_high !== null ? `${kcal(b.estimate_low)}–${kcal(b.estimate_high)}` : undefined,
      })
  } else {
    rows.push({
      key: 'base',
      title: t('nutrition.diary.info.baseEstimate'),
      sub: t('nutrition.diary.info.estimateHow', { factor: num(b.activity_factor, 1) }),
      value: kcal(b.kcal),
      valueSub: b.low !== null && b.high !== null ? `${kcal(b.low)}–${kcal(b.high)}` : undefined,
    })
  }
  if (b.bmr.kcal !== null)
    rows.push({
      key: 'bmr',
      title: t('nutrition.diary.info.bmr'),
      sub: t('nutrition.diary.info.bmrHow'),
      value: kcal(b.bmr.kcal),
      valueSub: b.bmr.low !== null && b.bmr.high !== null ? `${kcal(b.bmr.low)}–${kcal(b.bmr.high)}` : undefined,
    })
  if (g.adjustment_kcal) rows.push({ key: 'adjust', title: t('nutrition.diary.info.adjust'), value: signedKcal(g.adjustment_kcal) })
  const tr = g.training
  if (g.is_future) rows.push({ key: 'training', title: t('nutrition.diary.info.training'), sub: t('nutrition.diary.info.trainingFuture'), value: null })
  else if (tr.kcal !== null) {
    const sub: string[] = []
    if (tr.activities) sub.push(t('nutrition.diary.info.activities', { n: tr.activities }, tr.activities))
    else sub.push(t('nutrition.diary.info.noTraining'))
    if (tr.activities && tr.gross_kcal !== null && tr.gross_kcal !== undefined) sub.push(t('nutrition.diary.info.gross', { kcal: kcal(tr.gross_kcal) }))
    rows.push({ key: 'training', title: t('nutrition.diary.info.training'), sub: sub.join(' · ') || undefined, value: signedKcal(tr.kcal) })
  }
  rows.push({ key: 'total', title: t('nutrition.diary.info.total'), value: g.kcal === null ? null : kcal(g.kcal) })
  return rows
})

const energyCaveats = computed(() => {
  const g = goal.value
  if (!g) return []
  const out = g.caveats.map(caveat)
  if (g.base.bmr.missing.length) out.push(t('nutrition.diary.info.missing', { list: g.base.bmr.missing.map((m) => (MISSING[m] ? t(`nutrition.diary.basis.${MISSING[m]}`) : m)).join(', ') }))
  if (props.day?.freshness.stale)
    out.push(t('nutrition.diary.caveat.training_missing_energy_n', { n: props.day.freshness.activities_missing_energy }, props.day.freshness.activities_missing_energy))
  return out
})

const basis = computed(() => {
  const b = goal.value?.basis
  if (!b) return undefined
  const parts: string[] = []
  if (b.weight_kg !== null) parts.push(`${kg(b.weight_kg)} kg`)
  if (b.height_cm !== null) parts.push(`${num(b.height_cm)} cm`)
  if (b.age !== null) parts.push(t('nutrition.diary.info.age', { n: b.age }))
  if (b.sex && te(`nutrition.diary.basis.sex_${b.sex}`)) parts.push(t(`nutrition.diary.basis.sex_${b.sex}`))
  return parts.length ? t('nutrition.diary.info.basis', { list: parts.join(' · ') }) : undefined
})

const macroDef = computed(() => {
  const m = props.day?.macros
  if (!m) return ''
  if (m.mode === 'g_per_kg' && m.per_kg)
    return t('nutrition.diary.info.macrosPerKg', { p: num(m.per_kg.protein, 1), f: num(m.per_kg.fat, 1), kg: kg(m.per_kg.weight_kg) })
  if (m.mode === 'percent' && m.percent_goal)
    return t('nutrition.diary.info.macrosPercent', { p: pct(m.percent_goal.protein / 100), c: pct(m.percent_goal.carb / 100), f: pct(m.percent_goal.fat / 100) })
  if (m.reason === 'no_kcal') return t('nutrition.diary.info.macrosNoKcal')
  if (m.reason === 'no_weight') return t('nutrition.diary.info.macrosNoWeight')
  return t('nutrition.diary.info.macrosNone')
})

const macroRows = computed(() => {
  const m = props.day?.macros
  if (!m) return []
  return (['protein_g', 'carb_g', 'fat_g'] as const).map((key) => ({
    key,
    title: t(`nutrition.diary.macros.${key === 'protein_g' ? 'protein' : key === 'carb_g' ? 'carbs' : 'fat'}`),
    value: m[key].goal === null ? null : `${grams(m[key].goal)} g`,
    dot: key === 'protein_g' ? ('protein' as const) : key === 'carb_g' ? ('carbs' as const) : ('fat' as const),
  }))
})

const macroCaveats = computed(() => {
  const d = props.day
  if (!d) return []
  const out: string[] = []
  if (d.macros.clamped_kcal !== undefined || d.goal.caveats.includes('carbs_clamped')) out.push(caveat('carbs_clamped'))
  if (d.caveats.includes('macro_not_stated')) out.push(caveat('macro_not_stated'))
  if (d.goal.caveats.includes('alcohol_outside_macros') || (d.totals?.ethanol_g ?? 0) > 0) out.push(caveat('alcohol_outside_macros'))
  if (d.unparsed > 0) out.push(caveat('meals_not_costed'))
  return out
})
</script>

<template>
  <MpSheet v-model:open="open" variant="info" :title="kind === 'macros' ? t('nutrition.diary.macros.title') : t('nutrition.diary.info.term')">
    <MpInfoSheet
      v-if="day && kind === 'energy'"
      :term="t('nutrition.diary.info.term')"
      :def="t('nutrition.diary.info.def')"
      icon="duotone-fire"
      tone="kcal"
      :how-label="t('nutrition.diary.info.how')"
      :caveats-label="t('nutrition.diary.info.caveats')"
      :caveats="energyCaveats"
      :source="basis"
    >
      <template #how>
        <MpList variant="plain">
          <MpRow v-for="r in energyRows" :key="r.key" size="sm" :title="r.title" :sub="r.sub" :trailing="r.value" trailing-unit="kcal" :trailing-sub="r.valueSub" />
        </MpList>
      </template>
    </MpInfoSheet>
    <MpInfoSheet
      v-else-if="day && kind === 'macros'"
      :term="t('nutrition.diary.macros.title')"
      :def="macroDef"
      icon="duotone-chart-pie-slice"
      tone="protein"
      :how-label="t('nutrition.diary.info.macroGoals')"
      :caveats-label="t('nutrition.diary.info.caveats')"
      :caveats="macroCaveats"
    >
      <template #how>
        <MpList variant="plain">
          <MpRow v-for="r in macroRows" :key="r.key" size="sm" :title="r.title" :dot="r.dot" :trailing="r.value" />
        </MpList>
      </template>
    </MpInfoSheet>
    <!-- the base, the adjustment and the macro goal are set in Settings -> Profile and zones -->
    <div v-if="day" class="mt-4">
      <MpLink :to="{ name: 'settings-profile' }" icon="bold-arrow-right">{{ t('nutrition.diary.info.goalSettings') }}</MpLink>
    </div>
  </MpSheet>
</template>
