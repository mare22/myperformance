<script setup lang="ts">
import { useId } from 'vue'
import MpIcon from './MpIcon.vue'
import MpIconTile from './MpIconTile.vue'
import MpStatus from './MpStatus.vue'
import type { IconName } from './icons'
import type { ProposalChange, Tone } from './types'

/**
 * theme: `.mp-proposal` (chat.css) - a plan change the coach proposed, inside its answer: the head
 * (icon tile, title with a sub line, a status), the summary, the diff (one row per change: the
 * operation, the subject, the old value struck, an arrow, the new one; `problem` marks a change the
 * plan has moved away from), `notes` ("Zašto", "Odustaješ od"), then slot `actions` (Prihvati /
 * Odbij) or, once decided, slot `result`. Nothing changes until the athlete taps Prihvati.
 */
defineProps<{
  title: string
  sub?: string
  icon?: IconName
  tone?: Tone
  state?: 'pending' | 'accepted' | 'rejected' | 'superseded'
  status?: { label: string; tone?: Exclude<Tone, 'danger' | 'worse'> }
  summary?: string
  changes: ProposalChange[]
  notes?: Array<{ label: string; text: string }>
}>()
const titleId = `proposal-${useId()}`
</script>

<template>
  <section class="mp-proposal" :data-state="state" :aria-labelledby="titleId">
    <header class="mp-proposal__head">
      <MpIconTile :icon="icon ?? 'duotone-calendar-dots'" :tone="tone ?? 'coach'" size="sm" />
      <h4 :id="titleId" class="mp-proposal__title">{{ title }}<small v-if="sub">{{ sub }}</small></h4>
      <MpStatus v-if="status" :tone="status.tone" size="sm">{{ status.label }}</MpStatus>
    </header>
    <p v-if="summary" class="mp-proposal__text">{{ summary }}</p>
    <ol v-if="changes.length" class="mp-proposal__changes">
      <li v-for="c in changes" :key="c.key" class="mp-proposal__change" :data-problem="c.problem ? '' : undefined">
        <span class="mp-proposal__op">{{ c.op }}</span>
        <span class="mp-proposal__diff">
          <span v-if="c.subject" class="mp-proposal__before">{{ c.subject }}</span>
          <span v-if="c.from" class="mp-proposal__before" data-struck>{{ c.from }}</span>
          <MpIcon v-if="(c.subject || c.from) && c.to" name="regular-arrow-right" />
          <span v-if="c.to" class="mp-proposal__after">{{ c.to }}</span>
        </span>
        <span v-if="c.problem" class="mp-proposal__problem">{{ c.problem }}</span>
      </li>
    </ol>
    <p v-for="n in notes ?? []" :key="n.label" class="mp-proposal__text"><b>{{ n.label }}</b> {{ n.text }}</p>
    <div v-if="$slots.actions" class="mp-proposal__actions"><slot name="actions" /></div>
    <div v-if="$slots.result" class="mp-proposal__result" role="status"><slot name="result" /></div>
  </section>
</template>
