<script setup lang="ts">
import { useI18n } from 'vue-i18n'
import { MpCardNote, MpFold } from '../../../components/ui'
import { useExercises } from './useExercises'

/**
 * "What you wrote": the sentence the sets were read from, folded among the cards and only to be
 * read: it is not processed again. A session written by hand has none, and then there is no line.
 */
const { t } = useI18n()
const exercises = useExercises()
</script>

<template>
  <MpFold v-if="exercises.words.value !== null" v-model:open="exercises.wordsOpen.value" variant="card" icon="regular-text-align-left" :title="t('strength.card.words')">
    <MpCardNote words>{{ exercises.words.value }}</MpCardNote>
  </MpFold>
</template>
