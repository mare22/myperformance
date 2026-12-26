<script setup lang="ts">
import { computed, nextTick, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { usePinMusclesMutation, type Muscle, type MuscleGroup as GroupKey, type MuscleRow as BoardRow, type StrengthOverviewPayload } from '../../api/strength'
import { MpMuscleList, MpSheet, type MuscleGroup, type MuscleRow } from '../../components/ui'
import { num } from '../../lib/format'
import { arcOf, pinsAfter } from '../../lib/strengthPage'
import { useStrengthWords } from '../strength/strength'
import StatsInfo from './StatsInfo.vue'
import type { InfoContent } from './stats'
import { useLiftWords } from './strengthTab'

/**
 * The sheet "Muscles" of the Strength page: all seventeen muscles in their groups, each with the
 * hard sets of its last day and the days since. A star pins a muscle to the page (the API's
 * `max_pins` at most: one more star does nothing until another is released), a tap on a name
 * filters the page's list to that muscle. Its "i" stands in for the sheet while it is read: one
 * panel at a time, and the sheet comes back when the explanation closes.
 */
const props = defineProps<{ page: StrengthOverviewPayload }>()
const open = defineModel<boolean>('open', { default: false })
const emit = defineEmits<{ select: [muscle: Muscle] }>()
const { t } = useI18n()
const words = useStrengthWords()
const lift = useLiftWords()
const pins = usePinMusclesMutation()

const bounds = computed(() => props.page.bounds)
const pinned = computed(() => props.page.muscles.filter((m) => m.pinned))

function reading(m: BoardRow): string {
  const name = words.muscleLabel(m.muscle)
  if (m.days === null) return t('screens.stats.strengthTab.ring.never', { name })
  return t('screens.stats.strengthTab.ring.label', { name, age: lift.ago(m.days), n: num(m.hard_sets) })
}

const groups = computed<MuscleGroup[]>(() => {
  const out: MuscleGroup[] = []
  const at = new Map<GroupKey, MuscleRow[]>()
  for (const m of props.page.muscles) {
    let rows = at.get(m.group)
    if (!rows) {
      rows = []
      at.set(m.group, rows)
      out.push({ key: m.group, title: t(`screens.stats.strengthTab.groups.${m.group}`), rows })
    }
    const name = words.muscleLabel(m.muscle)
    rows.push({
      key: m.muscle,
      name,
      pinned: m.pinned,
      sets: m.hard_sets === null ? null : num(m.hard_sets),
      days: m.days === null ? null : num(m.days),
      progress: arcOf(m.hard_sets, bounds.value.full_sets),
      fade: m.state ?? undefined,
      starLabel: t('screens.stats.strengthTab.sheet.star', { name }),
      label: reading(m),
    })
  }
  return out
})

/** The first star starts from the five on the page: until then they are the API's choice, and stay pinned. */
function pin(key: string, on: boolean): void {
  const next = pinsAfter(props.page.muscles, key as Muscle, on, bounds.value.max_pins)
  if (next) pins.mutate(next)
}

function select(key: string): void {
  open.value = false
  emit('select', key as Muscle)
}

/* ---- the "i" ---------------------------------------------------------------------------------- */
const infoOpen = ref(false)
async function showInfo(): Promise<void> {
  open.value = false
  await nextTick()
  infoOpen.value = true
}
watch(infoOpen, async (isOpen, wasOpen) => {
  if (isOpen || !wasOpen) return
  await nextTick()
  open.value = true
})
const info = computed<InfoContent>(() => {
  const b = bounds.value
  const days = (n: number) => `${num(n)} ${t('ui.days', n)}`
  return {
    term: t('screens.stats.strengthTab.muscles'),
    icon: 'duotone-barbell',
    tone: 'strength',
    def: t('screens.stats.strengthTab.sheet.info.def'),
    how: t('screens.stats.strengthTab.sheet.info.how'),
    bandsLabel: t('screens.stats.strengthTab.sheet.info.bands'),
    bands: [
      { label: t('screens.stats.strengthTab.sheet.info.hard'), value: t('screens.stats.strengthTab.sheet.info.hardValue', { rpe: num(b.hard_rpe), n: num(b.hard_reps_left) }), tone: 'strength' },
      { label: t('screens.stats.strengthTab.sheet.info.full'), value: t('screens.stats.strengthTab.sheet.info.fullValue', { n: num(b.full_sets) }, b.full_sets), tone: 'strength' },
      { label: t('screens.stats.strengthTab.sheet.info.fresh'), value: t('screens.stats.strengthTab.sheet.info.upTo', { v: days(b.fresh_days) }), tone: 'strength' },
      { label: t('screens.stats.strengthTab.sheet.info.fading'), value: t('screens.stats.strengthTab.sheet.info.upTo', { v: days(b.fading_days) }), tone: 'neutral' },
    ],
  }
})
</script>

<template>
  <MpSheet v-model:open="open" :title="t('screens.stats.strengthTab.muscles')" :info="t('screens.stats.info.how')" :info-open="infoOpen" @info="showInfo">
    <MpMuscleList
      :groups="groups"
      :heads="{ name: t('screens.stats.strengthTab.sheet.heads.name'), sets: t('screens.stats.strengthTab.sheet.heads.sets'), days: t('screens.stats.strengthTab.sheet.heads.days') }"
      :pins="t('screens.stats.strengthTab.sheet.pins', { n: num(pinned.length), max: num(bounds.max_pins) })"
      :unit="t('screens.stats.strengthTab.day')"
      :full="pinned.length >= bounds.max_pins"
      @pin="pin"
      @select="select"
    />
  </MpSheet>
  <StatsInfo v-model:open="infoOpen" :content="info" />
</template>
