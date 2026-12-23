<script setup lang="ts">
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { useSourcesQuery } from '../../api/sources'
import {
  useDisconnectStravaMutation,
  useStartStravaConnect,
  useStravaStatusQuery,
  useStravaSyncMutation,
} from '../../api/strava'
import {
  MpAlert,
  MpButton,
  MpCard,
  MpCardNote,
  MpEmpty,
  MpKpi,
  MpKpiGrid,
  MpList,
  MpModal,
  MpPage,
  MpProgress,
  MpRow,
  MpSkeleton,
  MpStatus,
} from '../../components/ui'
import { PageTopbar } from '../../layouts/templates'
import { dateLong, num } from '../../lib/format'
import { toast } from '../../lib/toast'
import { backfill, runNote, stravaCode, stravaError, stravaView } from './strava'
import { ago, at } from './when'

/**
 * Podešavanja -> Strava (`/settings/strava`; GET /api/v1/strava). One of three
 * states, the one this account is in, and nothing else:
 *  - not_configured: the server has no Strava application yet ("nije podešeno");
 *  - connect: what connecting does and the button (Strava's page, then /settings/strava/callback);
 *    while Garmin brings the activities it says so and asks first: connecting Strava switches
 *    (Garmin's key is forgotten);
 *  - connected: the last sync and its counts, the backfill while it owes anything, Strava's rate
 *    limit in words, "Sinhronizuj sada" and "Prekini vezu".
 * Writes go straight to the server (connecting needs Strava itself); refusals are said in words.
 */
const { t, te } = useI18n()
const query = useStravaStatusQuery()
const s = computed(() => query.data.value)
const view = computed(() => (s.value ? stravaView(s.value) : null))
const loading = computed(() => !s.value && query.isPending.value)

// ------------------------------------------------------------------ connect (a switch from Garmin asks first)
const sources = useSourcesQuery()
const garminLive = computed(() => sources.data.value?.active === 'garmin')
const anchor = computed(() => (sources.data.value?.switch.anchor ? dateLong(sources.data.value.switch.anchor) : null))
const confirmSwitch = ref(false)
const start = useStartStravaConnect()
const connectError = ref('')
async function connect(): Promise<void> {
  connectError.value = ''
  try {
    const url = await start.mutateAsync(garminLive.value)
    window.location.assign(url)
  } catch (error) {
    confirmSwitch.value = false
    connectError.value = stravaError(error, t, te)
  }
}
/** a connection Strava stopped honouring: say so above the button */
const broken = computed(() => {
  const code = s.value?.account?.last_error
  return code === 'token_invalid' || code === 'deauthorized' ? code : null
})

// ------------------------------------------------------------------ connected
const account = computed(() => s.value?.account ?? null)
const lastSync = computed(() => ago(account.value?.last_synced_at, t))
const run = computed(() => s.value?.last_run ?? null)
const runWhen = computed(() => ago(run.value?.finished_at ?? run.value?.started_at, t) ?? undefined)
const runTone = computed(() => ({ running: 'info', ok: 'ok', partial: 'watch', failed: 'watch' }) as const)
const limit = computed(() => {
  const r = s.value?.rate_limit
  if (!r) return null
  if (r.state === 'ok') return { tone: 'ok' as const, text: t('stravaSettings.limit.ok') }
  return { tone: 'watch' as const, text: t(`stravaSettings.limit.${r.state}_${r.window ?? 'short'}`, { at: at(r.until, t) ?? '' }) }
})
/** the run's note; a rate limit still in force is said once, on the status card, not again here */
const note = computed(() => {
  if (!run.value) return null
  if (limit.value?.tone === 'watch' && run.value.note?.startsWith('rate_limited')) return null
  return runNote(run.value, t, te)
})
const count = (v: number | undefined) => (v === undefined || v === null ? null : num(v))
const progress = computed(() => (s.value ? backfill(s.value) : null))
const share = (p: { done: number; total: number }) => (p.total > 0 ? p.done / p.total : null)


const sync = useStravaSyncMutation()
async function syncNow(): Promise<void> {
  try {
    await sync.mutateAsync()
    toast({ title: t('stravaSettings.sync.queued'), text: t('stravaSettings.sync.queuedText'), tone: 'ok' })
  } catch (error) {
    toast({ title: t('stravaSettings.sync.failed'), text: stravaError(error, t, te), tone: 'watch' })
  }
}
const running = computed(() => run.value?.status === 'running')

const confirmDisconnect = ref(false)
const disconnect = useDisconnectStravaMutation()
async function doDisconnect(): Promise<void> {
  try {
    const result = await disconnect.mutateAsync()
    confirmDisconnect.value = false
    toast({ title: t('stravaSettings.disconnect.done'), text: result.revoked_at_strava ? undefined : t('stravaSettings.disconnect.notRevoked'), tone: 'info' })
  } catch (error) {
    confirmDisconnect.value = false
    toast({ title: t('stravaSettings.disconnect.failed'), text: stravaError(error, t, te), tone: 'watch' })
  }
}
</script>

<template>
  <PageTopbar :title="t('stravaSettings.title')" :sub="t('stravaSettings.sub')" :back="{ name: 'settings' }" />
  <MpPage>
    <div v-if="loading" class="grid gap-3 lg:gap-4 lg:grid-cols-2 items-start" aria-busy="true">
      <MpSkeleton shape="card" />
      <MpSkeleton shape="card" />
    </div>
    <MpEmpty v-else-if="!s" variant="card" tone="info" icon="duotone-wifi-slash" :title="t('stravaSettings.error.title')" :text="t('stravaSettings.error.text')">
      <template #actions><MpButton variant="secondary" icon="regular-arrow-clockwise" @click="query.refetch()">{{ t('common.retry') }}</MpButton></template>
    </MpEmpty>

    <!-- no Strava application on the server yet -->
    <MpEmpty v-else-if="view === 'not_configured'" variant="card" tone="info" icon="duotone-plugs" :title="t('stravaSettings.notConfigured.title')" :text="t('stravaSettings.notConfigured.text')" />

    <!-- not connected: what connecting does, and the one button -->
    <div v-else-if="view === 'connect'" class="grid gap-3 lg:gap-4 lg:grid-cols-2 items-start">
      <MpCard variant="tone" tone="accent" icon="duotone-plugs-connected" :title="t('stravaSettings.connect.title')" title-tag="h2">
        <MpAlert v-if="garminLive" tone="info" :title="t('stravaSettings.switch.garminTitle')" :text="t('stravaSettings.switch.garminText')" />
        <MpAlert v-else-if="broken" tone="watch" :title="t('stravaSettings.broken.title')" :text="t(`stravaSettings.broken.${broken}`)" />
        <MpCardNote>{{ t('stravaSettings.connect.lead') }}</MpCardNote>
        <MpCardNote>{{ t('stravaSettings.connect.scope') }}</MpCardNote>
        <MpAlert v-if="connectError" tone="watch" variant="compact" :text="connectError" />
        <div>
          <MpButton variant="primary" size="lg" icon="regular-plugs-connected" :loading="start.isPending.value" @click="garminLive ? (confirmSwitch = true) : connect()">
            {{ start.isPending.value ? t('stravaSettings.connect.going') : garminLive ? t('stravaSettings.switch.confirm') : t(broken ? 'stravaSettings.connect.again' : 'stravaSettings.connect.action') }}
          </MpButton>
        </div>
        <MpCardNote>{{ t('stravaSettings.connect.first') }}</MpCardNote>
      </MpCard>
    </div>

    <!-- connected: today first (is it in sync), the rest below -->
    <div v-else class="grid gap-3 lg:gap-4 lg:grid-cols-2 items-start">
      <div class="flex flex-col gap-3 lg:gap-4 min-w-0">
        <MpCard variant="tone" tone="accent" icon="duotone-plugs-connected" :title="t('stravaSettings.account.title')" title-tag="h2">
          <template #header-end><MpStatus tone="ok">{{ t('stravaSettings.status.connected') }}</MpStatus></template>
          <MpList variant="plain">
            <MpRow :title="running ? t('stravaSettings.sync.running') : lastSync ?? t('stravaSettings.account.never')" :sub="t('stravaSettings.account.lastSync')" icon="duotone-arrows-clockwise" tone="accent" />
            <MpRow v-if="account?.connected_at" :title="dateLong(account.connected_at)" :sub="t('stravaSettings.account.since')" icon="duotone-calendar-check" tone="accent" />
          </MpList>
          <MpAlert v-if="account?.last_error && !broken" tone="watch" variant="compact" :text="stravaCode(account.last_error, t, te)" />
          <MpAlert v-if="limit && limit.tone === 'watch'" tone="info" icon="regular-clock" :title="limit.text" :text="t('stravaSettings.limit.shared')" />
          <template #footer>
            <div class="flex flex-wrap items-center gap-2 min-w-0">
              <MpButton variant="secondary" icon="regular-arrows-clockwise" :loading="sync.isPending.value || running" :disabled="sync.isPending.value || running" @click="syncNow">
                {{ running ? t('stravaSettings.sync.running') : t('stravaSettings.sync.action') }}
              </MpButton>
              <MpButton variant="ghost" icon="regular-link-break" @click="confirmDisconnect = true">{{ t('stravaSettings.disconnect.action') }}</MpButton>
            </div>
          </template>
        </MpCard>

        <!-- the backfill, only while it owes anything -->
        <MpCard v-if="progress && progress.pending > 0" icon="duotone-cloud-arrow-down" tone="volume" :title="t('stravaSettings.backfill.title')" title-tag="h2">
          <MpProgress
            :label="t('stravaSettings.backfill.details')"
            :value="share(progress.details)"
            tone="volume"
            :display="num(progress.details.done)"
            :display-unit="`/ ${num(progress.details.total)}`"
          />
          <MpProgress
            :label="t('stravaSettings.backfill.streams')"
            :value="share(progress.streams)"
            tone="volume"
            :display="num(progress.streams.done)"
            :display-unit="`/ ${num(progress.streams.total)}`"
          />
          <MpCardNote>{{ t('stravaSettings.backfill.auto') }}</MpCardNote>
        </MpCard>
      </div>

      <div class="flex flex-col gap-3 lg:gap-4 min-w-0">
        <MpCard icon="duotone-arrows-clockwise" tone="accent" :title="t('stravaSettings.run.title')" :window="run ? runWhen : undefined" title-tag="h2">
          <template v-if="run" #header-end><MpStatus :tone="runTone[run.status]">{{ t(`stravaSettings.run.status.${run.status}`) }}</MpStatus></template>
          <template v-if="run">
            <MpKpiGrid :cols="4">
              <MpKpi size="sm" :label="t('stravaSettings.run.summaries')" :value="count(run.counts.summaries)" tone="accent" />
              <MpKpi size="sm" :label="t('stravaSettings.run.details')" :value="count(run.counts.details)" tone="accent" />
              <MpKpi size="sm" :label="t('stravaSettings.run.streams')" :value="count(run.counts.streams)" tone="accent" />
              <MpKpi size="sm" :label="t('stravaSettings.run.deleted')" :value="count(run.counts.deleted)" tone="accent" />
            </MpKpiGrid>
            <MpCardNote>{{ run.mode && te(`stravaSettings.run.mode.${run.mode}`) ? t(`stravaSettings.run.mode.${run.mode}`) : t('stravaSettings.run.mode.other') }}</MpCardNote>
            <MpAlert v-if="note" :tone="run.status === 'failed' ? 'watch' : 'info'" variant="compact" :text="note" />
          </template>
          <MpCardNote v-else>{{ t('stravaSettings.run.none') }}</MpCardNote>
          <!-- Strava's limit in words when it lets syncs run (a wait is said on the status card) -->
          <MpList v-if="limit && limit.tone === 'ok'" variant="plain">
            <MpRow :title="limit.text" :sub="t('stravaSettings.limit.shared')" icon="duotone-gauge" tone="ok" />
          </MpList>
        </MpCard>
      </div>
    </div>

    <!-- a switch from Garmin: asked first -->
    <MpModal v-model:open="confirmSwitch" variant="confirm" size="sm" icon="duotone-arrows-left-right" tone="info" :title="t('stravaSettings.switch.title')">
      <p>{{ anchor ? t('stravaSettings.switch.text', { date: anchor }) : t('stravaSettings.switch.textNoDate') }}</p>
      <template #footer>
        <MpButton @click="confirmSwitch = false">{{ t('stravaSettings.switch.cancel') }}</MpButton>
        <MpButton variant="primary" :loading="start.isPending.value" @click="connect">{{ t('stravaSettings.switch.confirm') }}</MpButton>
      </template>
    </MpModal>

    <MpModal v-model:open="confirmDisconnect" variant="confirm" size="sm" icon="duotone-plugs" tone="info" :title="t('stravaSettings.disconnect.title')">
      <p>{{ t('stravaSettings.disconnect.text') }}</p>
      <template #footer>
        <MpButton @click="confirmDisconnect = false">{{ t('stravaSettings.disconnect.cancel') }}</MpButton>
        <MpButton variant="danger" :loading="disconnect.isPending.value" @click="doDisconnect">{{ t('stravaSettings.disconnect.confirm') }}</MpButton>
      </template>
    </MpModal>
  </MpPage>
</template>
