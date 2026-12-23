<script setup lang="ts">
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import {
  useConnectGarminMutation,
  useDisconnectGarminMutation,
  useGarminSyncMutation,
  useReplaceGarminKeyMutation,
  useSourcesQuery,
} from '../../api/sources'
import {
  MpAlert,
  MpButton,
  MpCard,
  MpCardNote,
  MpEmpty,
  MpField,
  MpInput,
  MpLink,
  MpList,
  MpModal,
  MpPage,
  MpProgress,
  MpRow,
  MpSegmented,
  MpSkeleton,
  MpStatus,
} from '../../components/ui'
import { PageTopbar } from '../../layouts/templates'
import { dateLong, num } from '../../lib/format'
import { toast } from '../../lib/toast'
import { garminCode, garminError, garminRunNote, keyDaysLabel } from './sources'
import { ago, at } from './when'

/**
 * Podešavanja -> Garmin (`/settings/garmin`; GET /api/v1/sources). Garmin as the
 * activity source, connected with the user's own Personal API key (pasted here, sent once, never
 * shown again). Activities come from one source at a time: connecting Garmin while Strava brings
 * them says so first, then disconnects Strava; only what started after the newest session already
 * here comes in. One of three states:
 *  - not offered: the server has Garmin switched off (`garmin.enabled`);
 *  - connect: what connecting does and the button (the key sheet);
 *  - connected: the last sync, the key, the backfill while it owes anything, the last run;
 *    "Sinhronizuj sada", "Novi ključ", "Prekini vezu".
 */
const { t, te } = useI18n()
const query = useSourcesQuery()
const s = computed(() => query.data.value)
const loading = computed(() => !s.value && query.isPending.value)
const garmin = computed(() => s.value?.providers.garmin ?? null)
const connected = computed(() => s.value?.active === 'garmin')
const stravaLive = computed(() => s.value?.active === 'strava')
const anchor = computed(() => (s.value?.switch.anchor ? dateLong(s.value.switch.anchor) : null))

// ------------------------------------------------------------------ connected: status
const account = computed(() => garmin.value?.account ?? null)
const lastSync = computed(() => ago(account.value?.last_synced_at, t))
const run = computed(() => garmin.value?.last_run ?? null)
const running = computed(() => run.value?.status === 'running')
const paused = computed(() => {
  const r = garmin.value?.rate_limit
  return r?.state === 'paused' ? (at(r.until, t) ?? '') : null
})
const keyBroken = computed(() => account.value?.last_error === 'key_invalid')
const keyExpires = computed(() => (account.value?.key_expires_at ? dateLong(account.value.key_expires_at) : null))
const keySoon = computed(() => {
  const iso = account.value?.key_expires_at
  return !!iso && new Date(iso).getTime() - Date.now() < 7 * 86_400_000
})
const note = computed(() => (run.value ? garminRunNote(run.value, t, te) : null))
const progress = computed(() => {
  const g = garmin.value
  if (!g?.pending || !g.backfill) return null
  const total = g.pending.details + g.pending.streams
  return total > 0
    ? {
        details: { done: Math.max(0, g.backfill.activities - g.pending.details), total: g.backfill.activities },
        files: { done: Math.max(0, g.backfill.streams - g.pending.streams), total: g.backfill.streams },
      }
    : null
})
const share = (p: { done: number; total: number }) => (p.total > 0 ? p.done / p.total : null)

// ------------------------------------------------------------------ the key: connect (or switch), a new one
const sheet = ref<'connect' | 'key' | null>(null)
const key = ref('')
const days = ref(365)
const formError = ref('')
const connectGarmin = useConnectGarminMutation()
const replaceKey = useReplaceGarminKeyMutation()
const dayOptions = computed(() => (garmin.value?.key_valid_days ?? [30, 90, 180, 365]).map((d) => ({ value: d, label: keyDaysLabel(d, t) })))
const switching = computed(() => sheet.value === 'connect' && stravaLive.value)

function openSheet(mode: 'connect' | 'key'): void {
  key.value = ''
  days.value = 365
  formError.value = ''
  sheet.value = mode
}
async function submitKey(): Promise<void> {
  formError.value = ''
  const apiKey = key.value.trim()
  if (!apiKey) {
    formError.value = t('garminSettings.key.keyMissing')
    return
  }
  try {
    if (sheet.value === 'key') {
      await replaceKey.mutateAsync({ api_key: apiKey, key_valid_days: days.value })
      toast({ title: t('garminSettings.key.keySaved'), tone: 'ok' })
    } else {
      const result = await connectGarmin.mutateAsync({ api_key: apiKey, key_valid_days: days.value, replace: switching.value })
      toast({
        title: t('garminSettings.key.connected'),
        text: result.revoked_at_strava === false ? t('garminSettings.key.stravaNotRevoked') : t('garminSettings.key.connectedText'),
        tone: 'ok',
      })
    }
    key.value = ''
    sheet.value = null
  } catch (error) {
    formError.value = garminError(error, t, te)
  }
}

// ------------------------------------------------------------------ connected: sync, disconnect
const sync = useGarminSyncMutation()
async function syncNow(): Promise<void> {
  try {
    await sync.mutateAsync()
    toast({ title: t('garminSettings.sync.queued'), text: t('garminSettings.sync.queuedText'), tone: 'ok' })
  } catch (error) {
    toast({ title: t('garminSettings.sync.failed'), text: garminError(error, t, te), tone: 'watch' })
  }
}
const confirmDisconnect = ref(false)
const disconnect = useDisconnectGarminMutation()
async function doDisconnect(): Promise<void> {
  try {
    await disconnect.mutateAsync()
    confirmDisconnect.value = false
    toast({ title: t('garminSettings.disconnect.done'), text: t('garminSettings.disconnect.deleteKey'), tone: 'info' })
  } catch (error) {
    confirmDisconnect.value = false
    toast({ title: t('garminSettings.disconnect.failed'), text: garminError(error, t, te), tone: 'watch' })
  }
}
</script>

<template>
  <PageTopbar :title="t('garminSettings.title')" :sub="t('garminSettings.sub')" :back="{ name: 'settings' }" />
  <MpPage>
    <div v-if="loading" class="grid gap-3 lg:gap-4 lg:grid-cols-2 items-start" aria-busy="true">
      <MpSkeleton shape="card" />
      <MpSkeleton shape="card" />
    </div>
    <MpEmpty v-else-if="!s" variant="card" tone="info" icon="duotone-wifi-slash" :title="t('garminSettings.error.title')" :text="t('garminSettings.error.text')">
      <template #actions><MpButton variant="secondary" icon="regular-arrow-clockwise" @click="query.refetch()">{{ t('common.retry') }}</MpButton></template>
    </MpEmpty>

    <!-- the server has Garmin switched off -->
    <MpEmpty v-else-if="!garmin?.available" variant="card" tone="info" icon="duotone-plugs" :title="t('garminSettings.notAvailable.title')" :text="t('garminSettings.notAvailable.text')" />

    <!-- not connected: what connecting does, and the one button -->
    <div v-else-if="!connected" class="grid gap-3 lg:gap-4 lg:grid-cols-2 items-start">
      <MpCard variant="tone" tone="accent" icon="duotone-plugs-connected" :title="t('garminSettings.connect.title')" title-tag="h2">
        <MpAlert v-if="stravaLive" tone="info" :title="t('garminSettings.connect.stravaTitle')" :text="t('garminSettings.connect.stravaText')" />
        <MpCardNote>{{ t('garminSettings.connect.lead') }}</MpCardNote>
        <MpCardNote>{{ t('garminSettings.connect.history') }}</MpCardNote>
        <div>
          <MpButton variant="primary" size="lg" icon="regular-plugs-connected" @click="openSheet('connect')">
            {{ stravaLive ? t('garminSettings.connect.switchAction') : t('garminSettings.connect.action') }}
          </MpButton>
        </div>
      </MpCard>
    </div>

    <!-- connected: today first (is it in sync), the rest below -->
    <div v-else class="grid gap-3 lg:gap-4 lg:grid-cols-2 items-start">
      <div class="flex flex-col gap-3 lg:gap-4 min-w-0">
        <MpCard variant="tone" tone="accent" icon="duotone-plugs-connected" :title="t('garminSettings.account.title')" title-tag="h2">
          <template #header-end><MpStatus tone="ok">{{ t('garminSettings.status.connected') }}</MpStatus></template>
          <MpList variant="plain">
            <MpRow :title="running ? t('garminSettings.sync.running') : lastSync ?? t('garminSettings.account.never')" :sub="t('garminSettings.account.lastSync')" icon="duotone-arrows-clockwise" tone="accent" />
            <MpRow v-if="account?.connected_at" :title="dateLong(account.connected_at)" :sub="t('garminSettings.account.since')" icon="duotone-calendar-check" tone="accent" />
            <MpRow v-if="account?.import_from" :title="dateLong(account.import_from)" :sub="t('garminSettings.account.importsFrom')" icon="duotone-cloud-arrow-down" tone="accent" />
            <MpRow v-if="keyExpires" :title="keyExpires" :sub="t('garminSettings.account.keyExpires')" icon="duotone-key" :tone="keySoon ? 'watch' : 'accent'" />
          </MpList>
          <MpAlert v-if="keyBroken" tone="watch" :title="t('garminSettings.key.keyBrokenTitle')" :text="t('garminSettings.key.keyBrokenText')" />
          <MpAlert v-else-if="keySoon" tone="watch" variant="compact" :text="t('garminSettings.key.keySoon')" />
          <MpAlert v-if="paused" tone="info" icon="regular-clock" :title="t('garminSettings.key.paused', { at: paused })" :text="t('garminSettings.key.pausedText')" />
          <MpAlert v-else-if="account?.last_error && !keyBroken" tone="watch" variant="compact" :text="garminCode(account.last_error, t, te)" />
          <template #footer>
            <div class="flex flex-wrap items-center gap-2 min-w-0">
              <MpButton variant="secondary" icon="regular-arrows-clockwise" :loading="sync.isPending.value || running" :disabled="sync.isPending.value || running || !!paused || keyBroken" @click="syncNow">
                {{ running ? t('garminSettings.sync.running') : t('garminSettings.sync.action') }}
              </MpButton>
              <MpButton :variant="keyBroken || keySoon ? 'primary' : 'ghost'" icon="regular-lock-simple" @click="openSheet('key')">{{ t('garminSettings.key.replaceKey') }}</MpButton>
              <MpButton variant="ghost" icon="regular-link-break" @click="confirmDisconnect = true">{{ t('garminSettings.disconnect.action') }}</MpButton>
            </div>
          </template>
        </MpCard>

        <!-- the backfill, only while it owes anything -->
        <MpCard v-if="progress" icon="duotone-cloud-arrow-down" tone="volume" :title="t('garminSettings.backfill.title')" title-tag="h2">
          <MpProgress :label="t('garminSettings.backfill.details')" :value="share(progress.details)" tone="volume" :display="num(progress.details.done)" :display-unit="`/ ${num(progress.details.total)}`" />
          <MpProgress :label="t('garminSettings.backfill.files')" :value="share(progress.files)" tone="volume" :display="num(progress.files.done)" :display-unit="`/ ${num(progress.files.total)}`" />
          <MpCardNote>{{ t('garminSettings.backfill.auto') }}</MpCardNote>
        </MpCard>
      </div>

      <div class="flex flex-col gap-3 lg:gap-4 min-w-0">
        <MpCard icon="duotone-arrows-clockwise" tone="accent" :title="t('garminSettings.run.title')" title-tag="h2">
          <template v-if="run">
            <MpList variant="plain">
              <MpRow :title="t(`stravaSettings.run.status.${run.status}`)" :sub="ago(run.finished_at ?? run.started_at, t) ?? ''" icon="duotone-arrows-clockwise" tone="accent" />
            </MpList>
            <MpAlert v-if="note" :tone="run.status === 'failed' ? 'watch' : 'info'" variant="compact" :text="note" />
          </template>
          <MpCardNote v-else>{{ t('garminSettings.run.none') }}</MpCardNote>
        </MpCard>
      </div>
    </div>

    <!-- the key: connect (switching from Strava says so) or a new one -->
    <MpModal :open="sheet !== null" size="md" icon="duotone-key" tone="accent" :title="sheet === 'key' ? t('garminSettings.key.keyTitle') : t('garminSettings.key.connectTitle')" @update:open="(v) => (sheet = v ? sheet : null)">
      <div class="flex flex-col gap-3">
        <MpAlert v-if="switching" tone="info" :title="t('garminSettings.key.switchTitle')" :text="anchor ? t('garminSettings.key.switchText', { date: anchor }) : t('garminSettings.key.switchTextNoDate')" />
        <p>{{ t('garminSettings.key.lead') }}</p>
        <p>
          {{ t('garminSettings.key.step1') }}
          <MpLink :href="garmin?.key_page" target="_blank" rel="noopener noreferrer" icon="regular-arrow-square-out">{{ t('garminSettings.key.openKeyPage') }}</MpLink>
        </p>
        <MpField :label="t('garminSettings.key.keyLabel')" :hint="t('garminSettings.key.keyHint')" :error="formError || undefined">
          <MpInput v-model="key" type="password" autocomplete="off" spellcheck="false" mono :invalid="!!formError" />
        </MpField>
        <MpSegmented v-model="days" :label="t('garminSettings.key.validLabel')" :options="dayOptions" block />
        <p>{{ t('garminSettings.key.validHint') }}</p>
      </div>
      <template #footer>
        <MpButton @click="sheet = null">{{ t('garminSettings.key.cancel') }}</MpButton>
        <MpButton variant="primary" :loading="connectGarmin.isPending.value || replaceKey.isPending.value" @click="submitKey">
          {{ sheet === 'key' ? t('garminSettings.key.saveKey') : switching ? t('garminSettings.key.switchConfirm') : t('garminSettings.key.connect') }}
        </MpButton>
      </template>
    </MpModal>

    <!-- disconnect -->
    <MpModal v-model:open="confirmDisconnect" variant="confirm" size="sm" icon="duotone-plugs" tone="info" :title="t('garminSettings.disconnect.title')">
      <p>{{ t('garminSettings.disconnect.text') }}</p>
      <template #footer>
        <MpButton @click="confirmDisconnect = false">{{ t('garminSettings.key.cancel') }}</MpButton>
        <MpButton variant="danger" :loading="disconnect.isPending.value" @click="doDisconnect">{{ t('garminSettings.disconnect.confirm') }}</MpButton>
      </template>
    </MpModal>
  </MpPage>
</template>
