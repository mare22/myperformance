<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import type { RouteLocationRaw } from 'vue-router'
import { useBodyQuery, type BodyOpenCard } from '../../../api/wellness'
import { MpCardNote, MpList, MpPage, MpRow, MpSection, MpTopbarButton } from '../../../components/ui'
import { PageTopbar } from '../../../layouts/templates'
import { writtenOn } from '../../../lib/body'
import { num } from '../../../lib/format'
import { cameFromApp, formLink, useLeave } from './leave'
import { bodyIcon, bodyTone, useBodyWords } from './words'

/**
 * "Upis" (/telo/novo): what the athlete is about to write about. What is still open comes first
 * (a tap opens a new row in that record, and each says whether today already has one), then what
 * can be started: an injury, an illness, a note. Each choice opens one full-page form, which ends
 * on the screen this chooser was opened from.
 */
const { t } = useI18n()
const words = useBodyWords()
const leave = useLeave({ name: 'body' })
const body = useBodyQuery()
const open = computed(() => body.data.value?.open ?? [])

/** The chooser stands between the form and the screen it ends on; opened directly, the form takes its place. */
function to(target: Exclude<RouteLocationRaw, string>): RouteLocationRaw {
  return cameFromApp() ? formLink(target, 2) : { ...target, replace: true }
}

function openSub(card: BodyOpenCard): string {
  const data = body.data.value
  const written = !!data && writtenOn(data, card.entry.id, data.today)
  const parts: string[] = []
  if (card.entry.day !== null) parts.push(t('wellness.body.record.day', { n: num(card.entry.day) }))
  parts.push(t(written ? 'wellness.body.record.logged' : 'wellness.body.record.notLogged', { day: t('wellness.body.day.lastToday') }))
  return parts.join(' · ')
}

const fresh = computed(() => [
  { kind: 'povreda', type: 'injury' as const, sub: t('wellness.body.chooser.injurySub') },
  { kind: 'bolest', type: 'illness' as const, sub: t('wellness.body.chooser.illnessSub') },
  { kind: 'beleska', type: 'note' as const, sub: t('wellness.body.chooser.noteSub') },
])
</script>

<template>
  <PageTopbar :title="t('wellness.body.chooser.title')">
    <template #lead><MpTopbarButton icon="regular-x" :label="t('ui.close')" @click="leave.back()" /></template>
  </PageTopbar>
  <MpPage class="min-h-[calc(100dvh-56px)]">
    <div class="flex flex-col gap-3 w-full max-w-[640px] mx-auto">
      <MpSection :title="t('wellness.body.chooser.question')" />
      <MpList v-if="open.length" :title="t('wellness.body.open')">
        <MpRow
          v-for="card in open"
          :key="card.entry.id"
          :title="words.title(card.entry)"
          :sub="openSub(card)"
          :icon="bodyIcon(card.entry.type)"
          :tone="bodyTone(card.entry.type)"
          :to="to({ name: 'body-log', params: { id: card.entry.id } })"
        />
      </MpList>
      <MpList :title="t('wellness.body.chooser.fresh')">
        <MpRow
          v-for="item in fresh"
          :key="item.kind"
          :title="words.type(item.type)"
          :sub="item.sub"
          :icon="bodyIcon(item.type)"
          :tone="bodyTone(item.type)"
          :to="to({ name: 'body-new-entry', params: { kind: item.kind } })"
        />
      </MpList>
      <MpCardNote>{{ t('wellness.body.chooser.note') }}</MpCardNote>
    </div>
  </MpPage>
</template>
