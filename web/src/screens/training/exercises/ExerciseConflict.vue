<script setup lang="ts">
import { useI18n } from 'vue-i18n'
import { MpAlert, MpButton } from '../../../components/ui'
import { useExercises } from './useExercises'

/**
 * Over the editor's cards after a save that was refused because the session changed meanwhile: the
 * numbers typed here are still there and the next Save writes them; or the session as it is now is
 * taken instead.
 */
const { t } = useI18n()
const exercises = useExercises()
</script>

<template>
  <MpAlert v-if="exercises.conflict.value" tone="watch" :title="t(`strength.card.conflict.${exercises.conflict.value}`)" :text="t('strength.card.conflict.text')">
    <template v-if="exercises.conflict.value === 'changed'" #actions>
      <MpButton size="sm" @click="exercises.takeTheirs">{{ t('strength.card.conflict.take') }}</MpButton>
    </template>
  </MpAlert>
</template>
