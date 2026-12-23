<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import type { BodyOpenCard, BodyPayload } from '../../../api/wellness'
import { MpButton, MpCardNote, MpEmpty, MpSection } from '../../../components/ui'
import { nothingYet } from '../../../lib/body'
import { num } from '../../../lib/format'
import { formLink } from './leave'
import OpenCard from './OpenCard.vue'
import { bodyIcon, bodyTone } from './words'

/**
 * The head of the Body page: "Još traje", every open injury and illness as a card, or, while
 * nothing is open and nothing was ever written, the page introducing itself with the three things
 * that can be started. The page draws it at the top on a phone and in the side column from
 * 1024 px, so it holds no state: a card's buttons are passed on.
 */
const props = defineProps<{ body: BodyPayload; quiet: Set<number> }>()
const emit = defineEmits<{ close: [card: BodyOpenCard]; snooze: [card: BodyOpenCard] }>()
const { t } = useI18n()
const intro = computed(() => nothingYet(props.body))
const asking = computed(() => props.body.open.some((card) => card.ask && !props.quiet.has(card.entry.id)))
</script>

<template>
  <MpEmpty v-if="intro" variant="card" :tone="bodyTone('injury')" :icon="bodyIcon('injury')" :title="t('wellness.body.intro.title')" :text="t('wellness.body.intro.text')">
    <template #actions>
      <div class="flex flex-col gap-2 w-full">
        <MpButton variant="primary" block :to="formLink({ name: 'body-new-entry', params: { kind: 'povreda' } })">{{ t('wellness.body.intro.injury') }}</MpButton>
        <MpButton variant="secondary" block :to="formLink({ name: 'body-new-entry', params: { kind: 'bolest' } })">{{ t('wellness.body.intro.illness') }}</MpButton>
        <MpButton variant="secondary" block :to="formLink({ name: 'body-new-entry', params: { kind: 'beleska' } })">{{ t('wellness.body.intro.note') }}</MpButton>
      </div>
    </template>
  </MpEmpty>
  <template v-else-if="body.open.length">
    <MpSection size="sm" :eyebrow="`${t('wellness.body.open')} · ${num(body.open.length)}`" />
    <OpenCard
      v-for="card in body.open"
      :key="card.entry.id"
      :card="card"
      :today="body.today"
      :scale="body.scale"
      :rules="body.ask"
      :quiet="quiet.has(card.entry.id)"
      @close="emit('close', card)"
      @snooze="emit('snooze', card)"
    />
    <MpCardNote v-if="asking">{{ t('wellness.body.ask.note') }}</MpCardNote>
  </template>
</template>
