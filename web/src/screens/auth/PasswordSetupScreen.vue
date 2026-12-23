<script setup lang="ts">
import { computed, ref } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import * as api from '../../api/auth'
import { toApiError } from '../../api/errors'
import { MpAuth, MpAuthCard, MpAuthForm, MpButton, MpField, MpInput, MpInputGroup, MpLink } from '../../components/ui'
import { safeRedirect } from '../../router/guards'
import { useAuthStore } from '../../stores/auth'
import { describeCommonError } from './describeError'
import { useAuthScreen } from './useAuthScreen'

/**
 * The last step of signing in with a temporary password (mp:user-reset-password): it
 * is replaced by one only the user knows. Until then the API answers 403
 * "password_change_required" to everything else.
 */
const { t, locales, locale, legal } = useAuthScreen()
const auth = useAuthStore()
const route = useRoute()
const router = useRouter()

const currentPassword = ref('')
const newPassword = ref('')
const newPasswordAgain = ref('')
const busy = ref(false)
const error = ref('')
const invalidField = ref<'current' | 'new' | null>(null)

const ready = computed(
  () => currentPassword.value !== '' && newPassword.value !== '' && newPasswordAgain.value !== '',
)

async function submit(): Promise<void> {
  if (busy.value || !ready.value) return
  error.value = ''
  invalidField.value = null

  if (newPassword.value !== newPasswordAgain.value) {
    invalidField.value = 'new'
    error.value = t('settings.password.mismatch')
    return
  }
  if (newPassword.value === currentPassword.value) {
    invalidField.value = 'new'
    error.value = t('settings.password.same')
    return
  }

  busy.value = true
  try {
    await api.updatePassword({
      current_password: currentPassword.value,
      password: newPassword.value,
      password_confirmation: newPasswordAgain.value,
    })
  } catch (e) {
    const apiError = toApiError(e)
    if (apiError.fields.current_password) {
      invalidField.value = 'current'
      error.value = t('auth.newPassword.wrongCurrent')
    } else if (apiError.fields.password) {
      invalidField.value = 'new'
      error.value = t('settings.password.invalid')
    } else {
      error.value = describeCommonError(apiError, t)
    }
    return
  } finally {
    busy.value = false
  }

  currentPassword.value = ''
  newPassword.value = ''
  newPasswordAgain.value = ''
  auth.markPasswordChanged()
  await router.replace(safeRedirect(route.query.redirect))
}

async function logout(): Promise<void> {
  await auth.logout().catch(() => undefined)
  await router.replace({ name: 'login' })
}
</script>

<template>
  <MpAuth compact :legal="legal()" :locales="locales" :locale="locale.current" @update:locale="locale.set">
    <MpAuthCard :title="t('auth.newPassword.title')" :lead="t('auth.newPassword.lead')" :error="error" title-id="new-password-title" error-id="new-password-error">
      <MpAuthForm @submit="submit">
        <!-- lets password managers file the new password under the right account -->
        <input class="sr-only" type="email" autocomplete="username" :value="auth.user?.email ?? ''" readonly tabindex="-1" aria-hidden="true" />
        <MpField id="new-password-current" :label="t('auth.newPassword.current')">
          <MpInputGroup icon="regular-lock-simple">
            <MpInput v-model="currentPassword" type="password" autocomplete="current-password" required :invalid="invalidField === 'current'" aria-describedby="new-password-error" />
          </MpInputGroup>
        </MpField>
        <MpField id="new-password-new" :label="t('settings.password.new')" :hint="t('settings.password.hint')">
          <MpInputGroup icon="regular-lock-simple">
            <MpInput v-model="newPassword" type="password" autocomplete="new-password" required :invalid="invalidField === 'new'" />
          </MpInputGroup>
        </MpField>
        <MpField id="new-password-again" :label="t('settings.password.confirm')">
          <MpInputGroup icon="regular-lock-simple">
            <MpInput v-model="newPasswordAgain" type="password" autocomplete="new-password" required :invalid="invalidField === 'new'" aria-describedby="new-password-error" />
          </MpInputGroup>
        </MpField>
        <MpButton type="submit" variant="primary" size="lg" :loading="busy" :disabled="busy || !ready">
          {{ busy ? t('settings.password.submitting') : t('auth.newPassword.submit') }}
        </MpButton>
      </MpAuthForm>
      <template #foot><MpLink variant="muted" @click="logout">{{ t('auth.newPassword.logout') }}</MpLink></template>
    </MpAuthCard>
  </MpAuth>
</template>
