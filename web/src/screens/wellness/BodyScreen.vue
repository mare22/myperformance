<script setup lang="ts">
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { useRoute, useRouter } from 'vue-router'
import { useBodyQuery, useCheckinQuery, usePatchJournalEntryMutation, type BodyDay, type BodyDayItem, type BodyOpenCard, type CheckinRecord, type JournalEntry, type WellnessFlag } from '../../api/wellness'
import { MpButton, MpCardNote, MpEmpty, MpFab, MpList, MpMenuItem, MpRow, MpSection, MpSheet, MpSkeleton, MpSkeletonRow, type IconName, type Tone } from '../../components/ui'
import { PageFeed } from '../../layouts/templates'
import { DIARY_FILTERS, filterDays, morningMissing, nothingYet, shiftDay, type DiaryFilter } from '../../lib/body'
import { dateWeekday, hoursMinutes, kg, num } from '../../lib/format'
import { toast } from '../../lib/toast'
import type { RouteLocationRaw } from 'vue-router'
import BodyOpen from './body/BodyOpen.vue'
import CloseSheet from './body/CloseSheet.vue'
import { formLink } from './body/leave'
import { readRefusal } from './body/refusal'
import { bodyIcon, bodyTone, useBodyWords } from './body/words'

/**
 * Telo (/telo, GET /wellness/body): what is still going on, then the diary.
 *
 * "Još traje": every open injury and illness as a card with its last rating and two weeks of
 * day bars; a card asks "is it over?" when the API says so (body/OpenCard.vue). Nothing closes by
 * itself: "Prošlo je" opens the closing sheet, "Pratim još" / "Pitaj me za N dana" put the
 * question off by the API's `snooze_days`. While nothing is open and nothing was ever written the
 * page introduces itself instead.
 *
 * While today's morning check-in is not in, the page begins with its row ("Jutro: još nije
 * upisano"), the doorway to the check-in at any hour of the day.
 *
 * "Dnevnik": the last 14 days, newest first, one block a day: that morning's check-in in one row
 * (sleep, pulse, weight; a doorway to the check-in, the only place weight is typed) and what was
 * written for that day: a row of a record with its rating, a closing or a reopening, a note. One
 * button filters it (`?prikaz=`); "Starije" reaches 28 days further back, until the API answers a
 * window that begins later than asked (its limit). The closed records are one row at the end;
 * "Upis" is the floating button (the chooser). From 1024 px what is open sits in the side column.
 */
const { t } = useI18n()
const route = useRoute()
const router = useRouter()
const words = useBodyWords()

const from = ref<string | null>(null)
const query = useBodyQuery(() => ({ from: from.value }))
const body = computed(() => query.data.value ?? null)
/** the morning sum's upper bound is the check-in registry's, not this page's */
const checkin = useCheckinQuery(null)
const compositeMax = computed(() => checkin.data.value?.registry.composite.max ?? null)

const filter = computed<DiaryFilter>(() => {
  const v = route.query.prikaz
  return typeof v === 'string' && (DIARY_FILTERS as string[]).includes(v) ? (v as DiaryFilter) : 'all'
})
const filterOpen = ref(false)
function setFilter(next: DiaryFilter): void {
  filterOpen.value = false
  void router.replace({ query: { ...route.query, prikaz: next === 'all' ? undefined : next } })
}
const days = computed(() => (body.value ? filterDays(body.value.days, filter.value) : []))
const intro = computed(() => !!body.value && nothingYet(body.value))
/** today's check-in is not in yet: the page begins with its row, whatever the filter shows */
const morningTodo = computed(() => morningMissing(body.value))

function older(): void {
  if (body.value) from.value = shiftDay(body.value.from, -28)
}
/** the answer begins later than the day asked for: the API reaches no further back, so "Starije" has nothing more to bring */
const reachedLimit = computed(() => !!body.value && from.value !== null && !query.isPlaceholderData.value && body.value.from > from.value)

// ---- "is it over?": the closing sheet, and putting the question off
const closing = ref<JournalEntry | null>(null)
const closeOpen = ref(false)
function close(card: BodyOpenCard): void {
  closing.value = card.entry
  closeOpen.value = true
}
/** that record's rows inside the diary's window: the closing sheet offers no day before the newest of them */
const closingRows = computed(() => {
  const id = closing.value?.id
  if (!body.value || id === undefined) return []
  return body.value.days.flatMap((day) => day.items).flatMap((item) => (item.kind === 'followup' && item.followup.entry_id === id ? [item.followup] : []))
})
const patch = usePatchJournalEntryMutation()
/** records whose question was put off here: hidden at once, before the answer that says so arrives */
const quiet = ref(new Set<number>())
async function snooze(card: BodyOpenCard): Promise<void> {
  const b = body.value
  if (!b) return
  const until = shiftDay(b.today, b.ask.snooze_days)
  quiet.value = new Set([...quiet.value, card.entry.id])
  try {
    // no version: only the day of the next question moves, whatever else changed meanwhile
    const r = await patch.mutateAsync({ id: card.entry.id, patch: { ask_after: until } })
    toast(r.status === 'queued' ? { title: t('wellness.status.queued'), tone: 'info' } : { title: t('wellness.body.ask.snoozed', { date: dateWeekday(until) }), tone: 'ok' })
  } catch (error) {
    readRefusal(error)
    quiet.value = new Set([...quiet.value].filter((id) => id !== card.entry.id))
    toast({ title: t('wellness.body.toast.failed'), tone: 'watch' })
  }
}

// ---- the diary's rows
function morningSub(record: CheckinRecord): string | undefined {
  const parts: string[] = []
  if (record.sleep_s !== null) parts.push(t('wellness.body.sleep', { time: hoursMinutes(record.sleep_s) }))
  if (record.resting_hr !== null) parts.push(t('wellness.body.hr', { hr: num(record.resting_hr) }))
  if (record.weight_kg !== null) parts.push(t('wellness.body.morning.weight', { kg: kg(record.weight_kg) }))
  for (const [flag, on] of Object.entries(record.flags ?? {})) if (on) parts.push(t(`wellness.checkin.flags.${flag as WellnessFlag}`))
  return parts.length ? parts.join(' · ') : undefined
}
function morningTo(day: BodyDay): RouteLocationRaw {
  return { name: 'checkin', query: day.date === body.value?.today ? {} : { date: day.date } }
}

interface DiaryRow {
  key: string
  title: string
  sub?: string
  icon: IconName
  tone: Tone
  /** the day's rating; undefined when the row has none (a note, a closing): no number is drawn */
  rating?: string
  to: RouteLocationRaw
}
function row(item: BodyDayItem): DiaryRow {
  if (item.kind === 'followup') {
    const f = item.followup
    return {
      key: `f${f.id}`,
      title: words.title(item.entry),
      sub: [words.rowWord(f), f.note ?? words.rowMeta(f)].filter(Boolean).join(' · ') || undefined,
      icon: bodyIcon(item.entry.type),
      tone: bodyTone(item.entry.type),
      rating: f.rating !== null ? num(f.rating) : undefined,
      to: { name: 'body-entry', params: { id: item.entry.id } },
    }
  }
  const e = item.entry
  if (e.type === 'note') {
    return { key: `e${e.id}`, title: e.label?.trim() || words.type('note'), sub: e.note ?? undefined, icon: bodyIcon('note'), tone: bodyTone('note'), to: formLink({ name: 'body-entry-edit', params: { id: e.id } }) }
  }
  // a record with no row on its first day stands on that day itself, with the words it holds
  return {
    key: `e${e.id}`,
    title: words.title(e),
    sub: [t('wellness.body.words.opened'), e.note].filter(Boolean).join(' · '),
    icon: bodyIcon(e.type),
    tone: bodyTone(e.type),
    to: { name: 'body-entry', params: { id: e.id } },
  }
}
/** the diary as it is listed: each shown day with its rows worked out once */
const diary = computed(() => days.value.map((day) => ({ day, rows: day.items.map(row) })))
const ratingUnit = computed(() => (body.value ? t('wellness.body.record.of', { max: num(body.value.scale.max) }) : undefined))
</script>

<template>
  <PageFeed :title="t('wellness.body.title')" :eyebrow="t('wellness.body.eyebrow')" eyebrow-tone="recovery" :heading="t('wellness.body.title')">
    <template #header-actions>
      <MpButton variant="primary" icon="bold-plus" :to="{ name: 'body-new' }">{{ t('wellness.body.addLong') }}</MpButton>
    </template>

    <template v-if="!body">
      <template v-if="query.isPending.value">
        <MpSkeleton shape="card" />
        <MpList><MpSkeletonRow v-for="n in 4" :key="n" /></MpList>
      </template>
      <MpEmpty v-else variant="card" tone="recovery" icon="duotone-wifi-slash" :title="t('wellness.error')">
        <template #actions><MpButton variant="secondary" icon="regular-arrow-clockwise" @click="query.refetch()">{{ t('common.retry') }}</MpButton></template>
      </MpEmpty>
    </template>
    <template v-else>
      <MpList v-if="morningTodo">
        <MpRow :title="t('wellness.body.morning.title')" :sub="t('wellness.body.morning.missing')" icon="duotone-sun-horizon" tone="recovery" state="today" :to="{ name: 'checkin' }" />
      </MpList>

      <!-- phone: what is open comes next; from 1024 px it is the side column -->
      <div class="flex flex-col gap-3 lg:hidden">
        <BodyOpen :body="body" :quiet="quiet" @close="close" @snooze="snooze" />
      </div>

      <MpSection size="sm" :eyebrow="t('wellness.body.diary')">
        <template v-if="!intro" #action>
          <MpButton variant="secondary" size="sm" icon-end="regular-caret-down" :aria-label="t('wellness.body.filter.button', { what: t(`wellness.body.filter.${filter}`) })" @click="filterOpen = true">{{ t(`wellness.body.filter.${filter}`) }}</MpButton>
        </template>
      </MpSection>
      <MpList v-for="{ day, rows } in diary" :key="day.date" :title="words.heading(day.date, body.today)">
        <MpRow
          v-if="day.checkin"
          :title="t('wellness.body.morning.title')"
          :sub="morningSub(day.checkin)"
          wrap
          icon="duotone-sun-horizon"
          tone="recovery"
          :trailing="day.checkin.composite !== null ? num(day.checkin.composite) : undefined"
          :trailing-unit="compositeMax !== null ? t('wellness.body.record.of', { max: num(compositeMax) }) : undefined"
          :to="morningTo(day)"
        />
        <MpRow v-for="r in rows" :key="r.key" :title="r.title" :sub="r.sub" wrap :icon="r.icon" :tone="r.tone" :trailing="r.rating" :trailing-unit="r.rating === undefined ? undefined : ratingUnit" :to="r.to" />
      </MpList>
      <MpList v-if="!days.length" empty>{{ filter === 'all' ? t('wellness.body.noEntries') : t('wellness.body.filter.empty') }}</MpList>
      <MpCardNote v-if="intro">{{ t('wellness.body.diaryHint') }}</MpCardNote>
      <MpButton v-if="body.older && !reachedLimit" class="self-center" variant="ghost" icon="regular-clock-counter-clockwise" :loading="query.isFetching.value && from !== null" @click="older">{{ t('wellness.body.older') }}</MpButton>
      <MpList v-if="body.closed.count" class="lg:hidden">
        <MpRow :title="t('wellness.body.closed.title')" :sub="t('wellness.body.closed.count', { n: num(body.closed.count) }, body.closed.count)" icon="regular-check" tone="neutral" :to="{ name: 'body-closed' }" />
      </MpList>
    </template>

    <template v-if="body" #aside>
      <div class="hidden lg:flex flex-col gap-3">
        <BodyOpen :body="body" :quiet="quiet" @close="close" @snooze="snooze" />
        <MpList v-if="body.closed.count">
          <MpRow :title="t('wellness.body.closed.title')" :sub="t('wellness.body.closed.count', { n: num(body.closed.count) }, body.closed.count)" icon="regular-check" tone="neutral" :to="{ name: 'body-closed' }" />
        </MpList>
      </div>
    </template>
  </PageFeed>

  <MpFab v-if="body && !intro" class="lg:hidden" icon="bold-plus" :text="t('wellness.body.add')" :to="{ name: 'body-new' }" />
  <MpSheet v-model:open="filterOpen" :title="t('wellness.body.filter.title')" variant="menu">
    <MpMenuItem v-for="k in DIARY_FILTERS" :key="k" :label="t(`wellness.body.filter.${k}`)" :checked="filter === k" @click="setFilter(k)" />
  </MpSheet>
  <CloseSheet v-if="body" v-model:open="closeOpen" :entry="closing" :today="body.today" :rows="closingRows" />
</template>
