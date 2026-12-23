<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import { MpBars } from '../../../components/ui'
import { shareNumbers } from '../../../lib/format'
import { energySplit, MACROS, usePantryWords, type MacroGrams } from './pantry'

/**
 * The share of the energy each macro carries (Atwater 4/4/9), as three bars in the macros' own
 * colours: a food's or a recipe's character at a glance. The printed shares add up to 100; with one
 * macro unknown there is no split (three dashes), never a guess.
 */
const props = defineProps<{ macros: MacroGrams; size?: 'sm' }>()
const { t } = useI18n()
const words = usePantryWords()

const split = computed(() => energySplit(props.macros))
const rows = computed(() => {
  const s = split.value
  const text = shareNumbers(MACROS.map((m) => (s ? s[m] : null)))
  return MACROS.map((m, i) => ({
    key: m,
    label: words.macro(m),
    value: s ? s[m] : null,
    text: text[i] ?? null,
    unit: s ? '%' : undefined,
    tone: m,
  }))
})
const label = computed(() =>
  split.value
    ? t('nutrition.pantry.split.aria', { p: rows.value[0]?.text, c: rows.value[1]?.text, f: rows.value[2]?.text })
    : t('nutrition.pantry.split.unknown'),
)
</script>

<template>
  <MpBars :rows="rows" :label="label" :size="size" wide-labels />
</template>
