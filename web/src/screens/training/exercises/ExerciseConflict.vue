<script setup lang="ts">
import { nextTick, ref, watch } from 'vue'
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

const notice = ref<InstanceType<typeof MpAlert> | null>(null)
watch(exercises.conflict, async (why) => {
  if (!why) return
  await nextTick()
  ;(notice.value?.$el as HTMLElement | undefined)?.scrollIntoView({ block: 'center' })
})
</script>

<template>
  <MpAlert v-if="exercises.conflict.value" ref="notice" tone="watch" :title="t(`strength.card.conflict.${exercises.conflict.value}`)" :text="t(`strength.card.conflict.text.${exercises.conflict.value}`)">
    <template v-if="exercises.conflict.value === 'changed'" #actions>
      <MpButton size="sm" @click="exercises.takeTheirs">{{ t('strength.card.conflict.take') }}</MpButton>
    </template>
  </MpAlert>
</template>
