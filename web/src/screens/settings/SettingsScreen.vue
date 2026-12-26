<script setup lang="ts">
import { useQueryClient } from '@tanstack/vue-query'
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { useRouter } from 'vue-router'
import * as api from '../../api/auth'
import { useAiSettingsQuery } from '../../api/ai'
import { useAboutQuery, useTrainingProfileQuery } from '../../api/profile'
import { toApiError } from '../../api/errors'
import {
  MpAlert,
  MpButton,
  MpCard,
  MpCardGrid,
  MpCheck,
  MpCheckList,
  MpField,
  MpInput,
  MpInputGroup,
  MpList,
  MpLink,
  MpPage,
  MpRow,
  MpSearch,
  MpSheet,
  MpStatus,
  type SearchItem,
} from '../../components/ui'
import { LOCALES, type Locale } from '../../i18n'
import { PageTopbar } from '../../layouts/templates'
import { useAuthStore } from '../../stores/auth'
import { splitAbout } from '../../lib/about'
import { hr, kg, pace } from '../../lib/format'
import { deviceZone, sameZone, searchZones, zoneArea, zoneCity, zoneClock, zoneList, zoneOffset } from '../../lib/timezone'
import { describeCommonError } from '../auth/describeError'
import ConnectionsCard from './ConnectionsCard.vue'

/** Settings: who you are and two-factor (on or off, the user's choice), the language and the time zone (saved to the account), About me, Profile and zones and the AI (doorways to their screens), password, sign out. */
const { t, locale: uiLocale } = useI18n()
const qc = useQueryClient()
const ai = useAiSettingsQuery()
const aiStatus = computed(() => {
  const s = ai.data.value
  if (!s) return null
  if (s.ready) return { tone: 'ok' as const, text: t('aiSettings.status.on'), sub: t(`aiSettings.provider.${s.provider}.title`) + (s.secret.hint ? ` · •••• ${s.secret.hint}` : '') }
  if (s.provider === 'disabled') return { tone: 'info' as const, text: t('aiSettings.status.off'), sub: t('aiSettings.card.offSub') }
  return { tone: 'watch' as const, text: t('aiSettings.status.noKey'), sub: t(`aiSettings.provider.${s.provider}.title`) }
})
// About me: how much the coach has to read, as the doorway's title
const about = useAboutQuery()
const aboutSummary = computed(() => {
  const a = about.data.value
  if (!a) return t('aboutSettings.card.loading')
  const n = splitAbout(a.text).length
  return n ? t('aboutSettings.card.sections', { n }, n) : t('aboutSettings.card.empty')
})
// Profile and zones: what is on file in a few numbers, and whether both zone sets exist
const profile = useTrainingProfileQuery()
const profileSummary = computed(() => {
  const p = profile.data.value
  if (!p) return null
  const a = p.anchors
  const parts = [
    a.weight_kg !== null ? t('profileSettings.card.weight', { kg: kg(a.weight_kg) }) : null,
    a.lthr !== null ? t('profileSettings.card.threshold', { bpm: hr(a.lthr) }) : a.max_hr !== null ? t('profileSettings.card.max', { bpm: hr(a.max_hr) }) : null,
    a.threshold_pace_s_per_km !== null ? t('profileSettings.card.pace', { pace: pace(a.threshold_pace_s_per_km) }) : null,
  ].filter(Boolean)
  const sets = [p.zones.hr.zones.length > 0, p.zones.pace.zones.length > 0].filter(Boolean).length
  return {
    title: parts.length ? parts.join(' · ') : t('profileSettings.card.empty'),
    tone: sets === 2 ? ('ok' as const) : ('info' as const),
    zones: t(sets === 2 ? 'profileSettings.card.zonesAll' : sets === 1 ? 'profileSettings.card.zonesSome' : 'profileSettings.card.zonesNone'),
  }
})
const auth = useAuthStore()
const router = useRouter()

const user = computed(() => auth.user)

// Language (the radio shows `selected`; a failed save puts it back)
const selected = ref<Locale | null>(user.value?.locale ?? null)
watch(
  () => user.value?.locale,
  (locale) => (selected.value = locale ?? null),
)
const savingLocale = ref(false)
const localeMessage = ref('')
const localeError = ref('')

async function setLocale(value: unknown): Promise<void> {
  const locale = value as Locale
  if (!user.value || locale === user.value.locale || savingLocale.value) return
  selected.value = locale
  savingLocale.value = true
  localeMessage.value = ''
  localeError.value = ''
  try {
    await auth.updateProfile({ locale })
    localeMessage.value = t('settings.languageSaved')
  } catch (e) {
    selected.value = user.value?.locale ?? null
    localeError.value = describeCommonError(toApiError(e), t)
  } finally {
    savingLocale.value = false
  }
}

// Time zone: the account's days are counted in it. A change applies from now on (the server
// reads "today" from it on every request and rebuilds the load curve up to the new today); the
// days already recorded are calendar days and stay where they are, which the sheet says.
const zones = computed(() => zoneList([user.value?.timezone, deviceZone()]))
const zoneOpen = ref(false)
const zoneQuery = ref('')
const zonePicked = ref('')
const savingZone = ref(false)
const zoneMessage = ref('')
const zoneError = ref('')
// the offset and the clock are read when the card or the sheet is drawn, not kept ticking
const zoneNow = ref(new Date())
const numberLocale = computed(() => (uiLocale.value === 'sr' ? 'sr-Latn-RS' : 'en-GB'))

function zoneWhen(zone: string): string {
  const offset = zoneOffset(zone, zoneNow.value, numberLocale.value)
  const time = zoneClock(zone, zoneNow.value, numberLocale.value)
  return offset && time ? t('settings.timezone.when', { offset, time }) : offset
}

// this device somewhere else than the account: offered, never applied by itself
const device = computed(() => {
  const zone = deviceZone()
  return zone && user.value && !sameZone(zone, user.value.timezone) ? zone : null
})

interface ZoneItem extends SearchItem {
  id: string
}
const zoneItems = computed<ZoneItem[]>(() =>
  searchZones(zones.value, zoneQuery.value).map((zone) => ({
    id: zone,
    name: zoneCity(zone),
    meta: [zoneArea(zone), zoneOffset(zone, zoneNow.value, numberLocale.value)].filter(Boolean).join(' · '),
  })),
)

function openZone(): void {
  if (!user.value) return
  zoneNow.value = new Date()
  zonePicked.value = user.value.timezone
  zoneQuery.value = ''
  zoneError.value = ''
  zoneMessage.value = ''
  zoneOpen.value = true
}

function pickZone(item: ZoneItem): void {
  zonePicked.value = item.id
  zoneQuery.value = ''
  zoneError.value = ''
}

async function saveZone(zone: string): Promise<void> {
  if (!user.value || savingZone.value || zone === user.value.timezone) return
  savingZone.value = true
  zoneError.value = ''
  zoneMessage.value = ''
  try {
    await auth.updateProfile({ timezone: zone })
    zoneOpen.value = false
    zoneNow.value = new Date()
    zoneMessage.value = t('settings.timezone.saved')
    // every screen's "today" came from the old zone
    void qc.invalidateQueries()
  } catch (e) {
    const apiError = toApiError(e)
    zoneError.value = apiError.fields.timezone ? t('settings.timezone.unknown') : describeCommonError(apiError, t)
  } finally {
    savingZone.value = false
  }
}

// Two-factor: on or off is the user's choice. Turning it on is the setup screen; turning it off
// asks for the password and a code from the authenticator (or a recovery code) right here.
const disableOpen = ref(false)
const disablePassword = ref('')
const disableCode = ref('')
const disableRecovery = ref('')
const disableMode = ref<'code' | 'recovery'>('code')
const disabling = ref(false)
const disableError = ref('')
const disableInvalid = ref<'password' | 'code' | null>(null)
const twoFactorMessage = ref('')

const disableReady = computed(
  () => disablePassword.value !== '' && (disableMode.value === 'code' ? disableCode.value.replace(/\D/g, '').length === 6 : disableRecovery.value.trim() !== ''),
)

function openDisable(): void {
  disablePassword.value = ''
  disableCode.value = ''
  disableRecovery.value = ''
  disableMode.value = 'code'
  disableError.value = ''
  disableInvalid.value = null
  twoFactorMessage.value = ''
  disableOpen.value = true
}

function switchDisableMode(): void {
  disableMode.value = disableMode.value === 'code' ? 'recovery' : 'code'
  disableError.value = ''
  disableInvalid.value = null
}

async function disableTwoFactor(): Promise<void> {
  if (disabling.value || !disableReady.value) return
  disabling.value = true
  disableError.value = ''
  disableInvalid.value = null
  try {
    await api.disableTwoFactor(
      disableMode.value === 'code'
        ? { password: disablePassword.value, code: disableCode.value.replace(/\D/g, '') }
        : { password: disablePassword.value, recovery_code: disableRecovery.value.trim() },
    )
    auth.markTwoFactorDisabled()
    disableOpen.value = false
    twoFactorMessage.value = t('settings.twoFactorOffDone')
  } catch (e) {
    const apiError = toApiError(e)
    if (apiError.fields.password) {
      disableInvalid.value = 'password'
      disableError.value = t('settings.disableTwoFactor.wrongPassword')
    } else if (apiError.fields.code || apiError.fields.recovery_code) {
      disableInvalid.value = 'code'
      disableError.value = t(apiError.fields.code ? 'settings.disableTwoFactor.wrongCode' : 'settings.disableTwoFactor.wrongRecovery')
      disableCode.value = ''
    } else {
      disableError.value = describeCommonError(apiError, t)
    }
  } finally {
    disabling.value = false
  }
}

// Password
const currentPassword = ref('')
const newPassword = ref('')
const newPasswordAgain = ref('')
const savingPassword = ref(false)
const passwordMessage = ref('')
const passwordError = ref('')
const invalidField = ref<'current' | 'new' | null>(null)

const passwordReady = computed(
  () => currentPassword.value !== '' && newPassword.value !== '' && newPasswordAgain.value !== '',
)

async function changePassword(): Promise<void> {
  if (savingPassword.value || !passwordReady.value) return
  passwordMessage.value = ''
  passwordError.value = ''
  invalidField.value = null

  if (newPassword.value !== newPasswordAgain.value) {
    invalidField.value = 'new'
    passwordError.value = t('settings.password.mismatch')
    return
  }
  if (newPassword.value === currentPassword.value) {
    invalidField.value = 'new'
    passwordError.value = t('settings.password.same')
    return
  }

  savingPassword.value = true
  try {
    await api.updatePassword({
      current_password: currentPassword.value,
      password: newPassword.value,
      password_confirmation: newPasswordAgain.value,
    })
    currentPassword.value = ''
    newPassword.value = ''
    newPasswordAgain.value = ''
    passwordMessage.value = t('settings.password.saved')
  } catch (e) {
    const apiError = toApiError(e)
    if (apiError.fields.current_password) {
      invalidField.value = 'current'
      passwordError.value = t('settings.password.wrongCurrent')
    } else if (apiError.fields.password) {
      invalidField.value = 'new'
      passwordError.value = t('settings.password.invalid')
    } else {
      passwordError.value = describeCommonError(apiError, t)
    }
  } finally {
    savingPassword.value = false
  }
}

// Session
const loggingOut = ref(false)

async function logout(): Promise<void> {
  loggingOut.value = true
  try {
    await auth.logout()
  } catch {
    // signed out locally anyway; the server session ends on its own
  } finally {
    loggingOut.value = false
  }
  await router.replace({ name: 'login' })
}
</script>

<template>
  <PageTopbar :title="t('settings.title')" />
  <MpPage v-if="user">
    <MpCardGrid min="360">
      <MpCard :title="t('settings.account')" icon="duotone-user-circle" tone="accent" title-tag="h2">
        <MpList variant="plain">
          <MpRow :title="user.name" :sub="t('settings.name')" />
          <MpRow :title="user.email" :sub="t('settings.email')" />
          <MpRow :title="t('settings.twoFactor')" :sub="t(user.two_factor_enabled ? 'settings.twoFactorOnSub' : 'settings.twoFactorOffSub')">
            <template #trailing>
              <MpStatus :tone="user.two_factor_enabled ? 'ok' : 'info'">{{ t(user.two_factor_enabled ? 'settings.twoFactorOn' : 'settings.twoFactorOff') }}</MpStatus>
            </template>
          </MpRow>
        </MpList>
        <MpAlert v-if="twoFactorMessage" tone="ok" variant="compact" :text="twoFactorMessage" />
        <div>
          <MpButton v-if="user.two_factor_enabled" icon="regular-lock-simple" @click="openDisable">{{ t('settings.twoFactorTurnOff') }}</MpButton>
          <MpButton v-else variant="secondary" icon="regular-lock-simple" :to="{ name: 'setup-2fa', query: { redirect: '/settings' } }">{{ t('settings.twoFactorTurnOn') }}</MpButton>
        </div>
      </MpCard>

      <MpCard :title="t('settings.languageAndZone')" icon="duotone-chat-circle-text" tone="info" title-tag="h2" :state="savingLocale || savingZone ? 'loading' : undefined">
        <MpCheckList role="radiogroup" :aria-label="t('settings.language')">
          <MpCheck
            v-for="code in LOCALES"
            :key="code"
            type="radio"
            name="locale"
            :value="code"
            :model-value="selected"
            :label="t(`locale.${code}`)"
            :lang="code === 'sr' ? 'sr-Latn' : 'en'"
            layout="row"
            :disabled="savingLocale"
            @update:model-value="setLocale"
          />
        </MpCheckList>
        <MpAlert v-if="localeMessage" tone="ok" variant="compact" :text="localeMessage" />
        <MpAlert v-if="localeError" tone="watch" variant="compact" :text="localeError" />
        <MpList variant="plain">
          <MpRow :title="user.timezone" :sub="zoneWhen(user.timezone)" icon="duotone-clock" tone="info">
            <template #trailing>
              <MpButton size="sm" :disabled="savingZone" @click="openZone">{{ t('settings.timezone.change') }}</MpButton>
            </template>
          </MpRow>
        </MpList>
        <MpAlert v-if="device" tone="info" variant="compact" :text="t('settings.timezone.device', { zone: device })">
          <template #actions>
            <MpButton size="sm" variant="soft" :loading="savingZone" :disabled="savingZone" @click="saveZone(device)">{{ t('settings.timezone.useDevice') }}</MpButton>
          </template>
        </MpAlert>
        <MpAlert v-if="zoneMessage" tone="ok" variant="compact" :text="zoneMessage" />
        <MpAlert v-if="zoneError && !zoneOpen" tone="watch" variant="compact" :text="zoneError" />
      </MpCard>

      <!-- the activity source and Notifications, each a doorway with its state -->
      <ConnectionsCard />

      <MpCard :title="t('aboutSettings.title')" icon="duotone-brain" tone="coach" title-tag="h2">
        <MpList variant="plain">
          <MpRow :title="aboutSummary" :sub="t('aboutSettings.card.sub')" :to="{ name: 'settings-about' }" />
        </MpList>
      </MpCard>

      <MpCard :title="t('profileSettings.title')" icon="duotone-heartbeat" tone="hr" title-tag="h2">
        <MpList variant="plain">
          <MpRow :title="profileSummary?.title ?? t('profileSettings.card.loading')" :sub="t('profileSettings.card.sub')" :to="{ name: 'settings-profile' }">
            <template v-if="profileSummary" #trailing><MpStatus :tone="profileSummary.tone">{{ profileSummary.zones }}</MpStatus></template>
          </MpRow>
        </MpList>
      </MpCard>

      <MpCard :title="t('aiSettings.card.title')" icon="duotone-chat-circle-dots" tone="coach" title-tag="h2">
        <MpList variant="plain">
          <MpRow :title="aiStatus?.sub ?? t('aiSettings.card.loading')" :sub="t('aiSettings.card.sub')" :to="{ name: 'settings-ai' }">
            <template v-if="aiStatus" #trailing><MpStatus :tone="aiStatus.tone">{{ aiStatus.text }}</MpStatus></template>
          </MpRow>
        </MpList>
      </MpCard>

      <MpCard :title="t('settings.password.title')" icon="duotone-key" tone="watch" title-tag="h2">
        <form class="flex flex-col gap-4" novalidate @submit.prevent="changePassword">
          <!-- lets password managers file the new password under the right account -->
          <input class="sr-only" type="email" autocomplete="username" :value="user.email" readonly tabindex="-1" aria-hidden="true" />
          <MpField id="settings-current" :label="t('settings.password.current')" :error="invalidField === 'current' ? passwordError : undefined">
            <MpInputGroup icon="regular-lock-simple">
              <MpInput v-model="currentPassword" type="password" autocomplete="current-password" required />
            </MpInputGroup>
          </MpField>
          <MpField id="settings-new" :label="t('settings.password.new')" :hint="t('settings.password.hint')">
            <MpInputGroup icon="regular-lock-simple">
              <MpInput v-model="newPassword" type="password" autocomplete="new-password" required :invalid="invalidField === 'new'" aria-describedby="settings-new-again-error" />
            </MpInputGroup>
          </MpField>
          <MpField id="settings-new-again" :label="t('settings.password.confirm')" :error="invalidField === 'new' ? passwordError : undefined">
            <MpInputGroup icon="regular-lock-simple">
              <MpInput v-model="newPasswordAgain" type="password" autocomplete="new-password" required />
            </MpInputGroup>
          </MpField>
          <MpAlert v-if="passwordError && !invalidField" tone="watch" variant="compact" :text="passwordError" />
          <MpAlert v-if="passwordMessage" tone="ok" variant="compact" :text="passwordMessage" />
          <div>
            <MpButton type="submit" variant="primary" :loading="savingPassword" :disabled="savingPassword || !passwordReady">
              {{ savingPassword ? t('settings.password.submitting') : t('settings.password.submit') }}
            </MpButton>
          </div>
        </form>
      </MpCard>

      <MpCard :title="t('settings.session')" icon="duotone-devices" tone="neutral" title-tag="h2">
        <div>
          <MpButton icon="regular-sign-out" :loading="loggingOut" :disabled="loggingOut" @click="logout">
            {{ loggingOut ? t('settings.loggingOut') : t('settings.logout') }}
          </MpButton>
        </div>
      </MpCard>
    </MpCardGrid>

    <!-- the time zone: type a city, pick, save; what a change does is said before it is made -->
    <MpSheet v-model:open="zoneOpen" :title="t('settings.timezone.title')" icon="duotone-clock" tone="info" size="full" footer-align="end">
      <div class="flex flex-col gap-4">
        <MpField id="settings-zone" :label="t('settings.timezone.search')" :hint="t('settings.timezone.searchHint')">
          <MpSearch v-model="zoneQuery" :items="zoneItems" :placeholder="t('settings.timezone.placeholder')" :empty-text="t('settings.timezone.none')" @select="pickZone" />
        </MpField>
        <MpList variant="plain">
          <MpRow
            :title="zonePicked"
            :sub="`${t(zonePicked === user.timezone ? 'settings.timezone.current' : 'settings.timezone.picked')} · ${zoneWhen(zonePicked)}`"
            icon="duotone-clock"
            tone="info"
          />
        </MpList>
        <p>{{ t('settings.timezone.lead') }}</p>
        <MpAlert tone="info" variant="compact" :text="t('settings.timezone.effect')" />
        <MpAlert v-if="zoneError" tone="watch" variant="compact" :text="zoneError" />
      </div>
      <template #footer>
        <MpButton :disabled="savingZone" @click="zoneOpen = false">{{ t('settings.timezone.cancel') }}</MpButton>
        <MpButton variant="primary" :loading="savingZone" :disabled="savingZone || zonePicked === user.timezone" @click="saveZone(zonePicked)">
          {{ savingZone ? t('settings.timezone.saving') : t('settings.timezone.save') }}
        </MpButton>
      </template>
    </MpSheet>

    <!-- turning two-factor off: the password and a code, every time -->
    <MpSheet v-model:open="disableOpen" :title="t('settings.disableTwoFactor.title')" icon="duotone-shield-check" tone="watch" footer-align="end">
      <form id="disable-2fa" class="flex flex-col gap-4" novalidate @submit.prevent="disableTwoFactor">
        <p>{{ t('settings.disableTwoFactor.lead') }}</p>
        <!-- lets password managers offer the right account -->
        <input class="sr-only" type="email" autocomplete="username" :value="user.email" readonly tabindex="-1" aria-hidden="true" />
        <MpField id="disable-2fa-password" :label="t('settings.disableTwoFactor.password')" :error="disableInvalid === 'password' ? disableError : undefined">
          <MpInputGroup icon="regular-lock-simple">
            <MpInput v-model="disablePassword" type="password" autocomplete="current-password" required />
          </MpInputGroup>
        </MpField>
        <MpField v-if="disableMode === 'code'" id="disable-2fa-code" :label="t('settings.disableTwoFactor.code')" :error="disableInvalid === 'code' ? disableError : undefined">
          <MpInput v-model="disableCode" num inputmode="numeric" autocomplete="one-time-code" maxlength="7" required />
        </MpField>
        <MpField v-else id="disable-2fa-recovery" :label="t('settings.disableTwoFactor.recovery')" :error="disableInvalid === 'code' ? disableError : undefined">
          <MpInput v-model="disableRecovery" mono autocomplete="off" autocapitalize="off" spellcheck="false" required />
        </MpField>
        <div>
          <MpLink @click="switchDisableMode">{{ t(disableMode === 'code' ? 'settings.disableTwoFactor.useRecovery' : 'settings.disableTwoFactor.useCode') }}</MpLink>
        </div>
        <MpAlert v-if="disableError && !disableInvalid" tone="watch" variant="compact" :text="disableError" />
      </form>
      <template #footer>
        <MpButton :disabled="disabling" @click="disableOpen = false">{{ t('settings.disableTwoFactor.cancel') }}</MpButton>
        <MpButton type="submit" form="disable-2fa" variant="danger" :loading="disabling" :disabled="disabling || !disableReady">
          {{ disabling ? t('settings.disableTwoFactor.submitting') : t('settings.disableTwoFactor.submit') }}
        </MpButton>
      </template>
    </MpSheet>
  </MpPage>
</template>
