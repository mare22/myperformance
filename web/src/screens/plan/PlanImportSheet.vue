<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { toApiError } from '../../api/errors'
import {
  planImportRefusal,
  useCheckPlanMutation,
  usePlanTemplateQuery,
  useSavePlanMutation,
  type PlanImportCheck,
  type PlanImportLimits,
  type PlanImportNote,
} from '../../api/plans/import'
import { MpAlert, MpButton, MpCard, MpCardNote, MpField, MpInput, MpLink, MpSheet } from '../../components/ui'
import { date, dateSpan, num } from '../../lib/format'
import { toast } from '../../lib/toast'

/**
 * "Import a plan": a training plan brought in as text (POST /api/v1/plan/import). The text is pasted,
 * read from a `.md` file in the browser, or started from the shipped template; "Check" asks the
 * server what the text is and shows every error and warning with its line; only a text that was
 * checked as it stands and has no errors can be saved. Editing the text after a check asks for a
 * new one. The same plan again (same name and start) is updated in place, and the check says so
 * before anything is written. A text in the field is never dropped without being asked: closing
 * the sheet and picking a file over it both ask, and only "Discard the text" discards it.
 */
const emit = defineEmits<{ saved: [check: PlanImportCheck] }>()
const open = defineModel<boolean>('open', { default: false })
const { t, te } = useI18n()

const shipped = usePlanTemplateQuery(open)
const check = useCheckPlanMutation()
const save = useSavePlanMutation()
const busy = computed(() => check.isPending.value || save.isPending.value)

const text = ref('')
/** the last check and the text it was made on: a text edited since is not checked */
const result = ref<PlanImportCheck | null>(null)
const checked = ref<string | null>(null)
/** why the server would not read the text at all, or that the request itself failed */
const failure = ref<{ code: string; limits: PlanImportLimits | null } | null>(null)
const fileError = ref<string | null>(null)
/** asked to close with a text in the field: the sheet stays until it is discarded */
const leaving = ref(false)
const fileInput = ref<HTMLInputElement | null>(null)
/** a file picked while the field holds a text: it waits here until the athlete says to replace it */
const pendingFile = ref<string | null>(null)
const guard = ref<HTMLElement | null>(null)
// the question is at the top of the sheet: bring it into view from wherever the results were read
watch(guard, (el) => el?.scrollIntoView({ block: 'nearest' }))

// The limits are the server's (GET /plan/template, and every check answers them again). Until
// they have arrived a file cannot be picked, and the server judges a pasted text's size itself.
const limits = computed(() => failure.value?.limits ?? result.value?.limits ?? shipped.data.value?.limits ?? null)
const maxBytes = computed(() => limits.value?.max_bytes ?? null)
const bytes = computed(() => new TextEncoder().encode(text.value.trim()).length)
const kb = (n: number) => num(n / 1000, n % 1000 === 0 ? 0 : 1)
const tooLong = computed(() => maxBytes.value !== null && bytes.value > maxBytes.value)
const fresh = computed(() => result.value !== null && checked.value === text.value)
const savable = computed(() => fresh.value && result.value?.refused === null)

const sizeHint = computed(() => (maxBytes.value === null ? undefined : t('plan.import.text.size', { used: kb(bytes.value), max: kb(maxBytes.value) })))
const fieldError = computed(() => {
  if (fileError.value) return fileError.value
  const l = limits.value
  const max = { bytes: maxBytes.value === null ? '' : kb(maxBytes.value), lines: l?.max_lines ?? '', line: l?.max_line_bytes ?? '', weeks: l?.max_weeks ?? '', sessions: l?.max_sessions ?? '' }
  if (tooLong.value) return t('plan.import.refused.too_long', max)
  const f = failure.value
  if (!f) return undefined
  const key = `plan.import.refused.${f.code}`
  return te(key) ? t(key, max) : t('plan.import.failed')
})

// a text that changed is a new question: what the server said about the old one no longer holds
watch(text, () => {
  failure.value = null
  fileError.value = null
})

const sheetOpen = computed({
  get: () => open.value,
  set: (next) => {
    if (next || busy.value) return
    // a text in the field leaves only through "Discard the text": asking to close again asks again
    if (text.value.trim() === '') discard()
    else if (leaving.value) guard.value?.scrollIntoView({ block: 'nearest' })
    else leaving.value = true
  },
})
function discard(): void {
  open.value = false
  text.value = ''
  result.value = null
  checked.value = null
  failure.value = null
  fileError.value = null
  pendingFile.value = null
  leaving.value = false
}

// ---- the text: the template, a file -----------------------------------------------------------------

function insertTemplate(): void {
  if (shipped.data.value && text.value.trim() === '') text.value = shipped.data.value.text
}
function downloadTemplate(): void {
  const body = shipped.data.value?.text
  if (!body) return
  const url = URL.createObjectURL(new Blob([body], { type: 'text/markdown;charset=utf-8' }))
  const link = document.createElement('a')
  link.href = url
  link.download = 'plan.md'
  link.click()
  // the download starts after this returns: the address must outlive the click
  window.setTimeout(() => URL.revokeObjectURL(url), 60_000)
}
async function picked(event: Event): Promise<void> {
  const input = event.target as HTMLInputElement
  const file = input.files?.[0]
  input.value = ''
  if (!file) return
  fileError.value = null
  pendingFile.value = null
  // CRLF line ends and a byte order mark are not counted by the server: allow for them
  const cap = maxBytes.value
  if (cap === null) return
  if (file.size > 2 * cap) {
    fileError.value = t('plan.import.refused.too_long', { bytes: kb(cap) })
    return
  }
  let content: string
  try {
    // strict: a file in another encoding (cp1250...) is refused here, not read as broken letters
    content = new TextDecoder('utf-8', { fatal: true }).decode(await file.arrayBuffer()).replace(/\r\n?/g, '\n')
  } catch (error) {
    fileError.value = t(error instanceof TypeError ? 'plan.import.refused.encoding' : 'plan.import.file.failed')
    return
  }
  if (text.value.trim() === '') text.value = content
  else pendingFile.value = content
}
function replaceWithFile(): void {
  if (pendingFile.value !== null) text.value = pendingFile.value
  pendingFile.value = null
}

// ---- check, save ------------------------------------------------------------------------------------

function refused(error: unknown, sent: string): void {
  const r = planImportRefusal(error)
  if (r?.check) {
    result.value = r.check
    checked.value = sent
  } else if (r) {
    failure.value = { code: r.code, limits: r.limits }
  } else {
    failure.value = { code: toApiError(error).status === 429 ? 'throttled' : 'failed', limits: null }
  }
}
async function submit(): Promise<void> {
  if (busy.value || tooLong.value || text.value.trim() === '') return
  const sent = text.value
  leaving.value = false
  failure.value = null
  if (!savable.value) {
    try {
      result.value = await check.mutateAsync(sent)
      checked.value = sent
    } catch (error) {
      refused(error, sent)
    }
    return
  }
  try {
    const saved = await save.mutateAsync(sent)
    const shown = saved.shown
    toast({
      title: t(saved.replaces ? 'plan.import.saved.updated' : 'plan.import.saved.created'),
      text: shown && !shown.this ? t('plan.import.shown.other', { title: shown.title }) : undefined,
      tone: 'ok',
    })
    discard()
    emit('saved', saved)
  } catch (error) {
    refused(error, sent)
  }
}

// ---- what the check said ----------------------------------------------------------------------------

const errors = computed(() => (fresh.value ? (result.value?.notes.filter((n) => n.level === 'error') ?? []) : []))
const warnings = computed(() => (fresh.value ? (result.value?.notes.filter((n) => n.level === 'warning') ?? []) : []))
const plan = computed(() => (fresh.value ? (result.value?.plan ?? null) : null))

const headline = computed(() => {
  const r = result.value
  if (!r) return ''
  if (r.counts.errors) return t('plan.import.headline.errors', { n: r.counts.errors }, r.counts.errors)
  if (r.counts.warnings) return t('plan.import.headline.warnings', { n: r.counts.warnings }, r.counts.warnings)
  return t('plan.import.headline.ok')
})
const summary = computed(() => {
  const p = plan.value
  if (!p) return undefined
  const parts = [
    p.title,
    dateSpan(p.start_date, p.end_date),
    t('plan.import.summary.weeks', { n: p.weeks }, p.weeks),
    t('plan.import.summary.sessions', { n: p.sessions }, p.sessions),
    t('plan.import.summary.rest', { n: p.rest_days }, p.rest_days),
    t(`plan.import.status.${p.status}`),
  ]
  if (p.goal_race) parts.push(t('plan.import.summary.race', { name: p.goal_race.name, date: date(p.goal_race.date) }))
  return parts.join(' · ')
})
/** What the save does to the plans already on file, said before it happens. */
const neighbours = computed(() => {
  const r = result.value
  if (!r || !fresh.value || !r.plan) return []
  const out: Array<{ key: string; tone: 'info' | 'watch'; text: string }> = []
  if (r.replaces) {
    const lines = [t(r.replaces.same_text ? 'plan.import.replaces.same' : 'plan.import.replaces.text', { title: r.replaces.title })]
    if (r.replaces.hand_edited && !r.replaces.same_text) lines.push(t('plan.import.replaces.hand', { n: r.replaces.hand_edited }, r.replaces.hand_edited))
    out.push({ key: 'replaces', tone: r.replaces.hand_edited && !r.replaces.same_text ? 'watch' : 'info', text: lines.join(' ') })
  }
  for (const o of r.overlaps) {
    out.push({ key: `o${o.id}`, tone: 'watch', text: t('plan.import.overlap', { title: o.title, span: dateSpan(o.start_date, o.end_date) }) })
  }
  if (r.shown && (r.overlaps.length || !r.shown.this)) {
    out.push({ key: 'shown', tone: 'info', text: r.shown.this ? t('plan.import.shown.this') : t('plan.import.shown.other', { title: r.shown.title }) })
  }
  return out
})

const where = (n: PlanImportNote) => (n.line === null ? t('plan.import.where.plan') : t('plan.import.where.line', { n: n.line }))
function message(n: PlanImportNote): string {
  const key = `plan.import.note.${n.code}`
  if (!te(key)) return n.note
  if (n.code === 'activities_missing') {
    const count = Number(n.value) || 0
    return t(key, { n: count }, count)
  }
  const field = `plan.import.range.${n.value}`
  return t(key, { value: n.code === 'out_of_range' && te(field) ? t(field) : (n.value ?? '') })
}
/** The athlete's races beside a goal race that is not one of them, so the right name can be copied. */
const races = computed(() => {
  const list = result.value?.races ?? []
  return list.length ? t('plan.import.races.list', { list: list.map((r) => `${r.slug} (${r.name}, ${date(r.date)})`).join('; ') }) : t('plan.import.races.none')
})
</script>

<template>
  <MpSheet v-model:open="sheetOpen" :title="t('plan.import.title')" icon="duotone-list-plus" tone="volume" size="full" footer-align="end">
    <form id="plan-import-form" class="flex flex-col gap-4" novalidate @submit.prevent="submit">
      <div v-if="leaving" ref="guard">
        <MpAlert tone="watch" :text="t('plan.import.unsaved.text')">
          <template #actions>
            <MpButton variant="ghost" size="sm" @click="leaving = false">{{ t('plan.import.unsaved.keep') }}</MpButton>
            <MpButton variant="secondary" size="sm" @click="discard">{{ t('plan.import.unsaved.discard') }}</MpButton>
          </template>
        </MpAlert>
      </div>

      <MpAlert tone="info" variant="plain" icon="regular-info">
        {{ t('plan.import.intro') }}
        <MpLink icon="regular-arrow-down" :disabled="!shipped.data.value" @click="downloadTemplate">{{ t('plan.import.template.download') }}</MpLink>
      </MpAlert>

      <MpField :label="t('plan.import.text.label')" :hint="sizeHint" :error="fieldError">
        <MpInput v-model="text" multiline mono :rows="12" :readonly="save.isPending.value" autocomplete="off" autocapitalize="off" autocorrect="off" spellcheck="false" :placeholder="t('plan.import.text.placeholder')" />
      </MpField>
      <div class="flex flex-wrap gap-2">
        <MpButton variant="secondary" size="sm" icon="regular-paperclip" :disabled="busy || maxBytes === null" @click="fileInput?.click()">{{ t('plan.import.file.pick') }}</MpButton>
        <MpButton v-if="text.trim() === ''" variant="ghost" size="sm" icon="regular-note-pencil" :disabled="!shipped.data.value" @click="insertTemplate">
          {{ t('plan.import.template.insert') }}
        </MpButton>
      </div>
      <input ref="fileInput" class="sr-only" type="file" accept=".md,.markdown,.txt,text/markdown,text/plain" tabindex="-1" aria-hidden="true" @change="picked" />
      <MpAlert v-if="pendingFile !== null" tone="watch" :text="t('plan.import.file.replace.text')">
        <template #actions>
          <MpButton variant="ghost" size="sm" @click="pendingFile = null">{{ t('plan.import.file.replace.keep') }}</MpButton>
          <MpButton variant="secondary" size="sm" :disabled="busy" @click="replaceWithFile">{{ t('plan.import.file.replace.confirm') }}</MpButton>
        </template>
      </MpAlert>

      <template v-if="fresh && result">
        <MpAlert :tone="result.counts.errors ? 'watch' : 'ok'" :title="headline" :text="summary" />
        <MpAlert v-for="line in neighbours" :key="line.key" :tone="line.tone" variant="compact" :text="line.text" />

        <MpCard v-if="errors.length" size="sm" variant="inset" icon="fill-warning" tone="danger" :title="t('plan.import.errors')" title-tag="h3">
          <div class="flex flex-col gap-3 min-w-0 [overflow-wrap:anywhere]">
            <div v-for="(n, i) in errors" :key="i" class="flex flex-col gap-1">
              <MpCardNote><strong>{{ where(n) }}</strong> · {{ message(n) }}</MpCardNote>
              <MpCardNote v-if="n.text" mono>{{ n.text }}</MpCardNote>
            </div>
          </div>
        </MpCard>

        <MpCard v-if="warnings.length" size="sm" variant="inset" icon="fill-warning-circle" tone="watch" :title="t('plan.import.warnings')" title-tag="h3">
          <div class="flex flex-col gap-3 min-w-0 [overflow-wrap:anywhere]">
            <div v-for="(n, i) in warnings" :key="i" class="flex flex-col gap-1">
              <MpCardNote><strong>{{ where(n) }}</strong> · {{ message(n) }}</MpCardNote>
              <MpCardNote v-if="n.text" mono>{{ n.text }}</MpCardNote>
              <MpCardNote v-if="n.code === 'goal_race_missing'">{{ races }}</MpCardNote>
            </div>
          </div>
        </MpCard>
      </template>
    </form>

    <template #footer>
      <MpButton :disabled="busy" @click="sheetOpen = false">{{ t('plan.cancel') }}</MpButton>
      <MpButton type="submit" form="plan-import-form" variant="primary" :loading="busy" :disabled="busy || tooLong || text.trim() === ''">
        {{ save.isPending.value ? t('plan.import.saving') : check.isPending.value ? t('plan.import.checking') : savable ? t('plan.import.save') : t('plan.import.check') }}
      </MpButton>
    </template>
  </MpSheet>
</template>
