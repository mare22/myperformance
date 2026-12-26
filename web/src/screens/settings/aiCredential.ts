import { useQueryClient } from '@tanstack/vue-query'
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { aiKeys, useRunQuery, useSetAiSecretMutation, useTestAiMutation, type AiRun } from '../../api/ai'
import { toApiError } from '../../api/errors'

/**
 * The coach's credential as it is pasted and proved, in Settings -> AI and in the first-run
 * setup: storing the pasted token or key (write-only: it is never shown again) and "Test connection",
 * a tiny real run through the whole path that is followed until it ends. A refusal to store is
 * left in `secretError`, in words; a test that could not start answers its reason.
 */
export function useAiCredential() {
  const { t, te } = useI18n()
  const qc = useQueryClient()
  const setSecret = useSetAiSecretMutation()
  const test = useTestAiMutation()

  const secretError = ref('')
  const testRunId = ref<number | null>(null)
  /** Stores the credential; false when there is none, one is on its way, or the server refused it. */
  async function saveSecret(value: string): Promise<boolean> {
    const secret = value.trim()
    if (!secret || setSecret.isPending.value) return false
    secretError.value = ''
    try {
      await setSecret.mutateAsync(secret)
      testRunId.value = null
      return true
    } catch (error) {
      const e = toApiError(error)
      const code = e.fields.secret?.[0] ?? e.code
      secretError.value = code && te(`aiSettings.errors.${code}`) ? t(`aiSettings.errors.${code}`) : t('aiSettings.errors.invalid')
      return false
    }
  }

  const testRun = useRunQuery(testRunId, 2000)
  // a test is a run like any other: when it ends, this month's usage has it, and the credential
  // is proved or not
  watch(
    () => testRun.data.value?.active,
    (active) => {
      if (active === false) void qc.invalidateQueries({ queryKey: aiKeys.settings() })
    },
  )
  const testState = computed<'idle' | 'running' | 'ok' | 'failed'>(() => {
    if (test.isPending.value) return 'running'
    // the run cannot be read: how it went is not known here, and waiting on would never end
    if (testRunId.value && testRun.isError.value) return 'failed'
    const run = testRun.data.value
    if (!testRunId.value || !run) return testRunId.value ? 'running' : 'idle'
    if (run.active) return 'running'
    return run.status === 'succeeded' ? 'ok' : 'failed'
  })
  /** Starts the test; null when it started, else why it did not, in words. */
  async function runTest(): Promise<string | null> {
    try {
      const run = await test.mutateAsync()
      testRunId.value = run.id
      return null
    } catch (error) {
      const e = toApiError(error)
      return e.code && te(`aiSettings.errors.${e.code}`) ? t(`aiSettings.errors.${e.code}`, { s: e.retryAfter ?? 60 }) : t('common.error')
    }
  }
  /** Forget the test that ran: the credential it proved is gone or about to change. */
  function resetTest(): void {
    testRunId.value = null
  }
  /** Why a run ended badly, in words. */
  function errorText(run: AiRun | undefined): string {
    const k = run?.error?.kind ?? 'internal'
    return te(`processing.reason.${k}`) ? t(`processing.reason.${k}`) : t('processing.reason.internal')
  }

  return { secretError, saving: setSecret.isPending, saveSecret, testRun, testState, runTest, resetTest, errorText }
}
