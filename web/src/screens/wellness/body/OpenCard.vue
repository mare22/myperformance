<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import type { BodyOpenCard, BodyPayload } from '../../../api/wellness'
import { MpButton, MpCard, MpCardNote, MpDaybars, MpDivider, MpList, MpRow } from '../../../components/ui'
import { seriesBars, stretchStart } from '../../../lib/body'
import { dateWeekday, num } from '../../../lib/format'
import { formLink } from './leave'
import { bodyIcon, bodyTone, useBodyWords } from './words'

/**
 * One open injury or illness on the Body page: what it is and which day it is on, its newest
 * rating with the day it is from (a dash while nothing was rated: unknown, not zero), and one bar
 * a day for the last two weeks (a dot for a day without a rating, a thin line for a recorded 0, a
 * dashed slot for today while today has none). The day count is of the stretch the record is in
 * (since it last came back), and "since …" beside the bars is that stretch's first day. The header
 * is the doorway to the record's page.
 *
 * When the API says so (`ask`) the card asks whether it is over, with the numbers the API sent:
 * after days without a row it offers a new row, the closing, or to be asked again later; after
 * rated days at 0 it offers to keep watching or the closing. Nothing here closes a record: the
 * card only tells the page which button was tapped.
 */
const props = defineProps<{
  card: BodyOpenCard
  today: string
  scale: BodyPayload['scale']
  rules: BodyPayload['ask']
  /** the question was just put off on this device: the answer that says so is still on its way */
  quiet?: boolean
}>()
const emit = defineEmits<{ close: []; snooze: [] }>()
const { t } = useI18n()
const words = useBodyWords()

const entry = computed(() => props.card.entry)
const title = computed(() => words.title(entry.value))
const bars = computed(() => seriesBars(props.card.series, { today: props.today }))
const ask = computed(() => (props.quiet ? null : props.card.ask))
const question = computed(() => {
  if (ask.value === 'silent') return t('wellness.body.ask.silent', { n: num(props.card.quiet_days) }, props.card.quiet_days)
  if (ask.value === 'painfree') return t('wellness.body.ask.painfree', { n: num(props.rules.painfree_days) }, props.rules.painfree_days)
  return null
})
</script>

<template>
  <MpCard>
    <MpList>
      <MpRow
        :title="title"
        :sub="words.sub(entry)"
        :icon="bodyIcon(entry.type)"
        :tone="bodyTone(entry.type)"
        :trailing="entry.last ? num(entry.last.rating) : null"
        :trailing-unit="t('wellness.body.record.of', { max: num(scale.max) })"
        :trailing-sub="entry.last ? words.day(entry.last.date, today) : t('wellness.body.record.noRating')"
        :to="{ name: 'body-entry', params: { id: entry.id } }"
      />
    </MpList>
    <div class="flex items-end justify-between gap-3">
      <MpDaybars class="flex-1" :days="bars" :label="words.bars(title, card.series, today)" :max="scale.max" :tone="bodyTone(entry.type)" />
      <MpCardNote>{{ t('wellness.body.record.since', { date: dateWeekday(stretchStart(entry, today)) }) }}</MpCardNote>
    </div>
    <template v-if="question">
      <MpDivider />
      <MpCardNote lead>{{ question }}</MpCardNote>
      <div class="flex gap-2">
        <MpButton v-if="ask === 'silent'" class="flex-1" variant="secondary" :to="formLink({ name: 'body-log', params: { id: entry.id } })">{{ t('wellness.body.ask.log') }}</MpButton>
        <MpButton v-else class="flex-1" variant="secondary" @click="emit('snooze')">{{ t('wellness.body.ask.keep') }}</MpButton>
        <MpButton class="flex-1" variant="primary" @click="emit('close')">{{ t('wellness.body.ask.over') }}</MpButton>
      </div>
      <MpButton v-if="ask === 'silent'" class="self-center" variant="ghost" size="sm" @click="emit('snooze')">
        {{ t('wellness.body.ask.later', { n: num(rules.snooze_days) }, rules.snooze_days) }}
      </MpButton>
    </template>
  </MpCard>
</template>
