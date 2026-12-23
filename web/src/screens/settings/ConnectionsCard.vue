<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { pushSupport, usePushQuery, type PushSupport } from '../../api/push'
import { useSourcesQuery } from '../../api/sources'
import { useStravaStatusQuery } from '../../api/strava'
import { MpCard, MpList, MpRow, MpStatus, type Tone } from '../../components/ui'
import { stravaView } from './strava'
import { ago } from './when'

/**
 * Podešavanja: the doorways to each activity source (Strava, and Garmin once the server offers
 * it) and to Obaveštenja, each with its state in a line and one word (the screens behind them
 * say the rest). A source's row reads alike for both: when it last synced or "Nije povezano",
 * and Povezano / Isključeno / Greška. Only one source is connected at a time.
 */
const { t } = useI18n()
type Line = { text: string; sub: string; tone?: Exclude<Tone, 'danger' | 'worse'> }

const strava = useStravaStatusQuery()
const stravaLine = computed<Line | null>(() => {
  const s = strava.data.value
  if (!s) return null
  switch (stravaView(s)) {
    case 'not_configured':
      return { text: t('stravaSettings.status.notConfigured'), sub: t('stravaSettings.card.sub') }
    case 'connect': {
      const broken = s.account?.last_error === 'token_invalid' || s.account?.last_error === 'deauthorized'
      return sourceLine(false, null, broken)
    }
    default:
      return sourceLine(true, s.account?.last_synced_at, !!s.account?.last_error)
  }
})

/** A source's row: connected (when it last synced) or not, and whether something went wrong. */
function sourceLine(connected: boolean, syncedAt: string | null | undefined, failed: boolean): Line {
  const when = ago(syncedAt, t)
  const sub = connected ? (when ? t('settings.source.synced', { when }) : t('settings.source.never')) : t('settings.source.notConnected')
  if (failed) return { text: t('settings.source.error'), sub, tone: 'watch' }
  return connected ? { text: t('settings.source.connected'), sub, tone: 'ok' } : { text: t('settings.source.off'), sub }
}

const sources = useSourcesQuery()
const garminLine = computed<Line | null>(() => {
  const g = sources.data.value?.providers.garmin
  if (!g?.available) return null // the server has Garmin switched off: no row
  if (!g.connected) return sourceLine(false, null, g.account?.last_error === 'key_invalid')
  const line = sourceLine(true, g.account?.last_synced_at, !!g.account?.last_error)
  return g.rate_limit?.state === 'paused' && line.tone === 'ok' ? { ...line, sub: t('settings.source.paused') } : line
})

const push = usePushQuery()
const device = ref<PushSupport | null>(null)
onMounted(async () => (device.value = await pushSupport()))
const pushLine = computed<Line | null>(() => {
  const p = push.data.value
  if (!p) return null
  if (!p.supported) return { text: t('pushSettings.card.notConfigured'), sub: t('pushSettings.card.sub') }
  const sub = p.morning.enabled ? t('pushSettings.card.morningAt', { time: p.morning.time }) : t('pushSettings.card.morningOff')
  return device.value === 'on' ? { text: t('pushSettings.card.on'), sub, tone: 'ok' } : { text: t('pushSettings.card.off'), sub }
})
</script>

<template>
  <MpCard :title="t('settings.connections')" icon="duotone-plugs-connected" tone="accent" title-tag="h2">
    <MpList variant="plain">
      <MpRow :title="t('stravaSettings.title')" :sub="stravaLine?.sub ?? t('stravaSettings.card.sub')" icon="duotone-person-simple-run" tone="run" :to="{ name: 'settings-strava' }">
        <template v-if="stravaLine" #trailing><MpStatus :tone="stravaLine.tone">{{ stravaLine.text }}</MpStatus></template>
      </MpRow>
      <MpRow v-if="garminLine" :title="t('garminSettings.title')" :sub="garminLine.sub" icon="duotone-heartbeat" tone="run" :to="{ name: 'settings-garmin' }">
        <template #trailing><MpStatus :tone="garminLine.tone">{{ garminLine.text }}</MpStatus></template>
      </MpRow>
      <MpRow :title="t('pushSettings.title')" :sub="pushLine?.sub ?? t('pushSettings.card.sub')" icon="duotone-bell-ringing" tone="recovery" :to="{ name: 'settings-notifications' }">
        <template v-if="pushLine" #trailing><MpStatus :tone="pushLine.tone">{{ pushLine.text }}</MpStatus></template>
      </MpRow>
    </MpList>
  </MpCard>
</template>
