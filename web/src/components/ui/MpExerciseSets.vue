<script setup lang="ts">
import { nextTick, ref } from 'vue'
import { isMissing } from '../../lib/format'
import MpButton from './MpButton.vue'
import MpIcon from './MpIcon.vue'
import MpMenu from './MpMenu.vue'
import { binAfter, DASH, EXERCISE_COLUMNS, fieldBelow, fieldIndex, medalColumn, rove, weightSign, type ExerciseColumn } from './exerciseLayout'
import { bool, type ExerciseSet } from './types'

/**
 * theme: `.mp-exercise__table` (exercise.css) - the sets of an exercise card, one line each: the
 * number of the set, what was counted, the weight. The body of an MpExercise.
 * Texts arrive formatted; null or "" is a dash. `columns` names the three columns, `countUnit` stands
 * after what was counted only where the number needs one ("m"), `added` puts "+" before the weights.
 * `edit` draws the same lines with fields on the same edges, a bin at the end of each
 * (`removeLabel(1)` = "Delete set 1") and, with `addLabel`, the "Add set" button; slot `menu`
 * (MpMenuItem rows) makes the name of the second column the button that chooses what is counted.
 * The fields hold what `sets` says and nothing else: `input` (row, column, text) comes with every
 * keystroke, and the text the parent keeps for it is what the field shows, so a mask ("130" to "1:30")
 * or a refused letter is the parent's one decision. `leave` comes when a field loses the focus.
 * Keys: Tab goes along the line and to the next set; Enter goes down the column; the bins are one
 * stop after the last field, with the arrow keys between them.
 * Exposed: `focus(row, column)` gives a field the focus (the first field of a new exercise).
 */
const props = withDefaults(
  defineProps<{
    sets: ReadonlyArray<ExerciseSet>
    /** the exercise: the table's accessible name */
    label: string
    columns: { set: string; count: string; weight: string }
    weightUnit: string
    countUnit?: string
    added?: boolean
    recordLabel?: string
    edit?: boolean
    /** the phone keyboard of the second column; weights are always `decimal` */
    countMode?: 'numeric' | 'decimal'
    menuLabel?: string
    removeLabel?: (set: number) => string
    addLabel?: string
  }>(),
  { countMode: 'numeric' },
)
const emit = defineEmits<{
  input: [row: number, column: ExerciseColumn, text: string]
  leave: [row: number, column: ExerciseColumn]
  remove: [row: number]
  add: []
}>()

const table = ref<HTMLElement | null>(null)
const trigger = ref<HTMLButtonElement | null>(null)
const menuOpen = ref(false)
const fields = () => [...(table.value?.querySelectorAll<HTMLInputElement>('.mp-exercise__input') ?? [])]
const bins = () => [...(table.value?.querySelectorAll<HTMLButtonElement>('.mp-exercise__bin > button') ?? [])]
const unit = (column: ExerciseColumn) => (column === 'weight' ? props.weightUnit : props.countUnit)
const sign = (set: ExerciseSet, column: ExerciseColumn) => (column === 'weight' ? weightSign(set.weight, props.added) : '')

async function typed(event: Event, row: number, column: ExerciseColumn): Promise<void> {
  const field = event.target as HTMLInputElement
  emit('input', row, column, field.value)
  await nextTick()
  const kept = props.sets[row]?.[column] ?? ''
  if (field.value !== kept) field.value = kept
}
function down(event: Event, row: number, column: ExerciseColumn): void {
  const below = fieldBelow(row, column, props.sets.length)
  if (below === null) (event.target as HTMLInputElement).blur()
  else fields()[below]?.focus()
}
async function drop(row: number): Promise<void> {
  emit('remove', row)
  await nextTick()
  const next = binAfter(row, props.sets.length)
  if (next !== null && !document.activeElement?.matches('input, button')) bins()[next]?.focus({ preventScroll: true })
}
function alongBins(event: KeyboardEvent, row: number): void {
  const next = rove(event.key, row, props.sets.map(() => true))
  if (next === null) return
  event.preventDefault()
  bins()[next]?.focus()
}
defineExpose({ focus: (row: number, column: ExerciseColumn) => fields()[fieldIndex(row, column)]?.focus() })
</script>

<template>
  <div ref="table" class="mp-exercise__table" :data-variant="edit ? 'edit' : undefined" role="table" :aria-label="label">
    <div class="mp-exercise__cols" role="row">
      <span class="mp-exercise__col" role="columnheader">{{ columns.set }}</span>
      <span class="mp-exercise__col" role="columnheader">
        <template v-if="edit && $slots.menu">
          <button ref="trigger" type="button" class="mp-exercise__count" aria-haspopup="menu" :aria-expanded="bool(menuOpen)" @click="menuOpen = !menuOpen">
            <span class="mp-exercise__pill">{{ columns.count }}<MpIcon name="bold-caret-down" /></span>
          </button>
          <MpMenu v-model:open="menuOpen" :label="menuLabel ?? columns.count" :trigger="trigger" size="lg"><slot name="menu" /></MpMenu>
        </template>
        <template v-else>{{ columns.count }}</template>
      </span>
      <span class="mp-exercise__col" role="columnheader">{{ columns.weight }}</span>
    </div>
    <div v-for="(set, row) in sets" :key="set.key ?? row" class="mp-exercise__set" role="row">
      <span class="mp-exercise__no" role="cell">{{ row + 1 }}</span>
      <span v-for="column in EXERCISE_COLUMNS" :key="column" class="mp-exercise__cell" role="cell">
        <label v-if="edit" class="mp-exercise__field">
          <span class="mp-exercise__num mp-num">
            <span v-if="sign(set, column)">{{ sign(set, column) }}</span>
            <span class="mp-exercise__grow" :data-text="set[column] || DASH">
              <input
                class="mp-exercise__input"
                type="text"
                autocomplete="off"
                :inputmode="column === 'weight' ? 'decimal' : countMode"
                :enterkeyhint="row + 1 < sets.length ? 'next' : 'done'"
                :value="set[column] ?? ''"
                :placeholder="DASH"
                :aria-label="`${columns[column]}, ${columns.set} ${row + 1}`"
                :aria-invalid="set.invalid === column ? 'true' : undefined"
                @focus="($event.target as HTMLInputElement).select()"
                @input="typed($event, row, column)"
                @blur="emit('leave', row, column)"
                @keydown.enter.prevent="down($event, row, column)"
              />
            </span>
            <span v-if="unit(column)" class="mp-num__unit">{{ unit(column) }}</span>
          </span>
        </label>
        <span v-else class="mp-exercise__field">
          <span class="mp-exercise__num mp-num">
            <MpIcon v-if="medalColumn(set) === column" name="bold-medal" class="mp-exercise__medal" :label="recordLabel" />
            <span v-if="!set[column] || isMissing(set[column])" class="mp-exercise__dash">{{ DASH }}</span>
            <template v-else>{{ sign(set, column) }}{{ set[column] }}<span v-if="unit(column)" class="mp-num__unit">{{ unit(column) }}</span></template>
          </span>
        </span>
      </span>
      <span v-if="edit" class="mp-exercise__bin" role="cell">
        <MpButton variant="ghost" icon="regular-trash" :label="removeLabel?.(row + 1) ?? ''" :tabindex="row + 1 === sets.length ? 0 : -1" @click="drop(row)" @keydown="alongBins($event, row)" />
      </span>
    </div>
  </div>
  <div v-if="edit && addLabel" class="mp-exercise__add">
    <MpButton icon="bold-plus" :aria-label="`${addLabel}, ${label}`" @click="emit('add')">{{ addLabel }}</MpButton>
  </div>
</template>
