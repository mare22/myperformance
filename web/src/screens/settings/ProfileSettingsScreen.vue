<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import { useTrainingProfileQuery } from '../../api/profile'
import { MpButton, MpEmpty, MpPage, MpSkeleton } from '../../components/ui'
import { PageTopbar } from '../../layouts/templates'
import ProfileBasicsCard from './ProfileBasicsCard.vue'
import ProfileGoalCard from './ProfileGoalCard.vue'
import ProfileHeartCard from './ProfileHeartCard.vue'
import ProfilePaceCard from './ProfilePaceCard.vue'

/**
 * Settings -> Profile and zones (`/settings/profile`; GET /api/v1/profile/training and
 * /profile/nutrition-goal): the numbers the training analytics and the nutrition goal are
 * computed from, each card saved on its own. Basics (sex, date of birth, height, weight), Heart rate
 * and zones (the maximum heart rate and the zones that follow it or are typed by hand; resting and
 * threshold heart rate under "More options"), Pace (threshold pace, the grade-adjusted switch,
 * with the pace zones) and Nutrition goal. Every field may be empty and stays empty: the one number
 * offered is the estimate of the maximum heart rate from the age, marked as an estimate and
 * written only by a save.
 */
const { t } = useI18n()
const query = useTrainingProfileQuery()
const profile = computed(() => query.data.value)
</script>

<template>
  <PageTopbar :title="t('profileSettings.title')" :sub="t('profileSettings.sub')" :back="{ name: 'settings' }" />
  <MpPage>
    <div v-if="!profile && query.isPending.value" class="grid gap-3 lg:gap-4 lg:grid-cols-2 items-start" aria-busy="true">
      <MpSkeleton shape="card" />
      <MpSkeleton shape="card" />
    </div>
    <MpEmpty v-else-if="!profile" variant="card" tone="hr" icon="duotone-wifi-slash" :title="t('profileSettings.error.title')" :text="t('profileSettings.error.text')">
      <template #actions><MpButton variant="secondary" icon="regular-arrow-clockwise" @click="query.refetch()">{{ t('common.retry') }}</MpButton></template>
    </MpEmpty>
    <!-- two columns from 1024 px; on a phone the columns dissolve and the cards run Basics, Heart rate and zones, Pace, Nutrition goal -->
    <div v-else class="grid gap-3 lg:gap-4 lg:grid-cols-2 items-start">
      <div class="contents lg:flex lg:flex-col lg:gap-4 min-w-0">
        <ProfileBasicsCard class="order-1 lg:order-none" :profile="profile" />
        <ProfileGoalCard class="order-4 lg:order-none" />
      </div>
      <div class="contents lg:flex lg:flex-col lg:gap-4 min-w-0">
        <ProfileHeartCard class="order-2 lg:order-none" :profile="profile" />
        <ProfilePaceCard class="order-3 lg:order-none" :profile="profile" />
      </div>
    </div>
  </MpPage>
</template>
