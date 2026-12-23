<script setup lang="ts">
import { useQueryClient } from '@tanstack/vue-query'
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { toApiError } from '../../api/errors'
import { profileKeys, staleAbout, useAboutQuery, usePutAboutMutation } from '../../api/profile'
import {
  MpAlert,
  MpButton,
  MpCard,
  MpCardNote,
  MpChip,
  MpChipRow,
  MpEmpty,
  MpField,
  MpInput,
  MpLink,
  MpMemory,
  MpModal,
  MpPage,
  MpSheet,
  MpSkeleton,
} from '../../components/ui'
import { PageTopbar } from '../../layouts/templates'
import { aboutBytes, aboutPreview, applySection, draftOf, locateSection, removeSection, splitAbout, type SectionDraft } from '../../lib/about'
import { num } from '../../lib/format'
import { toast } from '../../lib/toast'

/**
 * Podešavanja -> O meni (`/settings/about`; GET/PUT /api/v1/profile/about): the text the coach
 * reads about the athlete at the start of a conversation. One Markdown text, shown as its `##`
 * sections: each is edited or deleted in a sheet, a new one is added (with suggested headings),
 * and the whole text can be edited at once. Every save sends the whole text with the version
 * the edit was opened on; when the text changed in between (409) the new text is loaded and the
 * draft stays open to be saved again. Only the athlete writes here - the coach cannot.
 */
const { t } = useI18n()
const qc = useQueryClient()
const query = useAboutQuery()
const put = usePutAboutMutation()

const about = computed(() => query.data.value)
const sections = computed(() => splitAbout(about.value?.text ?? ''))

/** kilobytes with one decimal (whole thousands without it); a few bytes are not "0,0" */
const kb = (bytes: number) => (bytes > 0 && bytes < 100 ? `<${num(0.1, 1)}` : num(bytes / 1000, bytes % 1000 === 0 ? 0 : 1))

const items = computed(() =>
  sections.value.map((s, i) => ({
    key: i,
    text: s.heading ?? t('aboutSettings.intro'),
    meta: aboutPreview(s.body) || t('aboutSettings.section.empty'),
    clamp: true,
    removable: true,
  })),
)
const foot = computed(() => (about.value ? t('aboutSettings.size', { used: kb(about.value.bytes), max: kb(about.value.max_bytes) }) : undefined))

// headings worth having that the text does not have yet
const SUGGESTED = ['who', 'goals', 'limits', 'gear', 'training', 'style'] as const
const suggestions = computed(() => {
  const have = new Set(sections.value.map((s) => (s.heading ?? '').toLocaleLowerCase()))
  return SUGGESTED.map((key) => t(`aboutSettings.suggest.headings.${key}`)).filter((h) => !have.has(h.toLocaleLowerCase()))
})

/**
 * What is being edited: one section or the whole text, with the version of the text it was
 * opened on - a save names that version, so a text that changed underneath (another device, a
 * refetch) is a conflict and never a silent overwrite.
 */
type Draft = ({ kind: 'section' } & SectionDraft & { version: number; from: string }) | { kind: 'whole'; text: string; version: number; from: string }
const draft = ref<Draft | null>(null)
const failure = ref<'stale' | 'failed' | 'heading' | null>(null)
/** asked to close with an unsaved change: the sheet stays until the change is discarded */
const leaving = ref(false)

const dirty = computed(() => {
  const d = draft.value
  if (!d) return false
  return d.kind === 'whole' ? d.text !== d.from : `${d.heading}\n${d.body}` !== d.from
})
const sheetOpen = computed({
  get: () => draft.value !== null,
  set: (open) => {
    if (open || put.isPending.value) return
    if (dirty.value && !leaving.value) leaving.value = true
    else discard()
  },
})
function discard(): void {
  draft.value = null
  leaving.value = false
  failure.value = null
}
const sheetTitle = computed(() => {
  const d = draft.value
  if (!d) return ''
  if (d.kind === 'whole') return t('aboutSettings.whole.title')
  if (d.intro) return t('aboutSettings.intro')
  return d.index === null ? t('aboutSettings.section.new') : t('aboutSettings.section.edit')
})

function begin(next: Draft): void {
  failure.value = null
  leaving.value = false
  draft.value = next
}
function openSection(key: string | number): void {
  const a = about.value
  const d = a ? draftOf(a.text, Number(key)) : null
  if (a && d) begin({ kind: 'section', ...d, version: a.version, from: `${d.heading}\n${d.body}` })
}
function openNew(heading = ''): void {
  const a = about.value
  if (a) begin({ kind: 'section', index: null, intro: false, was: null, nth: 0, heading, body: '', version: a.version, from: `${heading}\n` })
}
function openWhole(): void {
  const a = about.value
  if (a) begin({ kind: 'whole', text: a.text, version: a.version, from: a.text })
}

/** The whole text as the draft would save it. */
const result = computed(() => {
  const d = draft.value
  if (!d) return about.value?.text ?? ''
  return d.kind === 'whole' ? d.text : applySection(about.value?.text ?? '', d)
})
const bytes = computed(() => aboutBytes(result.value.trim()))
const maxBytes = computed(() => about.value?.max_bytes ?? 0)
const tooLong = computed(() => maxBytes.value > 0 && bytes.value > maxBytes.value)
const sizeHint = computed(() => t('aboutSettings.size', { used: kb(bytes.value), max: kb(maxBytes.value) }))
const sizeError = computed(() => (tooLong.value ? t('aboutSettings.tooLong', { used: kb(bytes.value), max: kb(maxBytes.value) }) : undefined))

const bodyField = ref<HTMLElement | null>(null)
/** Enter in the heading goes on to the text instead of saving a section with a heading only. */
function toBody(): void {
  bodyField.value?.querySelector('textarea')?.focus()
}

async function save(): Promise<void> {
  const d = draft.value
  if (!d || put.isPending.value || tooLong.value) return
  if (d.kind === 'section' && !d.intro && d.heading.replace(/[#\s]+/g, '') === '') {
    failure.value = 'heading'
    return
  }
  failure.value = null
  leaving.value = false
  try {
    await put.mutateAsync({ text: result.value, version: d.version })
    discard()
    toast({ title: t('aboutSettings.saved'), tone: 'ok' })
  } catch (error) {
    const current = staleAbout(error)
    if (current) {
      // another device saved first: show its text and put this draft on top of it - the
      // section is found again by its heading, or added when it is gone
      qc.setQueryData(profileKeys.about(), current)
      if (d.kind === 'section') d.index = locateSection(current.text, d)
      d.version = current.version
      failure.value = 'stale'
    } else {
      // a 422 `too_long` can only mean the limit changed: read it again
      if (toApiError(error).fields.text?.includes('too_long')) void query.refetch()
      failure.value = 'failed'
    }
  }
}

// Deleting a section asks first; the delete names the version the question was asked on
const removing = ref<{ index: number; name: string; version: number } | null>(null)
const removeOpen = computed({
  get: () => removing.value !== null,
  set: (open) => {
    if (!open && !put.isPending.value) removing.value = null
  },
})
function askRemove(key: string | number): void {
  const a = about.value
  const index = Number(key)
  const s = sections.value[index]
  if (a && s) removing.value = { index, name: s.heading ?? t('aboutSettings.intro'), version: a.version }
}
async function remove(): Promise<void> {
  const a = about.value
  const r = removing.value
  if (!a || !r || put.isPending.value) return
  try {
    // a text that changed since the question (a refetch) goes to the server with the old
    // version on purpose: it answers 409 and nothing is deleted
    await put.mutateAsync({ text: removeSection(a.text, r.index), version: r.version })
    toast({ title: t('aboutSettings.remove.done'), tone: 'ok' })
  } catch (error) {
    const current = staleAbout(error)
    if (current) qc.setQueryData(profileKeys.about(), current)
    toast({ title: t(current ? 'aboutSettings.remove.stale' : 'aboutSettings.failed'), tone: 'watch' })
  } finally {
    removing.value = null
  }
}
</script>

<template>
  <PageTopbar :title="t('aboutSettings.title')" :sub="t('aboutSettings.sub')" :back="{ name: 'settings' }" />
  <MpPage>
    <div v-if="query.isPending.value" class="grid gap-3 lg:gap-4 lg:grid-cols-2 items-start" aria-busy="true">
      <MpSkeleton shape="card" />
      <MpSkeleton shape="card" />
    </div>
    <MpEmpty v-else-if="!about" variant="card" tone="coach" icon="duotone-wifi-slash" :title="t('aboutSettings.error.title')" :text="t('aboutSettings.error.text')">
      <template #actions><MpButton variant="secondary" icon="regular-arrow-clockwise" @click="query.refetch()">{{ t('common.retry') }}</MpButton></template>
    </MpEmpty>

    <div v-else class="grid gap-3 lg:gap-4 lg:grid-cols-2 items-start">
      <div class="flex flex-col gap-3 lg:gap-4 min-w-0">
        <!-- the text, one row per section -->
        <template v-if="items.length">
          <MpMemory :title="t('aboutSettings.memory.title')" :items="items" :foot="foot" @edit="openSection" @remove="askRemove" />
          <div class="flex flex-wrap gap-2">
            <MpButton variant="primary" icon="regular-plus" @click="openNew()">{{ t('aboutSettings.add') }}</MpButton>
            <MpButton variant="ghost" icon="regular-pencil-line" @click="openWhole">{{ t('aboutSettings.whole.open') }}</MpButton>
          </div>
        </template>
        <MpEmpty v-else variant="card" tone="coach" icon="duotone-brain" :title="t('aboutSettings.empty.title')" :text="t('aboutSettings.empty.text')">
          <template #actions>
            <MpButton variant="primary" icon="regular-plus" @click="openNew()">{{ t('aboutSettings.add') }}</MpButton>
          </template>
        </MpEmpty>
      </div>

      <div class="flex flex-col gap-3 lg:gap-4 min-w-0">
        <MpCard v-if="suggestions.length" :title="t('aboutSettings.suggest.title')" icon="duotone-list-plus" tone="coach" title-tag="h2">
          <MpCardNote>{{ t('aboutSettings.suggest.text') }}</MpCardNote>
          <MpChipRow :label="t('aboutSettings.suggest.title')" wrap>
            <MpChip v-for="heading in suggestions" :key="heading" tone="coach" @click="openNew(heading)">{{ heading }}</MpChip>
          </MpChipRow>
        </MpCard>
        <MpCard :title="t('aboutSettings.how.title')" icon="duotone-chat-circle-dots" tone="coach" title-tag="h2">
          <MpCardNote>{{ t('aboutSettings.how.reads') }}</MpCardNote>
          <MpCardNote>{{ t('aboutSettings.how.writes') }}</MpCardNote>
          <MpCardNote>
            {{ t('aboutSettings.how.injuries') }}
            <MpLink :to="{ name: 'body' }" icon="bold-arrow-right">{{ t('nav.body') }}</MpLink>
          </MpCardNote>
        </MpCard>
      </div>
    </div>

    <!-- one section, or the whole text -->
    <MpSheet v-model:open="sheetOpen" :title="sheetTitle" icon="duotone-brain" tone="coach" :size="draft?.kind === 'whole' ? 'full' : undefined" footer-align="end">
      <form v-if="draft" id="about-form" class="flex flex-col gap-4" novalidate @submit.prevent="save">
        <MpAlert v-if="failure === 'stale'" tone="info" :text="t(draft.kind === 'whole' ? 'aboutSettings.stale.whole' : 'aboutSettings.stale.section')" />
        <MpAlert v-if="failure === 'failed'" tone="watch" :text="t('aboutSettings.failed')" />
        <MpAlert v-if="leaving" tone="watch" :text="t('aboutSettings.unsaved.text')">
          <template #actions>
            <MpButton variant="ghost" size="sm" @click="leaving = false">{{ t('aboutSettings.unsaved.keep') }}</MpButton>
            <MpButton variant="secondary" size="sm" @click="discard">{{ t('aboutSettings.unsaved.discard') }}</MpButton>
          </template>
        </MpAlert>
        <template v-if="draft.kind === 'section'">
          <MpField v-if="!draft.intro" :label="t('aboutSettings.section.heading')" :error="failure === 'heading' ? t('aboutSettings.section.headingRequired') : undefined">
            <MpInput v-model="draft.heading" maxlength="120" autocomplete="off" enterkeyhint="next" @keydown.enter.prevent="toBody" />
          </MpField>
          <div ref="bodyField">
            <MpField :label="t(draft.intro ? 'aboutSettings.section.introBody' : 'aboutSettings.section.body')" :hint="sizeHint" :error="sizeError">
              <MpInput v-model="draft.body" multiline mono :rows="9" autocomplete="off" />
            </MpField>
          </div>
        </template>
        <MpField v-else :label="t('aboutSettings.whole.label')" :hint="`${t('aboutSettings.whole.hint')} ${sizeHint}`" :error="sizeError">
          <MpInput v-model="draft.text" multiline mono :rows="16" autocomplete="off" />
        </MpField>
      </form>
      <template #footer>
        <MpButton :disabled="put.isPending.value" @click="sheetOpen = false">{{ t('aboutSettings.cancel') }}</MpButton>
        <MpButton type="submit" form="about-form" variant="primary" :loading="put.isPending.value" :disabled="put.isPending.value || tooLong">
          {{ put.isPending.value ? t('aboutSettings.saving') : t('aboutSettings.save') }}
        </MpButton>
      </template>
    </MpSheet>

    <MpModal v-model:open="removeOpen" variant="confirm" size="sm" icon="duotone-trash" tone="danger" :title="t('aboutSettings.remove.title', { name: removing?.name ?? '' })">
      <p>{{ t('aboutSettings.remove.text') }}</p>
      <template #footer>
        <MpButton :disabled="put.isPending.value" @click="removeOpen = false">{{ t('aboutSettings.cancel') }}</MpButton>
        <MpButton variant="danger" :loading="put.isPending.value" @click="remove">{{ t('aboutSettings.remove.confirm') }}</MpButton>
      </template>
    </MpModal>
  </MpPage>
</template>
