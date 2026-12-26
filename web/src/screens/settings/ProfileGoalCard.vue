<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import { useNutritionGoalQuery } from '../../api/profile'
import { MpButton, MpEmpty, MpSkeleton } from '../../components/ui'
import ProfileGoalForm from './ProfileGoalForm.vue'

/** Profile and zones -> Nutrition goal: reads the goal (GET /api/v1/profile/nutrition-goal); the form is drawn once there is one to fill it from. */
const { t } = useI18n()
const query = useNutritionGoalQuery()
const goal = computed(() => query.data.value)
</script>

<template>
  <MpSkeleton v-if="!goal && query.isPending.value" shape="card" />
  <MpEmpty v-else-if="!goal" variant="card" tone="kcal" icon="duotone-wifi-slash" :title="t('profileSettings.goal.error.title')" :text="t('profileSettings.goal.error.text')">
    <template #actions><MpButton variant="secondary" icon="regular-arrow-clockwise" @click="query.refetch()">{{ t('common.retry') }}</MpButton></template>
  </MpEmpty>
  <ProfileGoalForm v-else :goal="goal" />
</template>
