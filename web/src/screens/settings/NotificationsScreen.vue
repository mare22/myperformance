<script setup lang="ts">
import axios from 'axios'
import { useQueryClient } from '@tanstack/vue-query'
import { computed, onMounted, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { toApiError } from '../../api/errors'
import {
  endpointHash,
  pushKeys,
  pushSupport,
  useDisablePushMutation,
  useEnablePushMutation,
  useMorningPreviewQuery,
  useMorningPushMutation,
  usePushQuery,
  useRemoveDeviceMutation,
  useTestPushMutation,
  type PushDevice,
  type PushPayload,
  type PushSupport,
} from '../../api/push'
import { BRAND_NAME } from '../../brand'
import {
  MpAlert,
  MpButton,
  MpCard,
  MpCardNote,
  MpDevice,
  MpEmpty,
  MpField,
  MpInput,
  MpList,
  MpPage,
  MpRow,
  MpSkeleton,
  MpStatus,
  MpToggle,
} from '../../components/ui'
import { PageTopbar } from '../../layouts/templates'
import { date, num } from '../../lib/format'
import { toast } from '../../lib/toast'
import { deviceName, serviceName } from './push'
import { ago } from './when'

/**
 * Settings -> Notifications (`/settings/notifications`). One notification a
 * morning and a test button, nothing more. Today first: can THIS device receive it (and how to
 * get there: the iPhone's "Add to Home Screen" first, a browser that cannot, a permission said no
 * to), then the morning notification (on/off, the minute, what it would say now and when it stays
 * silent), then every device with remove and the test. Declarative Web Push, no service worker:
 * the permission prompt comes only from the tap on "Turn on notifications".
 */
const { t, te } = useI18n()
const qc = useQueryClient()
const query = usePushQuery()
const p = computed(() => query.data.value)
const loading = computed(() => !p.value && query.isPending.value)

// ------------------------------------------------------------------ this device
const support = ref<PushSupport | null>(null)
const hash = ref<string | null>(null)
async function readDevice(): Promise<void> {
  support.value = await pushSupport()
  hash.value = support.value === 'on' ? await endpointHash() : null
}
onMounted(readDevice)
const isApple = /iPhone|iPad|iPod|Macintosh/.test(navigator.userAgent)

function pushError(error: unknown): string {
  const e = toApiError(error)
  if (e.status === null) return t('common.network')
  if (e.code && te(`pushSettings.errors.${e.code}`)) return t(`pushSettings.errors.${e.code}`, { max: p.value?.max_devices ?? 10 })
  return t('pushSettings.errors.other')
}

const enable = useEnablePushMutation()
async function turnOn(): Promise<void> {
  if (!p.value) return
  try {
    const { state } = await enable.mutateAsync(p.value) // the tap is what lets the prompt show
    support.value = state
    if (state === 'on') {
      hash.value = await endpointHash()
      toast({ title: t('pushSettings.device.enabled'), tone: 'ok' })
    }
  } catch (error) {
    toast({ title: t('pushSettings.device.enableFailed'), text: pushError(error), tone: 'watch' })
    await readDevice()
  }
}
const disable = useDisablePushMutation()
async function turnOff(): Promise<void> {
  try {
    support.value = await disable.mutateAsync()
    hash.value = null
    toast({ title: t('pushSettings.device.disabled'), tone: 'info' })
  } catch (error) {
    toast({ title: t('pushSettings.errors.failed'), text: pushError(error), tone: 'watch' })
    await readDevice()
  }
}

// ------------------------------------------------------------------ the morning notification
const morning = useMorningPushMutation()
const enabled = ref(false)
const minute = ref('07:30')
watch(
  () => p.value?.morning,
  (m) => {
    if (!m) return
    enabled.value = m.enabled
    minute.value = m.time
  },
  { immediate: true },
)
async function saveMorning(patch: { enabled?: boolean; time?: string }): Promise<void> {
  if (!p.value) return
  try {
    await morning.mutateAsync({ ...patch, updated_at: p.value.updated_at })
    void qc.invalidateQueries({ queryKey: pushKeys.preview() })
  } catch (error) {
    // 409 stale: another device changed it; show what is on the server now
    if (axios.isAxiosError(error) && error.response?.status === 409) {
      const current = (error.response.data as { current?: PushPayload }).current
      if (current) qc.setQueryData(pushKeys.settings(), current)
      toast({ title: t('pushSettings.morning.stale'), tone: 'info' })
    } else {
      toast({ title: t('pushSettings.errors.failed'), text: pushError(error), tone: 'watch' })
    }
    enabled.value = p.value?.morning.enabled ?? false
    minute.value = p.value?.morning.time ?? '07:30'
  }
}
function toggleMorning(value: boolean): void {
  enabled.value = value
  void saveMorning({ enabled: value })
}
function saveMinute(): void {
  if (!/^([01]\d|2[0-3]):[0-5]\d$/.test(minute.value) || minute.value === p.value?.morning.time) return
  void saveMorning({ time: minute.value })
}
const preview = useMorningPreviewQuery(() => !!p.value?.supported)
const pv = computed(() => preview.data.value)

// ------------------------------------------------------------------ devices
const devices = computed(() => p.value?.devices ?? [])
function deviceSub(d: PushDevice): string {
  const parts = [serviceName(d.service), d.created_at ? t('pushSettings.devices.added', { date: date(d.created_at) }) : null]
  const ok = ago(d.last_success_at, t)
  if (ok) parts.push(t('pushSettings.devices.lastOk', { when: ok }))
  if (d.failure_count > 0) parts.push(t('pushSettings.devices.failing', { n: num(d.failure_count) }, d.failure_count))
  return parts.filter(Boolean).join(' · ')
}
const remove = useRemoveDeviceMutation()
async function removeDevice(d: PushDevice): Promise<void> {
  try {
    await remove.mutateAsync(d.id)
    toast({ title: t('pushSettings.devices.removed'), tone: 'info' })
  } catch (error) {
    toast({ title: t('pushSettings.errors.failed'), text: pushError(error), tone: 'watch' })
  }
}

const test = useTestPushMutation()
async function sendTest(): Promise<void> {
  try {
    const r = await test.mutateAsync()
    const extra = [
      r.removed ? t('pushSettings.test.removed', { n: num(r.removed) }, r.removed) : null,
      r.failed ? t('pushSettings.test.failed', { n: num(r.failed) }, r.failed) : null,
    ].filter(Boolean).join(' ')
    toast({
      title: r.sent > 0 ? t('pushSettings.test.sent', { n: num(r.sent) }, r.sent) : t('pushSettings.test.none'),
      text: extra || undefined,
      tone: r.sent > 0 ? 'ok' : 'watch',
    })
  } catch (error) {
    toast({ title: t('pushSettings.errors.failed'), text: pushError(error), tone: 'watch' })
  }
}
</script>

<template>
  <PageTopbar :title="t('pushSettings.title')" :sub="t('pushSettings.sub')" :back="{ name: 'settings' }" />
  <MpPage>
    <div v-if="loading" class="grid gap-3 lg:gap-4 lg:grid-cols-2 items-start" aria-busy="true">
      <MpSkeleton shape="card" />
      <MpSkeleton shape="card" />
    </div>
    <MpEmpty v-else-if="!p" variant="card" tone="info" icon="duotone-wifi-slash" :title="t('pushSettings.error.title')" :text="t('pushSettings.error.text')">
      <template #actions><MpButton variant="secondary" icon="regular-arrow-clockwise" @click="query.refetch()">{{ t('common.retry') }}</MpButton></template>
    </MpEmpty>
    <MpEmpty v-else-if="!p.supported" variant="card" tone="info" icon="duotone-bell-simple-slash" :title="t('pushSettings.notConfigured.title')" :text="t('pushSettings.notConfigured.text')" />

    <div v-else class="grid gap-3 lg:gap-4 lg:grid-cols-2 items-start">
      <div class="flex flex-col gap-3 lg:gap-4 min-w-0">
        <!-- this device first: the one thing to do here -->
        <MpCard variant="tone" tone="accent" icon="duotone-device-mobile" :title="t('pushSettings.device.title')" title-tag="h2" :state="support === null ? 'loading' : undefined">
          <template v-if="support === 'on'" #header-end><MpStatus tone="ok">{{ t('pushSettings.device.on') }}</MpStatus></template>
          <template v-else-if="support === 'ready'" #header-end><MpStatus>{{ t('pushSettings.device.off') }}</MpStatus></template>

          <template v-if="support === 'on'">
            <MpCardNote>{{ t('pushSettings.device.onText') }}</MpCardNote>
            <div><MpButton variant="ghost" icon="regular-bell-slash" :loading="disable.isPending.value" @click="turnOff">{{ t('pushSettings.device.disable') }}</MpButton></div>
          </template>

          <template v-else-if="support === 'ready'">
            <MpCardNote>{{ t('pushSettings.device.ready') }}</MpCardNote>
            <div>
              <MpButton variant="primary" size="lg" icon="regular-bell" :loading="enable.isPending.value" @click="turnOn">
                {{ enable.isPending.value ? t('pushSettings.device.enabling') : t('pushSettings.device.enable') }}
              </MpButton>
            </div>
          </template>

          <!-- iPhone / iPad in a Safari tab: the Home Screen first -->
          <template v-else-if="support === 'needs-install'">
            <MpAlert tone="info" :title="t('pushSettings.install.title')" :text="t('pushSettings.install.lead')" />
            <MpList variant="plain" :title="t('pushSettings.install.steps')">
              <MpRow :title="t('pushSettings.install.step1')" :sub="t('pushSettings.install.step1sub')" icon="duotone-export" tone="info" />
              <MpRow :title="t('pushSettings.install.step2')" :sub="t('pushSettings.install.step2sub')" icon="duotone-plus-square" tone="info" />
              <MpRow :title="t('pushSettings.install.step3')" :sub="t('pushSettings.install.step3sub')" icon="duotone-device-mobile" tone="info" />
            </MpList>
          </template>

          <template v-else-if="support === 'denied'">
            <MpAlert tone="watch" :title="t('pushSettings.denied.title')" :text="t('pushSettings.denied.text')" />
            <MpCardNote>{{ t(isApple ? 'pushSettings.denied.apple' : 'pushSettings.denied.other', { app: BRAND_NAME }) }}</MpCardNote>
            <div><MpButton variant="ghost" icon="regular-arrow-clockwise" @click="readDevice">{{ t('pushSettings.denied.check') }}</MpButton></div>
          </template>

          <template v-else-if="support === 'unsupported'">
            <MpAlert tone="info" :title="t('pushSettings.unsupported.title')" :text="t('pushSettings.unsupported.text')" />
            <MpCardNote>{{ t('pushSettings.unsupported.works') }}</MpCardNote>
          </template>

          <MpCardNote v-else>{{ t('pushSettings.device.checking') }}</MpCardNote>
        </MpCard>

        <!-- the morning notification: when, and what it says -->
        <MpCard icon="duotone-sun-horizon" tone="recovery" :title="t('pushSettings.morning.title')" title-tag="h2" :state="morning.isPending.value ? 'loading' : undefined">
          <MpToggle
            :model-value="enabled"
            layout="row"
            tone="recovery"
            :label="t('pushSettings.morning.toggle')"
            :hint="enabled ? t('pushSettings.morning.hint', { time: minute }) : t('pushSettings.morning.hintOff')"
            :disabled="morning.isPending.value"
            @update:model-value="toggleMorning"
          />
          <MpField id="push-morning-time" :label="t('pushSettings.morning.time')" :hint="t('pushSettings.morning.timeHint', { zone: p.morning.timezone })">
            <MpInput v-model="minute" type="time" num step="60" :disabled="morning.isPending.value" @change="saveMinute" @blur="saveMinute" />
          </MpField>
          <MpAlert v-if="enabled && devices.length === 0" tone="info" variant="compact" :text="t('pushSettings.morning.noDevice')" />

          <MpList variant="plain" :title="t('pushSettings.morning.says')">
            <MpRow v-if="pv" :title="pv.body" :sub="pv.title" icon="duotone-bell-ringing" tone="recovery" />
            <MpRow v-else :title="t('pushSettings.morning.sayLoading')" icon="duotone-bell-ringing" tone="recovery" :state="preview.isPending.value ? 'loading' : undefined" />
          </MpList>
          <MpAlert v-if="pv?.silent && enabled" tone="info" variant="compact" :text="t(`pushSettings.morning.silent.${pv.silent}`)" />
          <MpCardNote v-if="pv">{{ t(pv.path.startsWith('/checkin') ? 'pushSettings.morning.opens.checkin' : 'pushSettings.morning.opens.inbox') }}</MpCardNote>
          <MpCardNote>{{ t('pushSettings.morning.rules.once') }}</MpCardNote>
          <MpCardNote>{{ t('pushSettings.morning.rules.late', { h: num(p.morning.window_minutes / 60) }) }}</MpCardNote>
          <MpCardNote v-if="p.morning.last_sent_on">{{ t('pushSettings.morning.lastSent', { date: date(p.morning.last_sent_on) }) }}</MpCardNote>
        </MpCard>
      </div>

      <div class="flex flex-col gap-3 lg:gap-4 min-w-0">
        <MpCard icon="duotone-devices" tone="neutral" :title="t('pushSettings.devices.title')" :window="devices.length ? num(devices.length) : undefined" title-tag="h2">
          <div v-if="devices.length" class="flex flex-col gap-2">
            <MpDevice
              v-for="d in devices"
              :key="d.id"
              :name="deviceName(d).name ?? t('pushSettings.devices.unknown')"
              :kind="deviceName(d).kind"
              :sub="deviceSub(d)"
              :current="!!hash && d.endpoint_hash === hash"
              :stale="d.failure_count > 0"
              :badge="t('pushSettings.devices.current')"
            >
              <MpButton
                v-if="!(hash && d.endpoint_hash === hash)"
                variant="ghost"
                size="sm"
                icon="regular-trash"
                :label="t('pushSettings.devices.removeLabel', { name: deviceName(d).name ?? t('pushSettings.devices.unknown') })"
                :loading="remove.isPending.value && remove.variables.value === d.id"
                @click="removeDevice(d)"
              />
            </MpDevice>
          </div>
          <MpCardNote v-else>{{ t('pushSettings.devices.empty') }}</MpCardNote>
          <MpCardNote>{{ t('pushSettings.devices.max', { n: num(p.max_devices) }) }}</MpCardNote>
          <template v-if="devices.length" #footer>
            <div class="flex flex-wrap items-center gap-2 min-w-0">
              <MpButton variant="secondary" icon="regular-paper-plane-tilt" :loading="test.isPending.value" @click="sendTest">
                {{ test.isPending.value ? t('pushSettings.test.sending') : t('pushSettings.test.action') }}
              </MpButton>
            </div>
          </template>
        </MpCard>
      </div>
    </div>
  </MpPage>
</template>
