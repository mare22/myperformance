<script setup lang="ts">
import { computed, nextTick, ref } from 'vue'
import { useI18n } from 'vue-i18n'

/**
 * theme: `.mp-code` (auth.css) - the six-cell one-time code. v-model is the digits typed so far
 * (0-6). Typing moves to the next cell, Backspace to the previous; a code pasted or filled in by the
 * phone into any cell is spread over the cells. The FIRST cell carries `id` and
 * `autocomplete="one-time-code"` and has no `maxlength` (iOS and password managers put the whole
 * code into the focused field); the others keep `maxlength="1"`. `invalid` shakes the group,
 * `done` turns it green.
 */
const props = withDefaults(
  defineProps<{
    /** the group's accessible name ("Šestocifreni kod") */
    label: string
    id?: string
    length?: number
    invalid?: boolean
    done?: boolean
    disabled?: boolean
    describedby?: string
    autofocus?: boolean
  }>(),
  { length: 6 },
)
const model = defineModel<string>({ default: '' })
const { t } = useI18n()
const cells = ref<HTMLInputElement[]>([])

const digits = computed(() => Array.from({ length: props.length }, (_, i) => model.value[i] ?? ''))

function setFrom(index: number, text: string): void {
  const typed = text.replace(/\D/g, '')
  const current = digits.value.slice()
  if (typed.length === 0) {
    current[index] = ''
  } else {
    for (let i = 0; i < typed.length && index + i < props.length; i++) current[index + i] = typed[i]!
  }
  // the code is the run of digits from the first cell
  const joined = current.join('')
  const firstGap = current.findIndex((d) => d === '')
  model.value = firstGap === -1 ? joined : current.slice(0, firstGap).join('')
  const next = Math.min(index + Math.max(typed.length, 0), props.length - 1)
  void nextTick(() => {
    cells.value.forEach((cell, i) => (cell.value = digits.value[i] ?? ''))
    if (typed.length) cells.value[typed.length > 1 ? Math.min(model.value.length, props.length - 1) : next]?.focus()
  })
}

function onInput(index: number, event: Event): void {
  setFrom(index, (event.target as HTMLInputElement).value)
}

function onPaste(index: number, event: ClipboardEvent): void {
  const text = event.clipboardData?.getData('text') ?? ''
  if (!text) return
  event.preventDefault()
  setFrom(index, text)
}

function onKey(index: number, event: KeyboardEvent): void {
  if (event.key === 'Backspace' && !digits.value[index] && index > 0) {
    event.preventDefault()
    model.value = model.value.slice(0, index - 1)
    void nextTick(() => cells.value[index - 1]?.focus())
  } else if (event.key === 'ArrowLeft' && index > 0) {
    cells.value[index - 1]?.focus()
  } else if (event.key === 'ArrowRight' && index < props.length - 1) {
    cells.value[index + 1]?.focus()
  }
}

/** Digits go in order: a tap on a later empty cell lands on the first empty one. */
function onFocus(index: number, event: FocusEvent): void {
  const first = Math.min(model.value.length, props.length - 1)
  if (index > first) cells.value[first]?.focus()
  else (event.target as HTMLInputElement).select()
}

/** Focus the first empty cell (after a wrong code, say). */
function focus(): void {
  cells.value[Math.min(model.value.length, props.length - 1)]?.focus()
}
defineExpose({ focus })
</script>

<template>
  <div class="mp-code" role="group" :aria-label="label" :aria-invalid="invalid ? 'true' : undefined" :data-state="done ? 'done' : undefined" :aria-describedby="describedby">
    <input
      v-for="(digit, i) in digits"
      :id="i === 0 ? id : undefined"
      :key="i"
      ref="cells"
      class="mp-code__cell"
      type="text"
      inputmode="numeric"
      pattern="[0-9]*"
      :maxlength="i === 0 ? undefined : 1"
      :autocomplete="i === 0 ? 'one-time-code' : 'off'"
      :autofocus="i === 0 && autofocus ? true : undefined"
      :value="digit"
      :aria-label="t('ui.code.digit', { n: i + 1 })"
      placeholder=" "
      :data-split="i === Math.floor(length / 2) ? '' : undefined"
      :disabled="disabled"
      @input="onInput(i, $event)"
      @paste="onPaste(i, $event)"
      @keydown="onKey(i, $event)"
      @focus="onFocus(i, $event)"
    />
  </div>
</template>
