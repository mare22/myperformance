<script setup lang="ts">
import { ref } from 'vue'
import { bool } from './types'
import { useI18n } from 'vue-i18n'
import { isMissing, num, parseDecimal } from '../../lib/format'
import MpButton from './MpButton.vue'
import MpIcon from './MpIcon.vue'
import MpIconTile from './MpIconTile.vue'
import type { IconName } from './icons'
import type { SetRow } from './types'

/**
 * theme: `.mp-sets` (sport.css) - a strength exercise's sets with the "previous" column (Hevy).
 * Editable (default): kg and reps inputs (either decimal separator; empty kg = bodyweight, never 0)
 * and a 44 px check per set; emits `update` (row key + field + value: only when the typed value
 * changed and reads as a number or as empty) and `toggle` (the check), `enter` (Enter in an input,
 * after its `update`). A row not logged yet carries last time's values as greyed placeholders
 * (`kgPlaceholder`, `repsPlaceholder`). `numbers`: the set numbers are buttons (`number`: the set's
 * sheet). `kgDisabled`: a bodyweight movement (kg input off, a dash). `amountMode`: the fourth
 * column's keypad (`decimal` for metres). `detail`: read-only, 4 columns (`kgText`/`repsText`
 * print "8/8", "60 s"). `rest` (0-1 + text) draws the rest timer row after `restAfter` (default:
 * after every row); slot `add` the buttons under, `head-end` beside the options button.
 * Exposes `focus(key, field)`.
 */
const props = defineProps<{
  name: string
  /** "Prošli put: 95 × 5, 95 × 5 · 6. nov" - the athlete's own words go in `noteMono` */
  note?: string
  noteMono?: string
  rows: SetRow[]
  detail?: boolean
  columns?: { n: string; prev: string; kg: string; reps: string }
  rest?: { progress: number; time: string; of: string }
  restAfter?: SetRow['key']
  icon?: IconName
  numbers?: boolean
  kgDisabled?: boolean
  amountMode?: 'numeric' | 'decimal'
  optionsLabel?: string
}>()
const emit = defineEmits<{
  update: [key: SetRow['key'], field: 'kg' | 'reps', value: number | null]
  toggle: [key: SetRow['key']]
  enter: [key: SetRow['key'], field: 'kg' | 'reps']
  number: [key: SetRow['key']]
  options: []
}>()
const { t } = useI18n()
const root = ref<HTMLElement | null>(null)

/** 80 · 82,5 · 1,25 - a weight as a lifter writes it (no trailing zeros). */
function kgText(value: number): string {
  return num(value, Number.isInteger(value) ? 0 : Number.isInteger(value * 10) ? 1 : 2)
}
function shown(row: SetRow, field: 'kg' | 'reps'): string {
  const v = field === 'kg' ? row.kg : row.reps
  if (v === null) return ''
  return field === 'kg' ? kgText(v) : num(v, Number.isInteger(v) ? 0 : 1)
}

/** Read the input; emit only a change that reads (a typo puts the value back, it never clears it). */
function commit(row: SetRow, field: 'kg' | 'reps', el: HTMLInputElement): void {
  if (el.dataset.sent === el.value) return
  el.dataset.sent = el.value
  const value = parseDecimal(el.value)
  if (value !== null && (Number.isNaN(value) || value < 0)) {
    el.value = shown(row, field)
    el.dataset.sent = el.value
    return
  }
  const current = field === 'kg' ? row.kg : row.reps
  if (value === current) return
  emit('update', row.key, field, value)
}
function onFocus(event: FocusEvent): void {
  const el = event.target as HTMLInputElement
  el.dataset.sent = el.value
}
function onEnter(row: SetRow, field: 'kg' | 'reps', event: KeyboardEvent): void {
  commit(row, field, event.target as HTMLInputElement)
  emit('enter', row.key, field)
}

function focus(key: SetRow['key'], field: 'kg' | 'reps' = 'kg'): void {
  const rows = root.value?.querySelectorAll<HTMLElement>('.mp-sets__row') ?? []
  const index = props.rows.findIndex((r) => r.key === key)
  const input = rows[index]?.querySelector<HTMLInputElement>(`input[data-field="${field}"]:not(:disabled)`) ?? rows[index]?.querySelector<HTMLInputElement>('input:not(:disabled)')
  input?.focus()
}
defineExpose({ focus })

const cols = () => props.columns ?? { n: t('ui.sets.n'), prev: t('ui.sets.prev'), kg: 'kg', reps: t('ui.sets.reps') }
/** a bodyweight movement's kg input is off, unless that set carries a weight anyway */
const kgOff = (row: SetRow) => !!props.kgDisabled && row.kg === null
const restHere = (row: SetRow, index: number) => !!props.rest && (props.restAfter === undefined ? index === props.rows.length - 1 : props.restAfter === row.key)
</script>

<template>
  <div ref="root" class="mp-sets" :data-variant="detail ? 'detail' : undefined">
    <header class="mp-sets__head">
      <MpIconTile :icon="icon ?? 'duotone-barbell'" tone="strength" size="md" />
      <div class="mp-sets__title">
        <span class="mp-sets__name">{{ name }}</span>
        <span v-if="note || noteMono" class="mp-sets__note">{{ note }}<span v-if="noteMono" class="mp-mono">{{ noteMono }}</span></span>
      </div>
      <slot name="head-end" />
      <MpButton v-if="!detail" variant="ghost" size="sm" icon="regular-dots-three" :label="optionsLabel ?? t('ui.sets.options')" @click="emit('options')" />
    </header>
    <div class="mp-sets__cols"><span>{{ cols().n }}</span><span>{{ cols().prev }}</span><span>{{ cols().kg }}</span><span>{{ cols().reps }}</span><span v-if="!detail" /></div>
    <template v-for="(row, index) in rows" :key="row.key">
      <div class="mp-sets__row" :data-state="row.state">
        <button v-if="numbers && !detail" class="mp-sets__n" type="button" :aria-label="row.numberLabel ?? t('ui.sets.numberOf', { n: row.n })" @click="emit('number', row.key)">{{ row.n }}</button>
        <span v-else class="mp-sets__n">{{ row.n }}</span>
        <span class="mp-sets__prev"><span v-if="isMissing(row.prev)" class="mp-dash">—</span><template v-else>{{ row.prev }}</template></span>
        <template v-if="detail">
          <span class="mp-sets__val">
            <template v-if="row.kgText !== undefined"><span v-if="row.kgText === null" class="mp-dash">—</span><template v-else>{{ row.kgText }}</template></template>
            <span v-else-if="row.kg === null" class="mp-dash">—</span>
            <template v-else>{{ kgText(row.kg) }}<span class="mp-num__unit">kg</span></template>
          </span>
          <span class="mp-sets__val">
            <template v-if="row.repsText !== undefined"><span v-if="row.repsText === null" class="mp-dash">—</span><template v-else>{{ row.repsText }}</template></template>
            <span v-else-if="row.reps === null" class="mp-dash">—</span>
            <template v-else>{{ shown(row, 'reps') }}</template>
          </span>
        </template>
        <template v-else>
          <span class="mp-sets__cell">
            <input
              class="mp-sets__input"
              data-field="kg"
              inputmode="decimal"
              enterkeyhint="done"
              autocomplete="off"
              :value="shown(row, 'kg')"
              :disabled="kgOff(row)"
              :placeholder="kgOff(row) ? '—' : (row.kgPlaceholder ?? t('ui.sets.bodyweightShort'))"
              :title="kgOff(row) ? undefined : t('ui.sets.bodyweight')"
              :aria-label="t('ui.sets.kgOf', { n: row.n })"
              @focus="onFocus"
              @change="commit(row, 'kg', $event.target as HTMLInputElement)"
              @keydown.enter.prevent="onEnter(row, 'kg', $event)"
            />
            <span v-if="row.pr" class="mp-sets__pr"><MpIcon name="fill-trophy" />PR</span>
          </span>
          <input
            class="mp-sets__input"
            data-field="reps"
            :inputmode="amountMode ?? 'numeric'"
            enterkeyhint="done"
            autocomplete="off"
            :value="shown(row, 'reps')"
            :placeholder="row.repsPlaceholder"
            :aria-label="columns ? `${cols().reps}, ${t('ui.sets.numberOf', { n: row.n })}` : t('ui.sets.repsOf', { n: row.n })"
            @focus="onFocus"
            @change="commit(row, 'reps', $event.target as HTMLInputElement)"
            @keydown.enter.prevent="onEnter(row, 'reps', $event)"
          />
          <button class="mp-sets__check" type="button" :aria-pressed="bool(row.done ?? row.state === 'done')" :aria-label="row.checkLabel ?? t('ui.sets.done')" @click="emit('toggle', row.key)"><MpIcon name="bold-check" /></button>
        </template>
      </div>
      <div v-if="restHere(row, index)" class="mp-sets__rest" :style="{ '--mp-progress': rest!.progress }">
        <MpIcon name="regular-timer" /><span class="mp-num">{{ rest!.time }}</span><span class="mp-sets__rest-bar" /><span>{{ rest!.of }}</span>
      </div>
    </template>
    <div v-if="$slots.add" class="mp-sets__add"><slot name="add" /></div>
  </div>
</template>
