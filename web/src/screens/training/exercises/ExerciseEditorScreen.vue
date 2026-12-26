<script setup lang="ts">
import { onBeforeUnmount, onMounted, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { MpActionbar, MpButton, MpPage, MpTopbar } from '../../../components/ui'
import { useKeyboardInset } from '../../../lib/keyboard'
import ExerciseConflict from './ExerciseConflict.vue'
import ExerciseEditCard from './ExerciseEditCard.vue'
import ExerciseWords from './ExerciseWords.vue'
import { useExercises } from './useExercises'

/**
 * The editor of a gym session on the phone (`?edit=exercises`): the whole screen, every exercise
 * open with its fields, and a bar at the foot that rides on the keyboard. The page of the activity
 * stays behind it, so leaving finds it as it was.
 */
const { t } = useI18n()
const exercises = useExercises()
useKeyboardInset()

const cards = ref<Array<InstanceType<typeof ExerciseEditCard>>>([])
const cardOf = (key: string) => cards.value.find((card) => card.key === key)
const adder = ref<InstanceType<typeof MpButton> | null>(null)
const leave = ref<InstanceType<typeof MpButton> | null>(null)
const page = ref<HTMLElement | null>(null)
const bar = ref<InstanceType<typeof MpActionbar> | null>(null)

/** The line being typed in stands in the middle of what the bars and the keyboard leave of the screen. */
function centre(): void {
  const line = document.activeElement?.closest('.mp-exercise__input')?.closest('[role="row"]')
  if (!line || !page.value?.contains(line)) return
  const view = window.visualViewport
  const start = view?.offsetTop ?? 0
  const top = start + page.value.offsetTop // the cards begin right under the top bar
  const bottom = start + (view?.height ?? window.innerHeight) - ((bar.value?.$el as HTMLElement | undefined)?.offsetHeight ?? 0)
  const box = line.getBoundingClientRect()
  window.scrollBy({ top: (box.top + box.bottom) / 2 - (top + bottom) / 2 })
}
/** One frame after `useKeyboardInset` has measured the keyboard: by then the page is longer by it, also where motion is reduced to transitions of no length. */
const later = () => void requestAnimationFrame(() => requestAnimationFrame(centre))
let detach: (() => void) | null = null
onMounted(() => {
  detach = exercises.attach({
    focus(key, row, field) {
      if (key === null) (adder.value?.$el as HTMLElement | undefined)?.focus({ preventScroll: true })
      else if (row === undefined || !field) cardOf(key)?.focusMore()
      else cardOf(key)?.focus(row, field)
    },
    show: (key, block) => cardOf(key)?.show(block),
  })
  // the page behind is out of reach now: the focus starts at the first button of this one
  ;(leave.value?.$el as HTMLElement | undefined)?.focus({ preventScroll: true })
  // the keyboard comes up some time after the focus
  window.visualViewport?.addEventListener('resize', later)
})
onBeforeUnmount(() => {
  detach?.()
  window.visualViewport?.removeEventListener('resize', later)
})
</script>

<template>
  <MpTopbar variant="edit" :title="t('strength.card.editTitle')">
    <template #lead><MpButton ref="leave" variant="ghost" :disabled="exercises.busy.value" @click="exercises.cancel">{{ t('strength.card.cancel') }}</MpButton></template>
  </MpTopbar>
  <MpPage>
    <!-- as much room under the last line as the keyboard covers: it can come up above it too -->
    <div ref="page" class="flex flex-col gap-2 pb-[var(--keyboard-inset,0px)]" :inert="exercises.busy.value" @focusin="centre">
      <ExerciseConflict />
      <ExerciseWords />
      <ExerciseEditCard
        v-for="(card, i) in exercises.edits.value"
        :key="card.key"
        ref="cards"
        :card="card"
        :first="i === 0"
        :last="i === exercises.edits.value.length - 1"
      />
      <MpButton v-if="exercises.exists.value" class="self-center" variant="ghost" size="sm" icon="regular-trash" @click="exercises.deleteOpen.value = true">{{ t('strength.card.deleteAll') }}</MpButton>
    </div>
    <MpActionbar ref="bar" variant="pair">
      <MpButton ref="adder" icon="bold-plus" :disabled="exercises.busy.value" @click="exercises.addExercise">{{ t('strength.card.add') }}</MpButton>
      <MpButton variant="primary" :disabled="!exercises.dirty.value" :loading="exercises.saving.value" @click="exercises.save">{{ t('strength.card.save') }}</MpButton>
    </MpActionbar>
  </MpPage>
</template>
