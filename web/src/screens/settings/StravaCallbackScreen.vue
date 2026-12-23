<script setup lang="ts">
import { onMounted, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { useRoute, useRouter } from 'vue-router'
import { toApiError } from '../../api/errors'
import { stravaCallbackQuery, useCompleteStravaConnect, useStartStravaConnect } from '../../api/strava'
import { MpButton, MpCard, MpEmpty, MpLoading, MpPage } from '../../components/ui'
import { PageTopbar } from '../../layouts/templates'
import { toast } from '../../lib/toast'
import { postedStates as posted, stravaError } from './strava'

/**
 * `/settings/strava/callback?code=&state=&scope=` (or `?error=access_denied&state=`): where
 * Strava sends the browser back after the athlete decides. Posts the
 * query exactly once - the server consumes the state either way, so a second post could only be a
 * `state_mismatch` - then leaves for Podešavanja -> Strava with the code gone from the address bar.
 * A refusal stays here, in words, with "Pokušaj ponovo" (a new connect) and the way back.
 */
const { t, te } = useI18n()
const route = useRoute()
const router = useRouter()
const complete = useCompleteStravaConnect()
const start = useStartStravaConnect()
const failure = ref<string | null>(null)
/** a refusal another try cannot fix (no Strava application, an athlete linked elsewhere) */
const final = ref(false)
const FINAL = ['not_configured', 'strava_account_in_use']

onMounted(async () => {
  const callback = stravaCallbackQuery(route.query)
  if (!callback) {
    failure.value = t('stravaSettings.callback.missing')
    return
  }
  if (posted.has(callback.state)) return
  posted.add(callback.state)
  try {
    await complete.mutateAsync(callback)
    toast({ title: t('stravaSettings.callback.done'), text: t('stravaSettings.callback.doneText'), tone: 'ok' })
    await router.replace({ name: 'settings-strava' })
  } catch (error) {
    failure.value = stravaError(error, t, te)
    final.value = FINAL.includes(toApiError(error).code ?? '')
    // the code is spent: drop it from the address bar so a reload does not post it again
    await router.replace({ name: 'settings-strava-callback', query: {} })
  }
})

async function again(): Promise<void> {
  try {
    window.location.assign(await start.mutateAsync())
  } catch (error) {
    failure.value = stravaError(error, t, te)
  }
}
</script>

<template>
  <PageTopbar :title="t('stravaSettings.callback.title')" :back="{ name: 'settings-strava' }" />
  <MpPage>
    <MpCard v-if="!failure" variant="tone" tone="accent" icon="duotone-plugs-connected" :title="t('stravaSettings.callback.title')" title-tag="h2">
      <MpLoading :text="t('stravaSettings.callback.working')" />
    </MpCard>
    <MpEmpty v-else variant="card" tone="info" icon="duotone-plugs" :title="t('stravaSettings.callback.failed')" :text="failure">
      <template #actions>
        <MpButton v-if="!final" variant="primary" icon="regular-plugs-connected" :loading="start.isPending.value" @click="again">{{ t('stravaSettings.callback.retry') }}</MpButton>
        <MpButton :variant="final ? 'secondary' : 'ghost'" :to="{ name: 'settings-strava' }">{{ t('stravaSettings.callback.back') }}</MpButton>
      </template>
    </MpEmpty>
  </MpPage>
</template>
