<script setup lang="ts">
import { computed, onBeforeUnmount, reactive, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { useRouter } from 'vue-router'
import { addFollowup, useBodyQuery } from '../../../api/wellness'
import { MpAlert, MpButton, MpCard, MpCardNote, MpEmpty, MpInput, MpPage, MpSection, MpSkeleton } from '../../../components/ui'
import { PageTopbar } from '../../../layouts/templates'
import { askable, shiftDay, stretchStart } from '../../../lib/body'
import { num } from '../../../lib/format'
import { openInbox } from '../../../lib/inbox'
import { newClientId } from '../../../lib/outbox'
import { toast } from '../../../lib/toast'
import DayControl from './DayControl.vue'
import { cameFromApp } from './leave'
import LogScale from './LogScale.vue'
import { writeMorningMark } from './morning'
import { readRefusal } from './refusal'
import { bodyIcon, bodyTone, useBodyWords } from './words'

/**
 * The step after the morning check-in (/body/morning), shown only while something is open: one card
 * for each open injury and illness that has nothing written for the chosen day (yesterday, unless
 * another is picked), with the 0-10 scale and one line of text. Only what was touched is written,
 * each as a row of its record; the rest stays empty, which is not a zero. A card's row has one
 * client_id for as long as the page is open, so a second tap or a save tried again writes no
 * second row. One tap skips it. Done or skipped, it is not shown again that day on this device
 * (morning.ts), and it ends where the check-in was saved from: the screen under the inbox sheet
 * (which opens again when cards were left in it), otherwise the screen before the check-in. The
 * page is left once: a second tap, or the answer of a save after "Preskoči", only shows its toast.
 */
const { t } = useI18n()
const router = useRouter()
const words = useBodyWords()
const query = useBodyQuery()
const body = computed(() => query.data.value ?? null)

const day = ref<string | null>(null)
watch(
  body,
  (b) => {
    if (b && day.value === null) day.value = shiftDay(b.today, -1)
  },
  { immediate: true },
)
const chosen = computed<string>({
  get: () => day.value ?? '',
  set: (value) => (day.value = value),
})
/** records written from here stay off the list even before the answer that says so arrives */
const written = reactive(new Set<number>())
const cards = computed(() => (body.value && day.value ? askable(body.value, day.value).filter((card) => !written.has(card.entry.id)) : []))
/**
 * The oldest day that can be picked: the day the oldest open record began, or came back, but
 * never before the days this page holds the rows of (further back it could not tell what is
 * already written).
 */
const earliest = computed(() => {
  const b = body.value
  if (!b) return null
  const first = b.open.reduce<string | null>((min, card) => {
    const began = stretchStart(card.entry, b.today)
    return min === null || began < min ? began : min
  }, null)
  return first !== null && first < b.from ? b.from : first
})

interface Draft {
  rating: number | null
  note: string
}
const drafts = reactive<Record<number, Draft>>({})
function draft(id: number): Draft {
  return (drafts[id] ??= { rating: null, note: '' })
}
const touched = (id: number) => drafts[id] !== undefined && (drafts[id].rating !== null || drafts[id].note.trim() !== '')
const problems = reactive<Record<number, string>>({})
const saving = ref(false)
/** rows written since the page opened, over every Save: the toast at the end counts them all */
let sent = 0
let queued = 0
/** the key of each card's row */
const keys = new Map<number, string>()
function keyOf(id: number): string {
  let key = keys.get(id)
  if (!key) keys.set(id, (key = newClientId()))
  return key
}

const question = computed(() => {
  const b = body.value
  if (!b || !day.value) return t('wellness.body.step.yesterday')
  return day.value === b.today ? t('wellness.body.step.today') : day.value === shiftDay(b.today, -1) ? t('wellness.body.step.yesterday') : t('wellness.body.step.other')
})

/** the page was left already (also by the phone's or the browser's Back): whatever asks again only shows its toast */
let left = false
onBeforeUnmount(() => {
  left = true
})
/** Marks the step as dealt with for today and goes back to where the check-in was saved from. */
function finish(state: 'done' | 'skipped', message?: { title: string; tone: 'ok' | 'info' }): void {
  if (message) toast(message)
  if (left) return
  left = true
  if (body.value) writeMorningMark({ date: body.value.today, state })
  if ((history.state as { inbox?: unknown } | null)?.inbox) openInbox()
  if (cameFromApp()) router.back()
  else void router.replace({ name: 'today' })
}

async function save(): Promise<void> {
  const date = day.value
  if (!date || saving.value) return
  // a card refused last time may have been emptied since: only what is sent now can be refused
  for (const id of Object.keys(problems)) delete problems[Number(id)]
  const todo = cards.value.filter((card) => touched(card.entry.id))
  saving.value = true
  for (const card of todo) {
    const id = card.entry.id
    try {
      const d = draft(id)
      const r = await addFollowup({ entryId: id, body: { client_id: keyOf(id), date, rating: d.rating, note: d.note.trim() || null } })
      if (r.status === 'queued') queued++
      else sent++
      written.add(id)
    } catch (error) {
      const refusal = readRefusal(error)
      problems[id] = (refusal.kind === 'refused' ? words.refusal(Object.values(refusal.errors)[0]) : undefined) ?? t('wellness.body.toast.failed')
    }
  }
  saving.value = false
  // a card that was refused stays, with the reason; the rest is already written
  if (Object.keys(problems).length) return
  finish('done', queued ? { title: t('wellness.status.queued'), tone: 'info' } : sent ? { title: t('wellness.body.toast.morning', { n: num(sent) }, sent), tone: 'ok' } : undefined)
}
</script>

<template>
  <PageTopbar :title="t('wellness.body.step.saved')">
    <template #actions><MpButton variant="ghost" size="sm" @click="finish('skipped')">{{ t('wellness.body.step.skip') }}</MpButton></template>
  </PageTopbar>
  <MpPage class="min-h-[calc(100dvh-56px)]">
    <div class="flex flex-col gap-3 w-full max-w-[640px] mx-auto">
      <template v-if="!body || !day">
        <template v-if="query.isPending.value">
          <MpSkeleton shape="card" />
          <MpSkeleton shape="card" />
        </template>
        <MpEmpty v-else variant="card" tone="recovery" icon="duotone-wifi-slash" :title="t('wellness.error')">
          <template #actions><MpButton variant="secondary" icon="regular-arrow-clockwise" @click="query.refetch()">{{ t('common.retry') }}</MpButton></template>
        </MpEmpty>
      </template>
      <template v-else>
        <MpSection :title="question" />
        <DayControl v-model="chosen" :today="body.today" :min="earliest" :hint="t('wellness.body.step.sub')" />
        <MpCard
          v-for="card in cards"
          :key="card.entry.id"
          :title="words.title(card.entry)"
          :icon="bodyIcon(card.entry.type)"
          :tone="bodyTone(card.entry.type)"
          :window="card.entry.last ? t('wellness.body.record.last', { n: num(card.entry.last.rating) }) : undefined"
        >
          <LogScale v-model="draft(card.entry.id).rating" :type="card.entry.type" />
          <MpInput v-model="draft(card.entry.id).note" :aria-label="t('wellness.body.step.sentenceLabel', { title: words.title(card.entry) })" :placeholder="t('wellness.body.step.sentence')" maxlength="500" />
          <MpAlert v-if="problems[card.entry.id]" tone="watch" variant="compact" :text="problems[card.entry.id]" />
        </MpCard>
        <MpEmpty v-if="!cards.length" variant="card" tone="recovery" icon="duotone-check-circle" :title="t('wellness.body.step.nothing')" />
        <MpButton variant="primary" size="lg" block :loading="saving" @click="save">{{ t('wellness.save') }}</MpButton>
        <MpCardNote>{{ t('wellness.body.step.note') }}</MpCardNote>
      </template>
    </div>
  </MpPage>
</template>
