<script setup lang="ts">
import { ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { MpButton, MpModal } from '../../../components/ui'
import { countOf } from '../../../lib/exerciseCards'
import { num } from '../../../lib/format'
import ExercisePicker from './ExercisePicker.vue'
import { useExercises } from './useExercises'

/** What the editor asks over itself, the same on the phone and on the desktop: which exercise, whether to drop the changes, whether to delete all of it. */
const { t } = useI18n()
const exercises = useExercises()

/** What goes, as it is on file when it is asked: the edits that were not saved are no part of it, and it stays said while it goes. */
const lost = ref('')
watch(exercises.deleteOpen, (open) => {
  if (!open) return
  const { exercises: n, sets } = countOf(exercises.filed.value)
  const what = `${t('strength.count.exercises', { n: num(n) }, n)}, ${t('strength.count.sets', { n: num(sets) }, sets)}`
  lost.value = t(exercises.words.value === null ? 'strength.card.delete.text' : 'strength.card.delete.textWords', { what })
})
</script>

<template>
  <ExercisePicker />
  <MpModal :open="exercises.discardOpen.value" variant="confirm" icon="duotone-trash" tone="danger" :title="t('strength.card.discard.title')">
    {{ t('strength.card.discard.text') }}
    <template #footer>
      <MpButton @click="exercises.answerDiscard(false)">{{ t('strength.card.discard.keep') }}</MpButton>
      <MpButton variant="danger" @click="exercises.answerDiscard(true)">{{ t('strength.card.discard.drop') }}</MpButton>
    </template>
  </MpModal>
  <MpModal v-model:open="exercises.deleteOpen.value" variant="confirm" icon="duotone-trash" tone="danger" :title="t('strength.card.delete.title')">
    {{ lost }}
    <template #footer>
      <MpButton :disabled="exercises.deleting.value" @click="exercises.deleteOpen.value = false">{{ t('strength.card.cancel') }}</MpButton>
      <MpButton variant="danger" :loading="exercises.deleting.value" @click="exercises.deleteSession">{{ t('strength.card.delete.go') }}</MpButton>
    </template>
  </MpModal>
</template>
