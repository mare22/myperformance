<script setup lang="ts">
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { useRoute, useRouter } from 'vue-router'
import { useCheckinQuery, useJournalQuery, type JournalEntry, type JournalType } from '../../api/wellness'
import { MpButton, MpCard, MpChip, MpEmpty, MpFab, MpKpi, MpList, MpRow, MpSkeleton, MpSkeletonRow, MpSpark, MpSubbar } from '../../components/ui'
import { PageFeed } from '../../layouts/templates'
import { date as shortDate, dateFull, dateLong, dateWeekday, hoursMinutes, isoDay, kg, monthYear, num, toDate } from '../../lib/format'
import CheckinSummary from './checkin/CheckinSummary.vue'
import JournalSheet from './journal/JournalSheet.vue'
import { isNiggle, journalIcon, journalTone, JOURNAL_TYPES, useJournalWords } from './journal/journal'

/**
 * Telo (/telo): the body's journal - injuries, illnesses, notes and
 * weights, by month, filtered by type (`?type=`), each added, edited and deleted in one sheet.
 * Today first: this morning's check-in in one row (a doorway to /checkin), then what is still open
 * (an injury or illness not marked over, however old: a niggle never falls off the screen), then
 * the entries of the last 180 days, newest first ("Starije" reaches further back). From 1024 px
 * the morning, what is open and the weight's line sit in the side column. `/telo/:date` is one day:
 * that morning against its 30 days and that day's entries. Three stores, never merged: the
 * check-in, the session ratings (on each activity) and this journal.
 */
const props = defineProps<{ date?: string }>()
const { t } = useI18n()
const route = useRoute()
const router = useRouter()
const words = useJournalWords()

const typeFilter = computed<JournalType | null>(() => {
  const v = route.query.type
  return typeof v === 'string' && (JOURNAL_TYPES as string[]).includes(v) ? (v as JournalType) : null
})
function setType(type: JournalType | null): void {
  void router.replace({ query: { ...route.query, type: type ?? undefined } })
}

const from = ref<string | null>(null)
const journal = useJournalQuery(() => (props.date ? { from: props.date, to: props.date } : { type: typeFilter.value, from: from.value }))
const openQuery = useJournalQuery(() => (props.date ? { open: true, to: props.date } : { open: true }))
const weights = useJournalQuery(() => (props.date ? { type: 'weight', to: props.date } : { type: 'weight' }))
const checkin = useCheckinQuery(() => props.date ?? null)

const data = computed(() => journal.data.value ?? null)
const today = computed(() => data.value?.today ?? checkin.data.value?.today ?? isoDay(new Date()))
const sites = computed(() => checkin.data.value?.registry.soreness_sites ?? [])

/** Unresolved injuries and illnesses, the oldest first (in the window and from before it). */
const niggles = computed<JournalEntry[]>(() => {
  const o = openQuery.data.value
  if (!o) return []
  const seen = new Set<number>()
  return [...o.entries, ...o.open_before]
    .filter((e) => isNiggle(e) && !e.resolved && !seen.has(e.id) && !!seen.add(e.id))
    .sort((a, b) => a.date.localeCompare(b.date))
})

function capital(text: string): string {
  return text ? text.charAt(0).toLocaleUpperCase() + text.slice(1) : text
}
/** The entries by month, newest first; each row leads with its day. */
const months = computed(() => {
  const out: { key: string; label: string; entries: JournalEntry[] }[] = []
  for (const e of data.value?.entries ?? []) {
    const key = e.date.slice(0, 7)
    const last = out[out.length - 1]
    if (last && last.key === key) last.entries.push(e)
    else out.push({ key, label: capital(monthYear(`${key}-01`)), entries: [e] })
  }
  return out
})
function dayLabel(d: string): string {
  if (d === today.value) return t('wellness.journal.today')
  return toDate(d)?.getFullYear() === toDate(today.value)?.getFullYear() ? dateWeekday(d) : dateLong(d)
}

function older(): void {
  const d = toDate(data.value?.from ?? null)
  if (!d) return
  d.setDate(d.getDate() - 180)
  from.value = isoDay(d)
}

const sheetOpen = ref(false)
const editing = ref<JournalEntry | null>(null)
function add(): void {
  editing.value = null
  sheetOpen.value = true
}
function edit(e: JournalEntry): void {
  editing.value = e
  sheetOpen.value = true
}

const morning = computed(() => checkin.data.value ?? null)
const morningSub = computed(() => {
  const m = morning.value
  if (!m) return undefined
  const r = m.record
  if (!r) return m.is_today ? t('wellness.body.checkinOpen') : t('wellness.body.checkinNone')
  const parts = [t('wellness.checkin.answered', { answered: r.answered, of: r.of })]
  if (r.sleep_s !== null) parts.push(t('wellness.body.sleep', { time: hoursMinutes(r.sleep_s) }))
  if (r.resting_hr !== null) parts.push(t('wellness.body.hr', { hr: num(r.resting_hr) }))
  return parts.join(' · ')
})
const composite = computed(() => morning.value?.record?.composite ?? null)

/** The weights of the window, oldest first: the latest as the number, the change since the first described, never judged. */
const weight = computed(() => {
  const rows = (weights.data.value?.entries ?? []).filter((e) => e.type === 'weight' && e.value !== null).slice().reverse()
  if (!rows.length) return null
  const first = rows[0]!
  const last = rows[rows.length - 1]!
  return {
    value: kg(last.value),
    values: rows.map((e) => e.value),
    sub: t('wellness.body.weightSub', { date: shortDate(last.date), n: rows.length }, rows.length),
    delta: rows.length > 1 ? { change: last.value! - first.value!, better: 'none' as const, format: (a: number) => `${kg(a)} kg`, base: t('wellness.body.weightBase', { date: shortDate(first.date) }) } : undefined,
  }
})
const windowText = computed(() => (data.value && !props.date ? t('wellness.body.window', { from: dateLong(data.value.from) }) : undefined))
</script>

<template>
  <PageFeed
    :title="date ? t('wellness.body.dayTitle') : t('wellness.body.title')"
    :sub="date ? dateFull(date) : undefined"
    :back="date ? { name: 'body' } : undefined"
    :eyebrow="t('wellness.body.eyebrow')"
    eyebrow-tone="recovery"
    :heading="date ? capital(dateFull(date)) : t('wellness.body.title')"
    :window="windowText"
  >
    <template #header-actions>
      <MpButton variant="primary" icon="bold-plus" @click="add">{{ t('wellness.journal.add') }}</MpButton>
    </template>

    <template v-if="!date" #filters>
      <MpSubbar>
        <MpChip :pressed="typeFilter === null" @click="setType(null)">{{ t('wellness.body.all') }}</MpChip>
        <MpChip v-for="k in JOURNAL_TYPES" :key="k" :pressed="typeFilter === k" @click="setType(typeFilter === k ? null : k)">
          {{ t(`wellness.type.${k}`) }}
        </MpChip>
      </MpSubbar>
    </template>

    <!-- phone: today first (this morning, what is still open); from 1024 px they sit in the side column -->
    <div class="flex flex-col gap-3 lg:hidden">
      <template v-if="date">
        <CheckinSummary v-if="morning?.record" :payload="morning" />
        <MpList v-else-if="morning">
          <MpRow :title="t('wellness.checkin.title')" :sub="morningSub" icon="duotone-sun-horizon" tone="recovery" :to="{ name: 'checkin', query: { date } }" />
        </MpList>
      </template>
      <MpList v-else-if="morning">
        <MpRow
          :title="t('wellness.body.thisMorning')"
          :sub="morningSub"
          icon="duotone-sun-horizon"
          tone="recovery"
          :trailing="composite !== null ? num(composite) : undefined"
          :trailing-sub="composite !== null ? t('wellness.body.composite', { max: morning.registry.composite.max }) : undefined"
          :to="{ name: 'checkin' }"
        />
      </MpList>
      <MpList v-if="niggles.length" :title="t('wellness.body.open')" :count="niggles.length">
        <MpRow v-for="e in niggles" :key="e.id" as="button" :title="words.title(e)" :sub="words.sub(e, today)" :icon="journalIcon(e.type)" :tone="journalTone(e.type)" @click="edit(e)" />
      </MpList>
    </div>

    <template v-if="journal.isPending.value">
      <MpSkeleton shape="card" />
      <MpSkeletonRow />
      <MpSkeletonRow />
    </template>
    <MpEmpty v-else-if="!data" variant="card" tone="recovery" icon="duotone-wifi-slash" :title="t('wellness.error')">
      <template #actions><MpButton variant="secondary" icon="regular-arrow-clockwise" @click="journal.refetch()">{{ t('common.retry') }}</MpButton></template>
    </MpEmpty>
    <MpEmpty
      v-else-if="!months.length"
      variant="card"
      tone="recovery"
      icon="duotone-notebook"
      :title="date ? t('wellness.body.noEntriesDay') : typeFilter ? t('wellness.body.noEntriesType', { type: t(`wellness.type.${typeFilter}`) }) : t('wellness.body.noEntries')"
      :text="date ? undefined : t('wellness.body.noEntriesText')"
    >
      <template #actions><MpButton variant="secondary" icon="regular-plus" @click="add">{{ t('wellness.journal.add') }}</MpButton></template>
    </MpEmpty>
    <template v-else>
      <MpList v-for="m in months" :key="m.key" :title="date ? undefined : m.label" :count="date ? undefined : m.entries.length">
        <MpRow
          v-for="e in m.entries"
          :key="e.id"
          as="button"
          :title="words.title(e)"
          :sub="words.sub(e, today, date ? undefined : dayLabel(e.date))"
          :icon="journalIcon(e.type)"
          :tone="journalTone(e.type)"
          :trailing="words.value(e)"
          :trailing-unit="e.type === 'weight' ? 'kg' : undefined"
          @click="edit(e)"
        />
      </MpList>
      <MpButton v-if="!date" variant="ghost" icon="regular-clock-counter-clockwise" class="self-center" :loading="journal.isFetching.value" @click="older">{{ t('wellness.body.older') }}</MpButton>
    </template>

    <template #aside>
      <div class="hidden lg:flex flex-col gap-4">
        <CheckinSummary v-if="date && morning?.record" :payload="morning" />
        <MpCard v-else-if="morning" :title="date ? t('wellness.checkin.title') : t('wellness.body.thisMorning')" icon="duotone-sun-horizon" tone="recovery" :to="{ name: 'checkin', query: date ? { date } : {} }">
          <MpKpi
            v-if="composite !== null"
            size="sm"
            variant="plain"
            :label="t('wellness.checkin.summary.composite')"
            :value="num(composite)"
            :unit="`/ ${morning.registry.composite.max}`"
            tone="recovery"
            :sub="morningSub"
          />
          <MpKpi
            v-else
            size="sm"
            variant="plain"
            :label="t('wellness.checkin.summary.answered')"
            :value="morning.record ? num(morning.record.answered) : null"
            :unit="morning.record ? t('wellness.checkin.summary.of', { of: morning.record.of }) : undefined"
            tone="recovery"
            :sub="morningSub"
          />
        </MpCard>
        <MpList v-if="niggles.length" :title="t('wellness.body.open')" :count="niggles.length">
          <MpRow v-for="e in niggles" :key="e.id" as="button" :title="words.title(e)" :sub="words.sub(e, today)" :icon="journalIcon(e.type)" :tone="journalTone(e.type)" @click="edit(e)" />
        </MpList>
      </div>
      <MpCard v-if="weight" :title="t('wellness.type.weight')" icon="duotone-scales" tone="weight" :window="t('wellness.body.weightWindow')">
        <MpKpi size="sm" variant="plain" :label="t('wellness.body.weightLast')" :value="weight.value" unit="kg" tone="weight" :delta="weight.delta" :sub="weight.sub">
          <template #spark><MpSpark :values="weight.values" :label="t('wellness.type.weight')" tone="weight" /></template>
        </MpKpi>
      </MpCard>
    </template>

    <MpFab class="lg:hidden" icon="bold-plus" :text="t('wellness.journal.addShort')" @click="add" />
    <JournalSheet v-model:open="sheetOpen" :entry="editing" :type="typeFilter" :today="today" :sites="sites" />
  </PageFeed>
</template>
