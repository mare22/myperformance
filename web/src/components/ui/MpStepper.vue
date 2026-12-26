<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { num, parseDecimal } from '../../lib/format'
import MpIcon from './MpIcon.vue'
import { flag, type Tone } from './types'

/**
 * theme: `.mp-stepper` (forms.css) - kg, reps, portions, weekly km. v-model is a number or null
 * (unknown, never 0). The value is typed with either decimal separator; `readonly` shows it as text
 * with its unit.
 */
const props = withDefaults(
  defineProps<{
    /** accessible name of the value ("Kilograms") */
    label: string
    step?: number
    min?: number
    max?: number
    /** fraction digits shown */
    digits?: number
    unit?: string
    tone?: Tone
    size?: 'lg'
    block?: boolean
    readonly?: boolean
    /** drop trailing zeros: up to `digits` decimals only when the value has them (80 · 82.5) */
    trim?: boolean
  }>(),
  { step: 1, digits: 0 },
)
const model = defineModel<number | null>({ default: null })
const { t } = useI18n()

const text = ref('')
function format(value: number): string {
  if (!props.trim) return num(value, props.digits)
  const d = Number.isInteger(value) ? 0 : Number.isInteger(Number((value * 10).toFixed(6))) ? Math.min(1, props.digits) : props.digits
  return num(value, d)
}
watch(
  model,
  (value) => {
    text.value = value === null ? '' : format(value)
  },
  { immediate: true },
)

const display = computed(() => (model.value === null ? '' : format(model.value)))

function clamp(value: number): number {
  let v = value
  if (props.min !== undefined) v = Math.max(props.min, v)
  if (props.max !== undefined) v = Math.min(props.max, v)
  return Number(v.toFixed(Math.max(props.digits, 3)))
}

function bump(direction: 1 | -1): void {
  const base = model.value ?? props.min ?? 0
  model.value = clamp(base + direction * props.step)
}

function commit(): void {
  const value = parseDecimal(text.value)
  if (value === null) model.value = null
  else if (!Number.isNaN(value)) model.value = clamp(value)
  text.value = display.value
}
</script>

<template>
  <div class="mp-stepper" :data-tone="tone" :data-size="size" :data-block="flag(block)">
    <button class="mp-stepper__btn" type="button" :aria-label="t('ui.less')" :disabled="readonly || (min !== undefined && model !== null && model <= min)" @click="bump(-1)">
      <MpIcon name="bold-minus" />
    </button>
    <span v-if="readonly" class="mp-stepper__value">
      <template v-if="model === null"><span class="mp-dash">—</span></template>
      <template v-else>{{ display }}<span v-if="unit" class="mp-num__unit">{{ unit }}</span></template>
    </span>
    <input
      v-else
      v-model="text"
      class="mp-stepper__value"
      type="text"
      inputmode="decimal"
      :aria-label="unit ? `${label} (${unit})` : label"
      placeholder="—"
      @change="commit"
      @keydown.enter.prevent="commit"
    />
    <button class="mp-stepper__btn" type="button" :aria-label="t('ui.more')" :disabled="readonly || (max !== undefined && model !== null && model >= max)" @click="bump(1)">
      <MpIcon name="bold-plus" />
    </button>
  </div>
</template>
