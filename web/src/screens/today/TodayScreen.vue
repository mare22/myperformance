<script setup lang="ts">
import { computed } from 'vue'
import { Translation, useI18n } from 'vue-i18n'
import { useTodayQuery } from '../../api/training'
import InboxEntry from '../wellness/inbox/InboxEntry.vue'
import { MpAlert, MpAvatar, MpButton, MpCard, MpEmpty, MpKpi, MpKpiGrid, MpSkeleton, MpSkeletonRow, MpTopbar } from '../../components/ui'
import { PageDashboard } from '../../layouts/templates'
import { date, dateFull } from '../../lib/format'
import { initials } from '../../navigation'
import { useAuthStore } from '../../stores/auth'
import TodayLastActivity from './TodayLastActivity.vue'
import TodayNumbers from './TodayNumbers.vue'
import TodayPlanToday from './TodayPlanToday.vue'
import TodayRace from './TodayRace.vue'
import TodayReadiness from './TodayReadiness.vue'
import TodayRecovery from './TodayRecovery.vue'
import TodaySpike from './TodaySpike.vue'
import TodayWeek from './TodayWeek.vue'
import ProposalsSection from '../ai/ProposalsSection.vue'
import { capital, firedSpike } from './today'

/**
 * Danas (theme tpl-danas, page template PageDashboard): readiness put into words with the
 * morning's recovery as doorways, what is stale and the spike rule when it fires, today's planned
 * session, this week's strip with today inside it, the key numbers as doorways to Statistika, the
 * last activity, the next race and six weeks of recovery; the coach's plan changes waiting for
 * Prihvati / Odbij sit above today's session when any wait. Phone: one column in that order;
 * from 1024 px the numbers, the race and recovery move to the side column. One payload
 * (GET /training/today); every caveat it sends is drawn or sits behind an "i".
 */
const { t } = useI18n()
const auth = useAuthStore()
const query = useTodayQuery()

const firstName = computed(() => auth.user?.name.trim().split(/\s+/)[0] ?? '')
const data = computed(() => query.data.value)
const today = computed(() => capital(dateFull(data.value?.today ?? new Date())))
const hour = new Date().getHours()
const greeting = hour < 12 ? 'morning' : hour < 18 ? 'day' : 'evening'

const loading = computed(() => !data.value && query.isPending.value)
const skeletonTiles = [
  { key: 'fitness', tone: 'fitness' },
  { key: 'fatigue', tone: 'fatigue' },
  { key: 'time', tone: 'time' },
  { key: 'load', tone: 'fatigue' },
] as const
const empty = computed(() => !!data.value && data.value.last_activity === null && !data.value.form.available)
const todayDay = computed(() => data.value?.week_strip.days.find((d) => d.is_today) ?? null)
const spike = computed(() => (data.value ? firedSpike(data.value) : null))
const stale = computed(() => {
  const f = data.value?.freshness
  if (!f?.stale) return []
  return f.reasons.map((r) => {
    if (r.code === 'sync_old') return t('screens.today.fresh.sync_old', { days: r.days })
    if (r.code === 'curves_behind') return t('screens.today.fresh.curves_behind', { date: date(r.through) })
    return t('screens.today.fresh.never_synced')
  })
})
</script>

<template>
  <PageDashboard>
    <template #topbar>
      <MpTopbar variant="greeting" :eyebrow="today">
        <template #title>
          <Translation :keypath="`screens.today.greeting.${greeting}`" scope="global"><template #name><em>{{ firstName }}</em></template></Translation>
        </template>
        <template #actions>
          <MpAvatar :to="{ name: 'settings' }" size="md" tone="accent" :initials="initials(auth.user?.name ?? '')" :label="t('nav.account')" />
        </template>
      </MpTopbar>
    </template>

    <template #hero>
      <!-- loading: the real layout in skeletons -->
      <MpCard v-if="loading" variant="tone" tone="form" state="loading" :title="t('screens.today.readiness.title')" icon="duotone-battery-charging">
        <div class="flex flex-col gap-3" aria-busy="true" :aria-label="t('screens.today.state.loading')">
          <MpSkeleton shape="num" />
          <MpSkeleton shape="text" />
          <MpSkeleton shape="text" w="medium" />
        </div>
      </MpCard>
      <!-- error: the screen says so and offers the one action -->
      <MpEmpty v-else-if="!data" variant="card" tone="form" icon="duotone-wifi-slash" :title="t('screens.today.state.error')" :text="t('screens.today.state.errorText')">
        <template #actions><MpButton variant="secondary" icon="regular-arrow-clockwise" @click="query.refetch()">{{ t('common.retry') }}</MpButton></template>
      </MpEmpty>
      <!-- nothing on file yet -->
      <MpEmpty v-else-if="empty" variant="card" tone="run" icon="duotone-person-simple-run" :title="t('screens.today.state.emptyTitle')" :text="t('screens.today.state.emptyText')" />
      <template v-else>
        <TodayReadiness :data="data" />
        <MpAlert v-for="line in stale" :key="line" tone="info" variant="compact" :text="line" icon="regular-cloud-slash" />
        <TodaySpike v-if="spike" :session="spike" :block="data.spikes" />
      </template>
    </template>

    <div v-if="loading" class="flex flex-col gap-3" aria-busy="true">
      <MpSkeleton shape="card" />
      <MpSkeletonRow />
      <MpSkeletonRow />
    </div>
    <template v-else-if="data && !empty">
      <!-- Za upis: what waits for the athlete today (a rating, the gym's exercises, the morning); opens the app-level sheet -->
      <InboxEntry />
      <!-- the coach's plan changes waiting for Prihvati / Odbij (none: nothing drawn) -->
      <ProposalsSection />
      <TodayPlanToday v-if="todayDay && todayDay.planned.length" :day="todayDay" />
      <TodayWeek :data="data" />
      <TodayNumbers class="lg:hidden" :data="data" />
      <TodayLastActivity v-if="data.last_activity" :row="data.last_activity" />
    </template>

    <template v-if="loading || (data && !empty)" #aside>
      <MpKpiGrid v-if="loading" :cols="2" aria-busy="true">
        <MpKpi v-for="k in skeletonTiles" :key="k.key" :label="t(`screens.today.kpi.${k.key}`)" :value="null" :tone="k.tone" loading />
      </MpKpiGrid>
      <template v-else-if="data">
        <TodayNumbers class="hidden lg:flex" :data="data" />
        <TodayRace v-if="data.next_race" :race="data.next_race" />
        <TodayRecovery :recovery="data.recovery" />
      </template>
    </template>
  </PageDashboard>
</template>
