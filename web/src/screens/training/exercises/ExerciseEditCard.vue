<script setup lang="ts">
import { computed, nextTick, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { MpExercise, MpExerciseSets, MpMenuItem, type IconName } from '../../../components/ui'
import type { CardCount } from '../../../api/strength'
import { cardOf, type EditCard, type SetField } from '../../../lib/exerciseCards'
import { liftName } from '../../strength/strength'
import { useExercises } from './useExercises'
import { useExerciseWords } from './words'

/**
 * One exercise of the session, being edited: the same card with fields on the same lines, "..." with
 * what can be done to the exercise, and above the counted column the choice of what is counted.
 * Exposed for the layout around it: `focus(row, field)` a field, `focusMore()` the "..." button,
 * `show(block)` brings the card into view.
 */
const props = defineProps<{ card: EditCard; first: boolean; last: boolean }>()
const { t } = useI18n()
const words = useExerciseWords()
const exercises = useExercises()

const COUNT_ICON: Record<CardCount, IconName> = { reps: 'regular-hash', time: 'regular-clock', distance: 'regular-ruler' }

const name = computed(() => liftName(props.card.movement))
const limb = computed(() => props.card.movement.limb)
const invalid = computed(() => (exercises.invalid.value?.key === props.card.key ? exercises.invalid.value : null))

const root = ref<InstanceType<typeof MpExercise> | null>(null)
const table = ref<InstanceType<typeof MpExerciseSets> | null>(null)
const element = () => root.value?.$el as HTMLElement | undefined

/**
 * The page moves up by the new line, so the button stays under the thumb that pressed it. A card
 * that stands still beside the list while the page moves gains nothing from that: the page stays.
 */
async function add(): Promise<void> {
  const foot = () => element()?.getBoundingClientRect().bottom ?? 0
  const page = window.scrollY
  const before = foot()
  exercises.addSet(props.card.key)
  await nextTick()
  const after = foot()
  window.scrollBy({ top: after - before, behavior: 'instant' })
  if (foot() === after) window.scrollTo({ top: page, behavior: 'instant' })
}

defineExpose({
  key: computed(() => props.card.key),
  focus: (row: number, field: SetField) => table.value?.focus(row, field),
  focusMore: () => root.value?.focusMore(),
  show: (block: 'start' | 'nearest') => element()?.scrollIntoView({ block }),
})
</script>

<template>
  <MpExercise ref="root" variant="edit" :name="name" :sub="words.grey(cardOf(card))" :muscle="card.movement.muscle" :menu-label="t('strength.card.more', { name })">
    <template #menu>
      <MpMenuItem :label="t('strength.card.change')" icon="regular-arrows-left-right" @click="exercises.changeExercise(card.key)" />
      <MpMenuItem
        v-if="limb"
        :label="words.perLimb(card.count, limb)"
        icon="regular-arrows-out-line-horizontal"
        toggle
        :checked="card.per_side"
        @click="exercises.setSide(card.key, !card.per_side)"
      />
      <MpMenuItem :label="t('strength.card.up')" icon="regular-arrow-up" :disabled="first" @click="exercises.move(card.key, -1)" />
      <MpMenuItem :label="t('strength.card.down')" icon="regular-arrow-down" :disabled="last" @click="exercises.move(card.key, 1)" />
      <MpMenuItem :label="t('strength.card.remove')" icon="regular-trash" variant="danger" @click="exercises.remove(card.key)" />
    </template>
    <MpExerciseSets
      ref="table"
      edit
      :sets="words.fieldSets(card, invalid)"
      :label="name"
      :columns="words.columns(card, limb)"
      :weight-unit="t('strength.units.kg')"
      :count-unit="words.countUnit(card.count)"
      :count-mode="card.count === 'distance' ? 'decimal' : 'numeric'"
      :added="card.movement.added_load"
      :menu-label="t('strength.card.countMenu')"
      :remove-label="(n) => t('strength.card.deleteSet', { n })"
      :add-label="t('strength.card.addSet')"
      @input="(row, field, text) => exercises.type(card.key, row, field, text)"
      @leave="(row, field) => exercises.leaveCell(card.key, row, field)"
      @remove="(row) => exercises.removeRow(card.key, row)"
      @add="add"
    >
      <template #menu>
        <MpMenuItem v-for="count in words.counts" :key="count" :label="t(`strength.card.count.${count}`)" :icon="COUNT_ICON[count]" :checked="card.count === count" @click="exercises.setCount(card.key, count)" />
      </template>
    </MpExerciseSets>
  </MpExercise>
</template>
