<script setup lang="ts">
import { computed, reactive, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { useRoute, useRouter } from 'vue-router'
import { useInboxMarkMutation, useInboxQuery, usePutRpeMutation, type InboxItem } from '../../api/wellness'
import { MpButton, MpCardNote, MpEmpty, MpList, MpListDate, MpRow, MpSheet, MpSkeleton } from '../../components/ui'
import { closeInbox, inboxSheet, markSeen, openInbox, queuedKeys, quietRoute, readDevice, sheetOrder } from '../../lib/inbox'
import { OutboxRejected } from '../../lib/outbox'
import { outbox, useOutbox } from '../../lib/useOutbox'
import { sportIcon, sportTone } from '../../lib/sport'
import { useTrainingWords } from '../training/shared'
import { useMorningStep } from './body/morning'
import type { SaveOutcome } from './checkin/useCheckinForm'
import InboxActivityCard from './inbox/InboxActivityCard.vue'
import InboxCheckinCard from './inbox/InboxCheckinCard.vue'
import { useInboxAuto } from './inbox/useInboxAuto'

/**
 * Za upis (GET /api/v1/wellness/inbox), mounted once in the app
 * layout: one bottom sheet with everything that waits for the athlete - sessions of the last 48 h
 * with no rating, a gym session with no exercises (the way to its activity, where they are
 * typed), this morning's check-in - each answered inline or skipped.
 *
 * - Opens from Danas ("Za upis: N"), from `?inbox=open | checkin | <key>` (a notification tap),
 *   from openInbox(), and by itself on launch or on a return to the app when something new to this
 *   device waits (inbox/useInboxAuto.ts, rules in lib/inbox.ts `autoOpenVeto`).
 * - The order is fixed when it opens (lib/inbox.ts sheetOrder: the item asked for, then what this
 *   device has not shown, oldest first, at most `rules.cap`) and never re-sorts while open: a card
 *   answered here folds into one line where it stood; one answered on another device says so.
 * - Save writes the data (the rating, the morning) and then the `saved` mark: two outbox writes,
 *   kept and sent later when offline. Preskoči writes the `skipped` mark and is undoable (Vrati
 *   deletes it, the card comes back with what was entered). Close writes nothing.
 * - A saved morning is followed, while an injury or an illness is open and once a day, by the step
 *   that asks about them (/body/morning).
 */
const { t } = useI18n()
const route = useRoute()
const router = useRouter()
const box = useOutbox()
const words = useTrainingWords()
const open = computed({
  get: () => inboxSheet.open,
  set: (v: boolean) => (v ? openInbox(inboxSheet.first) : closeInbox()),
})
const query = useInboxQuery({ enabled: () => inboxSheet.open })
useInboxAuto()
const mark = useInboxMarkMutation()
const step = useMorningStep()
const putRpe = usePutRpeMutation()
const payload = computed(() => query.data.value ?? null)

type Done = { kind: 'saving' | 'saved' | 'queued' | 'skipped' | 'elsewhere'; what?: string }
const shown = ref<InboxItem[]>([])
const overflow = ref(0)
const done = reactive<Record<string, Done>>({})
const busy = reactive<Record<string, boolean>>({})

// ?inbox=open | checkin | <key>: open, then drop the parameter (a reload must not reopen it)
watch(
  () => route.query.inbox,
  (value) => {
    if (typeof value !== 'string' || value === '' || quietRoute(route.path)) return
    openInbox(value === 'open' ? null : value)
    const { inbox: _drop, ...rest } = route.query
    void router.replace({ query: rest })
  },
  { immediate: true },
)

// the order is fixed when the sheet opens with data, and kept until it closes
watch(
  () => [inboxSheet.open, payload.value] as const,
  ([isOpen, p]) => {
    if (!isOpen) {
      shown.value = []
      overflow.value = 0
      for (const k of Object.keys(done)) delete done[k]
      for (const k of Object.keys(busy)) delete busy[k]
      return
    }
    if (!p) return
    if (!shown.value.length) {
      const order = sheetOrder(p, { seen: readDevice().seen, first: inboxSheet.first, queued: queuedKeys(box.entries()) })
      shown.value = order.items
      overflow.value = order.overflow
      markSeen(order.items.map((i) => i.key))
      return
    }
    // a later answer: a card answered elsewhere stays where it is and says so; nothing moves
    const pending = new Set(p.items.map((i) => i.key))
    for (const item of shown.value) {
      if (done[item.key] || busy[item.key] || pending.has(item.key)) continue
      if (item.kind === 'checkin' && !p.checkin.due && !p.checkin.logged && p.checkin.date === item.date && !p.checkin.done) continue
      done[item.key] = { kind: 'elsewhere' }
    }
  },
)

const title = computed(() => t('wellness.inbox.title'))
const subtitle = computed(() => {
  if (!payload.value) return undefined
  const open = shown.value.filter((i) => !done[i.key]).length
  return open ? t('wellness.inbox.waiting', { n: open }, open) : t('wellness.inbox.allDone')
})

function name(item: InboxItem): string {
  return item.kind === 'checkin' ? t('wellness.checkin.title') : words.title(item.activity)
}

async function writeMark(key: string, state: 'saved' | 'skipped' | null): Promise<'sent' | 'queued' | 'failed'> {
  try {
    const r = await mark.mutateAsync({ key, state })
    return r.status
  } catch (e) {
    if (e instanceof OutboxRejected) void outbox().discard(e.entry.id)
    return 'failed'
  }
}

async function saveActivity(item: InboxItem, rating: { rpe: number | null; note: string | null }): Promise<void> {
  if (item.kind !== 'activity') return
  busy[item.key] = true
  done[item.key] = { kind: 'saving' }
  let status: 'sent' | 'queued' = 'sent'
  try {
    const patch: { rpe?: number | null; note?: string | null; version?: number } = {}
    if (rating.rpe !== null) patch.rpe = rating.rpe
    if ((rating.note ?? '') !== (item.have.note ?? '')) patch.note = rating.note
    if (item.have.version) patch.version = item.have.version
    if ('rpe' in patch || 'note' in patch) {
      const r = await putRpe.mutateAsync({ activityId: item.activity.id, patch })
      status = r.status
    }
  } catch (e) {
    if (e instanceof OutboxRejected) void outbox().discard(e.entry.id)
    delete done[item.key]
    busy[item.key] = false
    return
  }
  const m = await writeMark(item.key, 'saved')
  const what = rating.rpe !== null ? t('wellness.inbox.savedRpe', { n: rating.rpe }) : t('wellness.inbox.savedNote')
  done[item.key] = { kind: status === 'queued' || m === 'queued' ? 'queued' : 'saved', what }
  busy[item.key] = false
}

async function saveCheckin(item: InboxItem, outcome: SaveOutcome, answered: number): Promise<void> {
  // the sheet as it was opened and the page under it: what the save was tapped in
  const cards = shown.value
  const here = route.fullPath
  done[item.key] = { kind: 'saving' }
  const m = await writeMark(item.key, 'saved')
  done[item.key] = { kind: outcome === 'queued' || m === 'queued' ? 'queued' : 'saved', what: t('wellness.inbox.savedCheckin', { n: answered }) }
  busy[item.key] = false
  // while an injury or an illness is open, a morning check-in that was written is followed by one
  // more page (a save that changed nothing is not); the sheet steps aside for it and comes back
  // when cards were left in it. Only while this sheet is still the one on screen: an athlete who
  // closed it or went elsewhere meanwhile stays where they are.
  if (outcome === 'nothing' || item.kind !== 'checkin' || item.date !== payload.value?.date) return
  if (!(await step.due()) || !inboxSheet.open || shown.value !== cards || route.fullPath !== here) return
  const left = shown.value.some((i) => i.key !== item.key && !done[i.key])
  closeInbox()
  void router.push({ name: 'body-morning', state: { inbox: left } })
}

async function skip(item: InboxItem): Promise<void> {
  done[item.key] = { kind: 'skipped' }
  await writeMark(item.key, 'skipped')
}

async function undo(item: InboxItem): Promise<void> {
  delete done[item.key]
  await writeMark(item.key, null)
}

/** A card that leads elsewhere (a gym activity, the full check-in) closes the sheet; nothing is written. */
function leave(): void {
  closeInbox()
}

function doneSub(item: InboxItem): string {
  const d = done[item.key]
  if (!d) return ''
  if (d.kind === 'skipped') return t('wellness.inbox.skipped')
  if (d.kind === 'elsewhere') return t('wellness.inbox.elsewhere')
  if (d.kind === 'saving') return t('wellness.inbox.saving')
  if (d.kind === 'queued') return [d.what, t('wellness.status.queuedShort')].filter(Boolean).join(' · ')
  return [t('wellness.inbox.saved'), d.what].filter(Boolean).join(' · ')
}

const backlog = computed(() => payload.value?.backlog ?? null)
const emptyText = computed(() => {
  const p = payload.value
  if (!p) return undefined
  const sessions = t('wellness.inbox.emptyText', { hours: p.rules.window_hours })
  return p.checkin.logged ? `${sessions} ${t('wellness.inbox.emptyMorning')}` : sessions
})
</script>

<template>
  <MpSheet v-model:open="open" :title="title" :subtitle="subtitle" icon="duotone-list-plus" tone="recovery">
    <div class="flex flex-col gap-3">
      <template v-if="!payload">
        <MpSkeleton v-if="query.isPending.value" shape="card" />
        <MpEmpty v-else size="sm" icon="duotone-wifi-slash" tone="recovery" :title="t('wellness.inbox.loadFailed')">
          <template #actions><MpButton variant="secondary" size="sm" icon="regular-arrow-clockwise" @click="query.refetch()">{{ t('common.retry') }}</MpButton></template>
        </MpEmpty>
      </template>
      <MpEmpty v-else-if="!shown.length" size="sm" icon="duotone-check-circle" tone="recovery" :title="t('wellness.inbox.empty')" :text="emptyText" />
      <template v-else>
        <template v-for="item in shown" :key="item.key">
          <MpList v-if="done[item.key]" variant="plain">
            <MpRow
              :title="name(item)"
              :sub="doneSub(item)"
              :icon="item.kind === 'checkin' ? 'duotone-sun-horizon' : sportIcon(item.activity.sport_type)"
              :tone="item.kind === 'checkin' ? 'recovery' : sportTone(item.activity.sport_type)"
              :check="done[item.key]!.kind === 'skipped' ? undefined : true"
            >
              <template v-if="done[item.key]!.kind === 'skipped'" #trailing>
                <MpButton variant="ghost" size="sm" icon="regular-arrow-counter-clockwise" @click="undo(item)">{{ t('wellness.inbox.undo') }}</MpButton>
              </template>
            </MpRow>
          </MpList>
          <!-- kept mounted while folded: Vrati brings the card back with what was entered -->
          <InboxActivityCard
            v-if="item.kind === 'activity'"
            v-show="!done[item.key]"
            :item="item"
            :shown="payload.rules.figures_shown"
            :busy="!!busy[item.key]"
            @save="(r) => saveActivity(item, r)"
            @skip="skip(item)"
            @leave="leave"
          />
          <InboxCheckinCard
            v-else
            v-show="!done[item.key]"
            :item="item"
            @start="busy[item.key] = true"
            @failed="busy[item.key] = false"
            @saved="(o, n) => saveCheckin(item, o, n)"
            @skip="skip(item)"
            @leave="leave"
          />
        </template>
      </template>
      <MpListDate v-if="payload && overflow">{{ t('wellness.inbox.more', { n: overflow }, overflow) }}</MpListDate>
      <MpCardNote v-if="backlog && backlog.count > 0">{{ t('wellness.inbox.backlog', { n: backlog.count, days: backlog.days }, backlog.count) }}</MpCardNote>
    </div>
    <template #footer>
      <MpButton variant="secondary" @click="open = false">{{ t('wellness.inbox.close') }}</MpButton>
    </template>
  </MpSheet>
</template>
