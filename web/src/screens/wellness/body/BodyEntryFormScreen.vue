<script setup lang="ts">
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { toApiError } from '../../../api/errors'
import { useBodyQuery, useCheckinQuery, useJournalEntryQuery, type JournalType } from '../../../api/wellness'
import { MpButton, MpEmpty, MpPage, MpSkeleton, MpTopbarButton } from '../../../components/ui'
import { PageTopbar } from '../../../layouts/templates'
import EntryForm from './EntryForm.vue'
import { useLeave } from './leave'
import { bodyIcon, bodyTone, useBodyWords } from './words'

/**
 * A record's own form as a full page: /telo/novo/povreda | bolest | beleska starts one, and
 * /telo/:id/izmena edits one (for a note that is the note itself). The page reads what the form
 * offers (the day that is today, the sides, the taps under a rating: the Body page's answer for a
 * new record, the record's own for an edit; the body sites are the morning check-in's) and hands
 * it to the form, which is made anew for each record.
 */
const props = defineProps<{ kind?: string; id?: string }>()
const { t } = useI18n()
const words = useBodyWords()
const leave = useLeave({ name: 'body' })

const entryId = computed(() => (props.id ? Number(props.id) : null))
const detail = useJournalEntryQuery(entryId)
const body = useBodyQuery({}, { enabled: () => entryId.value === null })
const checkin = useCheckinQuery(null)

const KINDS: Record<string, JournalType> = { povreda: 'injury', bolest: 'illness', beleska: 'note' }
const entry = computed(() => (entryId.value !== null ? detail.data.value?.entry ?? null : null))
const type = computed<JournalType | null>(() => (entryId.value !== null ? entry.value?.type ?? null : KINDS[props.kind ?? ''] ?? null))
const source = computed(() => (entryId.value !== null ? detail.data.value : body.data.value) ?? null)
const pending = computed(() => (entryId.value !== null ? detail.isPending.value : body.isPending.value))
const sites = computed(() => checkin.data.value?.registry.soreness_sites ?? [])
/** the record's oldest row (the thread is newest first) */
const firstRow = computed(() => detail.data.value?.thread.at(-1)?.date ?? null)

const title = computed(() => {
  if (type.value === 'note') return t('wellness.body.form.note')
  if (!type.value) return t('wellness.body.title')
  const kind = type.value === 'illness' ? 'Illness' : 'Injury'
  return entry.value ? words.title(entry.value) : t(`wellness.body.form.new${kind}`)
})
const sub = computed(() => (entry.value && type.value !== 'note' ? t(`wellness.body.form.edit${type.value === 'illness' ? 'Illness' : 'Injury'}`) : undefined))

/** the record is gone, or it is one this form does not write (an old weight row) */
const missing = computed(() => (entryId.value !== null && !detail.data.value && detail.isError.value && toApiError(detail.error.value).status === 404) || type.value === 'weight' || (entryId.value === null && !type.value))

const form = ref<InstanceType<typeof EntryForm> | null>(null)
</script>

<template>
  <PageTopbar :title="title" :sub="sub">
    <template #lead><MpTopbarButton icon="regular-caret-left" :label="t('ui.back')" @click="leave.back()" /></template>
    <template v-if="type === 'note' && source" #actions>
      <MpButton variant="ghost" tone="accent" size="sm" :loading="form?.saving" @click="form?.save()">{{ t('wellness.save') }}</MpButton>
    </template>
  </PageTopbar>
  <MpPage class="min-h-[calc(100dvh-56px)]">
    <div class="flex flex-col gap-4 w-full max-w-[640px] mx-auto">
      <template v-if="!source && pending">
        <MpSkeleton shape="card" />
        <MpSkeleton shape="card" />
      </template>
      <MpEmpty v-else-if="missing || !source || !type" variant="card" :tone="bodyTone('note')" :icon="missing ? bodyIcon('note') : 'duotone-wifi-slash'" :title="missing ? t('wellness.body.entry.notFound') : t('wellness.error')">
        <template #actions><MpButton variant="secondary" :to="{ name: 'body' }">{{ t('wellness.body.entry.toBody') }}</MpButton></template>
      </MpEmpty>
      <EntryForm
        v-else
        ref="form"
        :key="entry?.id ?? type"
        :type="type"
        :entry="entry"
        :today="source.today"
        :first-row="firstRow"
        :sites="sites"
        :sides="source.sides"
        :trainings="source.trainings"
        :symptoms="source.symptoms"
      />
    </div>
  </MpPage>
</template>
