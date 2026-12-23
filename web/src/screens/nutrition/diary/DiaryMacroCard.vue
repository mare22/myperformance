<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import type { DiaryPayload, MacroLine } from '../../../api/nutrition'
import { MpCard, MpMacro, MpMacroList } from '../../../components/ui'
import { grams } from '../../../lib/format'

/**
 * Protein, carbs and fat in three columns, each a bar against the goal row's macro goal
 * (DiaryPayload.macros). No goal row sets one -> the eaten grams with "bez cilja", never a gram per
 * kilo assumed here. A macro some item does not state is a dash; a meal still waiting makes it a
 * floor ("≥", hatched); over the goal is hatched in the same hue with the words, never red.
 */
const props = defineProps<{ day: DiaryPayload; window: string; pendingSums: boolean; infoOpen?: boolean }>()
const emit = defineEmits<{ info: [] }>()
const { t } = useI18n()

const ROWS = [
  { key: 'protein_g', tone: 'protein', label: 'protein' },
  { key: 'carb_g', tone: 'carbs', label: 'carbs' },
  { key: 'fat_g', tone: 'fat', label: 'fat' },
] as const

const macros = computed(() =>
  ROWS.map((row) => {
    const line: MacroLine = props.day.macros[row.key]
    const floor = (line.floor || props.pendingSums) && line.eaten !== null
    const eaten = line.eaten === null ? null : (floor ? '≥ ' : '') + grams(line.eaten)
    let note: string | undefined
    // a costed day whose sum is unknown (an item does not state this macro): said, never a 0
    if (line.eaten === null && props.day.energy.food_kcal !== null) note = t('nutrition.diary.macros.unknown')
    else if (line.eaten !== null && line.goal === null) note = t('nutrition.diary.macros.noGoal')
    else if (line.over && line.eaten !== null && line.goal !== null) note = t('nutrition.diary.macros.over', { g: grams(line.eaten - line.goal) })
    else if (line.remaining !== null) note = t(floor ? 'nutrition.diary.macros.leftAtMost' : 'nutrition.diary.macros.left', { g: grams(line.remaining) })
    return {
      key: row.key,
      tone: row.tone,
      label: t(`nutrition.diary.macros.${row.label}`),
      value: eaten,
      goal: line.goal === null ? (line.eaten === null ? undefined : ' g') : `/ ${grams(line.goal)} g`,
      progress: line.eaten !== null && line.goal ? line.eaten / line.goal : 0,
      over: line.over,
      floor,
      note,
    }
  }),
)
</script>

<template>
  <MpCard :title="t('nutrition.diary.macros.title')" :window="window" icon="duotone-chart-pie-slice" tone="protein" :info="t('nutrition.diary.macros.info')" :info-open="infoOpen" @info="emit('info')">
    <MpMacroList cols>
      <MpMacro
        v-for="m in macros"
        :key="m.key"
        :tone="m.tone"
        :label="m.label"
        :value="m.value"
        :goal="m.goal"
        :progress="m.progress"
        :over="m.over"
        :floor="m.floor"
        :note="m.note"
      />
    </MpMacroList>
  </MpCard>
</template>
