<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { MpInput, MpSelect } from '../../../components/ui'
import { num, parseDecimal } from '../../../lib/format'
import { inputText, usePantryWords, type CountUnit } from './pantry'

/**
 * An amount and the unit it is counted in (grams, or one of the food's portions): the number is
 * typed with either decimal separator, the unit is a short fixed list. v-model:amount is a number,
 * null when empty (unknown, never 0) or NaN when unreadable; v-model:unit is the unit's word.
 * Enter emits `enter` (the next step: a slot, the next ingredient).
 */
const props = defineProps<{ units: CountUnit[]; label?: string; invalid?: boolean; inputId?: string }>()
const amount = defineModel<number | null>('amount', { default: null })
const unit = defineModel<string>('unit', { default: 'g' })
const emit = defineEmits<{ enter: [] }>()
const { t } = useI18n()
const words = usePantryWords()

const text = ref(inputText(amount.value))
watch(amount, (v) => {
  // an outside change (a default, a unit switch) rewrites the field; the user's own typing does not
  const parsed = parseDecimal(text.value)
  if (v === null ? parsed !== null : parsed !== v) text.value = inputText(v)
})
watch(text, (v) => {
  amount.value = parseDecimal(v)
})

const options = computed(() =>
  props.units.map((u) => ({
    value: u.unit,
    label: u.unit === 'g' ? words.unit('g') : t('nutrition.pantry.unitGrams', { unit: words.unit(u.unit), g: num(u.grams, Number.isInteger(u.grams) ? 0 : 1) }),
  })),
)
const bad = computed(() => props.invalid || (amount.value !== null && (Number.isNaN(amount.value) || amount.value <= 0)))
</script>

<template>
  <div class="grid grid-cols-[minmax(0,1fr)_minmax(0,1.2fr)] gap-2">
    <MpInput
      :id="inputId"
      v-model="text"
      num
      align="end"
      inputmode="decimal"
      enterkeyhint="next"
      autocomplete="off"
      placeholder="—"
      :invalid="bad"
      :aria-label="label ?? t('nutrition.pantry.amount')"
      @keydown.enter.prevent="emit('enter')"
    />
    <MpSelect v-model="unit" :options="options" :aria-label="t('nutrition.pantry.unitLabel')" />
  </div>
</template>
