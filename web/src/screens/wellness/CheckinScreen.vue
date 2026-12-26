<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { useRoute, useRouter } from 'vue-router'
import { MpActionbar, MpAlert, MpButton, MpEmpty, MpPage, MpSkeleton, type IconName } from '../../components/ui'
import { PageTopbar } from '../../layouts/templates'
import { dateFull, time } from '../../lib/format'
import { useMorningStep } from './body/morning'
import { takeCheckin } from './carry'
import CheckinFields from './checkin/CheckinFields.vue'
import CheckinSummary from './checkin/CheckinSummary.vue'
import { useCheckinForm } from './checkin/useCheckinForm'

/**
 * Morning check-in (/checkin, chromeless: the morning notification lands here; `?date=` another
 * day). One fast screen: sleep with a half-hour picker, the five 1-5 scales as big tap rows (5 is
 * ALWAYS good), resting HR / HRV / weight optional, flags and a note one tap away; yesterday's
 * answers faint beside today's. Save is the sticky bar at the bottom (field by field through the
 * outbox: offline it is kept and sent later). A saved morning folds into what it says against the
 * 30 days before it (CheckinSummary); "Edit" opens the form again. While an injury or an illness
 * is open, saving this morning's check-in goes on to the step that asks about them (/body/morning),
 * once a day.
 */
const { t } = useI18n()
const route = useRoute()
const router = useRouter()
const asked = computed(() => (typeof route.query.date === 'string' && /^\d{4}-\d{2}-\d{2}$/.test(route.query.date) ? route.query.date : null))
// taken as the screen opens, used or not: a later visit starts from the server
const form = useCheckinForm(asked, takeCheckin())
const payload = computed(() => form.payload.value)
const future = computed(() => !!payload.value?.is_future)

/** The form, or the saved morning folded into its summary. Opens on the summary when all five are answered and nothing carried in is unsaved. */
const editing = ref(true)
watch(
  () => payload.value?.date ?? null,
  (d) => {
    if (!d) return
    const r = payload.value?.record
    editing.value = form.dirty.value || !(r && r.answered >= r.of && r.of > 0)
  },
  { immediate: true },
)

function go(date: string | null): void {
  void router.replace({ query: date && date !== payload.value?.today ? { date } : {} })
}

const step = useMorningStep()
async function save(): Promise<void> {
  const here = route.fullPath
  const r = await form.submit()
  // while an injury or an illness is open, this morning's check-in is followed by one more page;
  // only from the page the save was tapped on: an athlete who has gone elsewhere meanwhile stays there
  if ((r === 'sent' || r === 'queued') && payload.value?.is_today && (await step.due())) {
    if (router.currentRoute.value.fullPath === here) void router.replace({ name: 'body-morning' })
    return
  }
  if (r === 'sent') {
    editing.value = false
    window.scrollTo({ top: 0, behavior: 'smooth' })
  }
}

const status = computed<{ text: string; icon?: IconName; tone?: 'ok' | 'info' | 'watch' }>(() => {
  const o = form.outcome.value
  if (form.dirty.value) {
    if (o === 'conflict') return { text: t('wellness.checkin.status.conflict'), icon: 'regular-warning-circle', tone: 'watch' }
    if (o === 'refused') return { text: t('wellness.checkin.status.refused'), icon: 'regular-warning-circle', tone: 'watch' }
    if (o === 'failed') return { text: t('wellness.checkin.status.failed'), icon: 'regular-warning-circle', tone: 'watch' }
    return { text: t('wellness.checkin.answered', { answered: form.answered.value, of: form.scales.value.length }) }
  }
  if (o === 'queued') return { text: t('wellness.checkin.status.queued'), icon: 'regular-cloud-slash', tone: 'info' }
  if (o === 'sent' && form.savedAt.value) return { text: t('wellness.checkin.status.saved', { time: time(new Date(form.savedAt.value)) }), icon: 'fill-check-circle', tone: 'ok' }
  return { text: t('wellness.checkin.answered', { answered: form.answered.value, of: form.scales.value.length }) }
})
const intro = computed(() => (form.answered.value === 0 ? t('wellness.checkin.intro') : null))
</script>

<template>
  <PageTopbar :title="t('wellness.checkin.title')" :sub="payload ? dateFull(payload.date) : undefined" :back="{ name: 'today' }">
  </PageTopbar>
  <MpPage class="min-h-[calc(100dvh-56px)]">
    <div class="flex flex-col gap-3 lg:gap-4 w-full max-w-[640px] mx-auto">
      <template v-if="!payload && form.query.isPending.value">
        <MpSkeleton shape="card" />
        <MpSkeleton shape="card" />
      </template>
      <MpEmpty v-else-if="payload && future" variant="card" tone="recovery" icon="duotone-sun-horizon" :title="t('wellness.checkin.future')">
        <template #actions><MpButton variant="secondary" @click="go(null)">{{ t('wellness.checkin.toToday') }}</MpButton></template>
      </MpEmpty>
      <MpEmpty v-else-if="!payload" variant="card" tone="recovery" icon="duotone-wifi-slash" :title="t('wellness.checkin.loadFailed')" :text="t('wellness.checkin.loadFailedText')">
        <template #actions><MpButton variant="secondary" icon="regular-arrow-clockwise" @click="form.query.refetch()">{{ t('common.retry') }}</MpButton></template>
      </MpEmpty>
      <template v-else-if="!editing">
        <CheckinSummary :payload="payload" />
        <div class="grid grid-cols-2 gap-2">
          <MpButton variant="secondary" icon="regular-pencil-simple" @click="editing = true">{{ t('wellness.checkin.edit') }}</MpButton>
          <MpButton variant="primary" icon-end="regular-caret-right" :to="{ name: 'today' }">{{ t('wellness.checkin.toToday') }}</MpButton>
        </div>
        <div class="flex justify-between gap-2">
          <MpButton variant="ghost" size="sm" icon="regular-caret-left" @click="go(payload.prev_date)">{{ t('wellness.checkin.prevDay') }}</MpButton>
          <MpButton v-if="payload.next_date" variant="ghost" size="sm" icon-end="regular-caret-right" @click="go(payload.next_date)">{{ t('wellness.checkin.nextDay') }}</MpButton>
        </div>
      </template>
      <template v-else>
        <MpAlert v-if="intro" tone="info" variant="compact" icon="regular-info" :text="intro" />
        <CheckinFields :form="form" />
      </template>
    </div>
    <MpActionbar v-if="payload && editing && !future" :status="status.text" :icon="status.icon" :tone="status.tone" class="lg:max-w-[640px] lg:mx-auto lg:w-full">
      <MpButton v-if="!form.dirty.value && payload.logged" variant="secondary" @click="editing = false">{{ t('wellness.checkin.done') }}</MpButton>
      <MpButton v-else variant="primary" icon="bold-check" :disabled="!form.dirty.value" :loading="form.saving.value" @click="save">{{ t('wellness.checkin.save') }}</MpButton>
    </MpActionbar>
  </MpPage>
</template>
