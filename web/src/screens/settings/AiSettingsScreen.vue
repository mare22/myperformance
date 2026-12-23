<script setup lang="ts">
import { useQueryClient } from '@tanstack/vue-query'
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import {
  aiKeys,
  useAiSettingsQuery,
  useForgetAiSecretMutation,
  useRunQuery,
  useSetAiSecretMutation,
  useTestAiMutation,
  useUpdateAiSettingsMutation,
  type AiEffort,
  type AiModel,
  type AiProvider,
  type AiRun,
} from '../../api/ai'
import { toApiError } from '../../api/errors'
import {
  MpAlert,
  MpButton,
  MpCard,
  MpCardGrid,
  MpCardNote,
  MpEmpty,
  MpField,
  MpInput,
  MpInputGroup,
  MpKpi,
  MpKpiGrid,
  MpList,
  MpOption,
  MpPage,
  MpProgress,
  MpRow,
  MpSkeleton,
  MpStatus,
} from '../../components/ui'
import { PageTopbar } from '../../layouts/templates'
import { useMedia } from '../training/useMedia'
import { date, num, parseDecimal } from '../../lib/format'
import { toast } from '../../lib/toast'

/**
 * Podešavanja -> AI (`/settings/ai`; GET/PUT /api/v1/ai/settings):
 *  - whose Claude account runs the coach: a Claude subscription (a token the athlete makes with
 *    `claude setup-token` on their own computer), an Anthropic API key, or off - with the honest
 *    note that everyone uses their own (a friend never runs on someone else's);
 *  - the credential is write-only: pasted once, never shown again, only its last four characters;
 *    "Test veze" is a tiny real run through the whole path;
 *  - model (Sonnet by default, Opus, Haiku) and effort (niska / srednja / visoka), one line each on
 *    what changes; a monthly budget for an API key;
 *  - this month's runs, tokens and cost, with the caveat that a subscription is not billed here.
 * Every save sends only the field that changed.
 */
const { t, te } = useI18n()
/** three usage tiles side by side only where the half-width card has room for them */
const wide = useMedia('(min-width: 1280px)')
const query = useAiSettingsQuery()
const s = computed(() => query.data.value)
const update = useUpdateAiSettingsMutation()
const setSecret = useSetAiSecretMutation()
const forget = useForgetAiSecretMutation()
const test = useTestAiMutation()

function failed(error: unknown): void {
  const e = toApiError(error)
  const code = Object.values(e.fields)[0]?.[0] ?? e.code
  toast({ title: t('aiSettings.saveFailed'), text: code && te(`aiSettings.errors.${code}`) ? t(`aiSettings.errors.${code}`) : t('common.error'), tone: 'watch' })
}

// ------------------------------------------------------------------ provider
const PROVIDERS: AiProvider[] = ['subscription', 'api_key', 'disabled']
const provider = ref<AiProvider | null>(null)
watch(
  () => s.value?.provider,
  (p) => (provider.value = p ?? null),
  { immediate: true },
)
const pendingProvider = ref<AiProvider | null>(null)
async function chooseProvider(value: string | number | null | undefined): Promise<void> {
  const next = value as AiProvider
  if (!s.value) return
  if (next === s.value.provider) {
    keepProvider()
    return
  }
  // a stored credential belongs to its provider: switching away forgets it, so ask first
  if (s.value.secret.set) {
    pendingProvider.value = next
    provider.value = next
    return
  }
  await saveProvider(next)
}
async function saveProvider(next: AiProvider): Promise<void> {
  try {
    await update.mutateAsync({ provider: next })
    toast({ title: t(`aiSettings.provider.saved.${next}`), tone: 'ok' })
  } catch (error) {
    provider.value = s.value?.provider ?? null
    failed(error)
  } finally {
    pendingProvider.value = null
  }
}
function keepProvider(): void {
  pendingProvider.value = null
  provider.value = s.value?.provider ?? null
}
const providerIcon = { subscription: 'duotone-chat-circle-dots', api_key: 'duotone-key', disabled: 'duotone-plugs-connected' } as const

// ------------------------------------------------------------------ the credential
const secretText = ref('')
const replacing = ref(false)
const secretError = ref('')
const kind = computed<'subscription' | 'api_key' | null>(() => (s.value?.provider === 'subscription' || s.value?.provider === 'api_key' ? s.value.provider : null))
const askSecret = computed(() => !!kind.value && (!s.value?.secret.set || replacing.value))
async function saveSecret(): Promise<void> {
  const value = secretText.value.trim()
  if (!value || setSecret.isPending.value) return
  secretError.value = ''
  try {
    await setSecret.mutateAsync(value)
    secretText.value = ''
    replacing.value = false
    testRunId.value = null
    toast({ title: t('aiSettings.secret.saved'), tone: 'ok' })
  } catch (error) {
    const e = toApiError(error)
    const code = e.fields.secret?.[0] ?? e.code
    secretError.value = code && te(`aiSettings.errors.${code}`) ? t(`aiSettings.errors.${code}`) : t('aiSettings.errors.invalid')
  }
}
async function forgetSecret(): Promise<void> {
  try {
    await forget.mutateAsync()
    testRunId.value = null
    toast({ title: t('aiSettings.secret.forgotten'), tone: 'info' })
  } catch (error) {
    failed(error)
  }
}
const hint = computed(() => (s.value?.secret.hint ? `•••• ${s.value.secret.hint}` : '••••'))

// ------------------------------------------------------------------ Test veze
const testRunId = ref<number | null>(null)
const testRun = useRunQuery(testRunId, 2000)
const qc = useQueryClient()
// a test is a run like any other: when it ends, this month's usage has it
watch(
  () => testRun.data.value?.active,
  (active, was) => {
    if (was && active === false) void qc.invalidateQueries({ queryKey: aiKeys.settings() })
  },
)
const testState = computed<'idle' | 'running' | 'ok' | 'failed'>(() => {
  if (test.isPending.value) return 'running'
  const run = testRun.data.value
  if (!testRunId.value || !run) return testRunId.value ? 'running' : 'idle'
  if (run.active) return 'running'
  return run.status === 'succeeded' ? 'ok' : 'failed'
})
async function runTest(): Promise<void> {
  try {
    const run = await test.mutateAsync()
    testRunId.value = run.id
  } catch (error) {
    const e = toApiError(error)
    toast({ title: t('aiSettings.test.notStarted'), text: e.code && te(`aiSettings.errors.${e.code}`) ? t(`aiSettings.errors.${e.code}`, { s: e.retryAfter ?? 60 }) : t('common.error'), tone: 'watch' })
  }
}
function errorText(run: AiRun | undefined): string {
  const k = run?.error?.kind ?? 'internal'
  return te(`obradi.reason.${k}`) ? t(`obradi.reason.${k}`) : t('obradi.reason.internal')
}

// ------------------------------------------------------------------ model and effort
const MODELS: AiModel[] = ['sonnet', 'opus', 'haiku']
const EFFORTS: AiEffort[] = ['low', 'medium', 'high']
const model = ref<AiModel | null>(null)
const effort = ref<AiEffort | null>(null)
watch(
  () => [s.value?.model, s.value?.effort] as const,
  ([m, e]) => {
    model.value = m ?? null
    effort.value = e ?? null
  },
  { immediate: true },
)
const modelIds = computed(() => Object.fromEntries((s.value?.options.models ?? []).map((m) => [m.alias, m.model_id])) as Record<string, string>)
async function choose(field: 'model' | 'effort', value: string | number | null | undefined): Promise<void> {
  if (!s.value || value === s.value[field]) return
  try {
    await update.mutateAsync(field === 'model' ? { model: value as AiModel } : { effort: value as AiEffort })
  } catch (error) {
    model.value = s.value.model
    effort.value = s.value.effort
    failed(error)
  }
}

// ------------------------------------------------------------------ budget (API key)
const budgetText = ref('')
watch(
  () => s.value?.monthly_budget_usd,
  (b) => (budgetText.value = b === null || b === undefined ? '' : num(b, b % 1 === 0 ? 0 : 2)),
  { immediate: true },
)
const budgetValue = computed(() => (budgetText.value.trim() === '' ? null : parseDecimal(budgetText.value)))
const budgetInvalid = computed(() => budgetText.value.trim() !== '' && (budgetValue.value === null || budgetValue.value < 0 || budgetValue.value > 10000))
const budgetChanged = computed(() => !budgetInvalid.value && budgetValue.value !== (s.value?.monthly_budget_usd ?? null))
async function saveBudget(): Promise<void> {
  if (!budgetChanged.value) return
  try {
    await update.mutateAsync({ monthly_budget_usd: budgetValue.value })
    toast({ title: budgetValue.value === null ? t('aiSettings.budget.removed') : t('aiSettings.budget.saved'), tone: 'ok' })
  } catch (error) {
    failed(error)
  }
}

// ------------------------------------------------------------------ usage
const usage = computed(() => s.value?.usage)
/** dollars: never "0,00" for a run that cost a fraction of a cent */
function usd(v: number | null | undefined): string | null {
  if (v === null || v === undefined) return null
  if (v > 0 && v < 0.01) return t('aiSettings.usage.underCent')
  return num(v, 2)
}
const tokens = computed(() => {
  const u = usage.value
  return u ? u.input_tokens + u.output_tokens + u.cache_read_tokens + u.cache_write_tokens : null
})
const monthLabel = computed(() => (usage.value ? t('aiSettings.usage.since', { date: date(usage.value.since) }) : ''))
/** what the cost figure is: the CLI's price (a subscription's is an estimate), and how many runs were cut off */
const costSub = computed(() => {
  const parts: string[] = []
  if (s.value?.provider === 'subscription') parts.push(t('aiSettings.usage.estimate'))
  const partial = usage.value?.partial_runs ?? 0
  if (partial > 0) parts.push(t('aiSettings.usage.partial', { n: num(partial) }, partial))
  return parts.length ? parts.join(' · ') : undefined
})
const budgetProgress = computed(() => {
  const u = usage.value
  if (!u || u.budget_usd === null || u.budget_usd <= 0) return null
  return { value: u.api_key_cost_usd, goal: u.budget_usd }
})

const loading = computed(() => !s.value && query.isPending.value)
</script>

<template>
  <PageTopbar :title="t('aiSettings.title')" :sub="t('aiSettings.sub')" :back="{ name: 'settings' }" />
  <MpPage>
    <MpCardGrid v-if="loading" min="360">
      <MpSkeleton shape="card" />
      <MpSkeleton shape="card" />
    </MpCardGrid>
    <MpEmpty v-else-if="!s" variant="card" tone="coach" icon="duotone-wifi-slash" :title="t('aiSettings.error.title')" :text="t('aiSettings.error.text')">
      <template #actions><MpButton variant="secondary" icon="regular-arrow-clockwise" @click="query.refetch()">{{ t('common.retry') }}</MpButton></template>
    </MpEmpty>

    <!-- two stacks from 1024 px (no row of cards whose heights depend on the data) -->
    <div v-else class="grid gap-3 lg:gap-4 lg:grid-cols-2 items-start">
      <div class="flex flex-col gap-3 lg:gap-4 min-w-0">
      <!-- whose account runs the coach -->
      <MpCard :title="t('aiSettings.provider.title')" icon="duotone-chat-circle-dots" tone="coach" title-tag="h2" :state="update.isPending.value && pendingProvider === null ? 'loading' : undefined">
        <template #header-end>
          <MpStatus :tone="s.ready ? 'ok' : s.provider === 'disabled' ? 'info' : 'watch'">{{ t(s.ready ? 'aiSettings.status.on' : s.provider === 'disabled' ? 'aiSettings.status.off' : 'aiSettings.status.noKey') }}</MpStatus>
        </template>
        <div class="flex flex-col gap-2" role="radiogroup" :aria-label="t('aiSettings.provider.title')">
          <MpOption
            v-for="p in PROVIDERS"
            :key="p"
            :model-value="provider"
            name="ai-provider"
            :value="p"
            :title="t(`aiSettings.provider.${p}.title`)"
            :sub="t(`aiSettings.provider.${p}.sub`)"
            :icon="providerIcon[p]"
            :tone="p === 'disabled' ? undefined : 'coach'"
            :disabled="update.isPending.value"
            @update:model-value="chooseProvider"
          />
        </div>
        <MpAlert v-if="pendingProvider" tone="watch" variant="compact" :text="t('aiSettings.provider.switchWipes', { hint: s.secret.hint ?? '' })">
          <template #actions>
            <MpButton variant="ghost" size="sm" @click="keepProvider">{{ t('aiSettings.provider.keep') }}</MpButton>
            <MpButton variant="secondary" size="sm" :loading="update.isPending.value" @click="pendingProvider && saveProvider(pendingProvider)">{{ t('aiSettings.provider.switch') }}</MpButton>
          </template>
        </MpAlert>
        <MpCardNote>{{ t('aiSettings.provider.own') }}</MpCardNote>
      </MpCard>

      <!-- the credential: pasted once, never shown again -->
      <MpCard v-if="kind" :title="t(`aiSettings.secret.title.${kind}`)" icon="duotone-key" tone="coach" title-tag="h2">
        <MpList v-if="s.secret.set && !replacing" variant="plain">
          <MpRow :title="hint" :sub="s.secret.updated_at ? t('aiSettings.secret.savedOn', { date: date(s.secret.updated_at) }) : t('aiSettings.secret.savedSub')" icon="duotone-key" tone="coach">
            <template #trailing><MpStatus tone="ok">{{ t('aiSettings.secret.stored') }}</MpStatus></template>
          </MpRow>
        </MpList>
        <template v-if="askSecret">
          <template v-if="kind === 'subscription'">
            <MpCardNote>{{ t('aiSettings.steps.subscription.1') }}</MpCardNote>
            <MpCardNote>{{ t('aiSettings.steps.subscription.2') }}</MpCardNote>
            <MpCardNote mono>claude setup-token</MpCardNote>
            <MpCardNote>{{ t('aiSettings.steps.subscription.3') }}</MpCardNote>
          </template>
          <template v-else>
            <MpCardNote>{{ t('aiSettings.steps.api_key.1') }}</MpCardNote>
            <MpCardNote>{{ t('aiSettings.steps.api_key.2') }}</MpCardNote>
          </template>
          <form class="flex flex-col gap-3" novalidate @submit.prevent="saveSecret">
            <MpField id="ai-secret" :label="t(`aiSettings.secret.label.${kind}`)" :hint="t('aiSettings.secret.hint')" :error="secretError || undefined">
              <MpInput v-model="secretText" type="password" mono autocomplete="off" autocapitalize="off" spellcheck="false" :invalid="!!secretError" :placeholder="kind === 'subscription' ? 'sk-ant-oat01-…' : 'sk-ant-api03-…'" />
            </MpField>
            <div class="flex flex-wrap gap-2">
              <MpButton type="submit" variant="primary" icon="bold-check" :loading="setSecret.isPending.value" :disabled="!secretText.trim()">{{ t('aiSettings.secret.save') }}</MpButton>
              <MpButton v-if="replacing" variant="ghost" @click="(replacing = false), (secretText = ''), (secretError = '')">{{ t('aiSettings.secret.cancel') }}</MpButton>
            </div>
          </form>
        </template>
        <MpAlert v-if="testState === 'ok'" tone="ok" variant="compact" :text="t('aiSettings.test.ok', { reply: testRun.data.value?.reply?.slice(0, 40) ?? 'OK' })" />
        <MpAlert v-else-if="testState === 'failed'" tone="watch" variant="compact" :text="t('aiSettings.test.failed', { why: errorText(testRun.data.value) })" />
        <template v-if="s.secret.set && !replacing" #footer>
          <!-- wraps instead of squeezing a label out of its button (longer in English) -->
          <div class="flex flex-wrap items-center gap-2 min-w-0">
            <MpButton variant="secondary" icon="regular-plugs-connected" :loading="testState === 'running'" @click="runTest">{{ testState === 'running' ? t('aiSettings.test.running') : t('aiSettings.test.action') }}</MpButton>
            <MpButton variant="ghost" icon="regular-pencil-simple" @click="replacing = true">{{ t('aiSettings.secret.replace') }}</MpButton>
            <MpButton variant="ghost" icon="regular-trash" :loading="forget.isPending.value" @click="forgetSecret">{{ t('aiSettings.secret.forget') }}</MpButton>
          </div>
        </template>
      </MpCard>

      <!-- a budget for an API key -->
      <MpCard v-if="s.provider === 'api_key'" :title="t('aiSettings.budget.title')" icon="duotone-coins" tone="coach" title-tag="h2">
        <form class="flex flex-col gap-3" novalidate @submit.prevent="saveBudget">
          <MpField id="ai-budget" :label="t('aiSettings.budget.label')" :hint="t('aiSettings.budget.hint')" :error="budgetInvalid ? t('aiSettings.budget.invalid') : undefined" optional>
            <MpInputGroup unit="USD">
              <MpInput v-model="budgetText" inputmode="decimal" num :invalid="budgetInvalid" :placeholder="t('aiSettings.budget.none')" />
            </MpInputGroup>
          </MpField>
          <div>
            <MpButton type="submit" variant="secondary" :disabled="!budgetChanged" :loading="update.isPending.value">{{ t('aiSettings.budget.save') }}</MpButton>
          </div>
        </form>
      </MpCard>
      </div>
      <div class="flex flex-col gap-3 lg:gap-4 min-w-0">
      <!-- model and effort: one line each on what changes -->
      <MpCard v-if="s.provider !== 'disabled'" :title="t('aiSettings.model.title')" icon="duotone-gauge" tone="coach" title-tag="h2">
        <div class="flex flex-col gap-2" role="radiogroup" :aria-label="t('aiSettings.model.title')">
          <MpOption
            v-for="m in MODELS"
            :key="m"
            v-model="model"
            name="ai-model"
            :value="m"
            :title="t(`aiSettings.model.${m}.title`) + (m === s.options.default_model ? ` · ${t('aiSettings.default')}` : '')"
            :sub="t(`aiSettings.model.${m}.sub`) + (modelIds[m] ? ` · ${modelIds[m]}` : '')"
            tone="coach"
            :disabled="update.isPending.value"
            @update:model-value="(v) => choose('model', v)"
          />
        </div>
        <MpCardNote>{{ t('aiSettings.effort.lead') }}</MpCardNote>
        <div class="flex flex-col gap-2" role="radiogroup" :aria-label="t('aiSettings.effort.title')">
          <MpOption
            v-for="e in EFFORTS"
            :key="e"
            v-model="effort"
            name="ai-effort"
            :value="e"
            :title="t(`aiSettings.effort.${e}.title`) + (e === s.options.default_effort ? ` · ${t('aiSettings.default')}` : '')"
            :sub="t(`aiSettings.effort.${e}.sub`)"
            tone="coach"
            :disabled="update.isPending.value"
            @update:model-value="(v) => choose('effort', v)"
          />
        </div>
      </MpCard>

      <!-- this month -->
      <MpCard :title="t('aiSettings.usage.title')" :window="monthLabel" icon="duotone-coins" tone="coach" title-tag="h2">
        <MpKpiGrid :cols="wide ? 3 : 2">
          <MpKpi size="sm" :label="t('aiSettings.usage.runs')" :value="usage ? num(usage.runs) : null" tone="coach" />
          <MpKpi size="sm" :label="t('aiSettings.usage.tokens')" :value="tokens === null ? null : num(tokens)" tone="coach" :sub="usage ? t('aiSettings.usage.tokensSub', { input: num(usage.input_tokens), output: num(usage.output_tokens) }) : undefined" />
          <MpKpi size="sm" :label="t('aiSettings.usage.cost')" :value="usd(usage?.cost_usd)" unit="USD" tone="coach" :sub="costSub" />
        </MpKpiGrid>
        <MpProgress v-if="budgetProgress" :label="t('aiSettings.budget.spent')" :value="budgetProgress.value" :goal="budgetProgress.goal" tone="coach" :display="usd(budgetProgress.value) ?? '—'" display-unit="USD" :over="usage?.over_budget" />
        <MpCardNote>{{ t(s.provider === 'api_key' ? 'aiSettings.usage.caveatKey' : 'aiSettings.usage.caveatSubscription') }}</MpCardNote>
        <MpAlert v-if="usage?.over_budget" tone="watch" variant="compact" :text="t('aiSettings.budget.over')" />
      </MpCard>

      </div>
    </div>
  </MpPage>
</template>
