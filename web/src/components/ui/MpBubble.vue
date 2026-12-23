<script setup lang="ts">
import { bool } from './types'
import { useI18n } from 'vue-i18n'
import MpIcon from './MpIcon.vue'
import MpIconTile from './MpIconTile.vue'
import type { IconName } from './icons'
import type { Tone } from './types'

/**
 * theme: `.mp-bubble` (chat.css) - one message. `role="user"`: right, the athlete's own words in mono,
 * an attachment row. `role="coach"`: left, the chat-circle avatar (never a sparkle), name and time,
 * slot `tools` (MpToolChips: what it read), the body (slot; `<span data-tone>` colours a quoted
 * figure, or an MpMarkdown), slot `typing`, an optional chart (slot `chart` with `chartTitle`), a
 * notice of missing data (`notice`), sources, slot `after` (proposals, buttons) and the answer
 * actions (`actions`: all four, or the list to show; emits `act` with copy | up | down | retry).
 * `error` marks a failed answer; `busy` an answer still being written.
 */
const props = defineProps<{
  role: 'user' | 'coach'
  name?: string
  time?: string
  attachment?: string
  chartTitle?: string
  chartWindow?: string
  chartIcon?: IconName
  chartTone?: Tone
  notice?: { title: string; text: string; tone?: Tone }
  sources?: Array<{ label: string; icon?: IconName; href?: string }>
  sourcesLabel?: string
  actions?: boolean | Array<'copy' | 'up' | 'down' | 'retry'>
  rated?: 'up' | 'down'
  error?: boolean
  busy?: boolean
  /** the retry action's name ("Ponovi odgovor") */
  retryLabel?: string
}>()
const emit = defineEmits<{ act: [what: 'copy' | 'up' | 'down' | 'retry'] }>()
const { t } = useI18n()
const shows = (what: 'copy' | 'up' | 'down' | 'retry') => props.actions === true || (Array.isArray(props.actions) && props.actions.includes(what))
</script>

<template>
  <article v-if="role === 'user'" class="mp-bubble" data-role="user">
    <div class="mp-bubble__body"><slot /></div>
    <span v-if="attachment" class="mp-bubble__attach"><MpIcon name="regular-image-square" />{{ attachment }}</span>
    <span v-if="time" class="mp-bubble__time">{{ time }}</span>
  </article>
  <article v-else class="mp-bubble" data-role="coach" :data-state="error ? 'error' : undefined" :aria-busy="busy ? 'true' : undefined">
    <span class="mp-bubble__avatar"><MpIcon name="duotone-chat-circle-dots" /></span>
    <div class="mp-bubble__content">
      <span class="mp-bubble__name">{{ name ?? t('ui.coach') }}<template v-if="time">&nbsp;<span class="mp-bubble__time">{{ time }}</span></template></span>
      <slot name="tools" />
      <div v-if="$slots.default" class="mp-bubble__body"><slot /></div>
      <slot name="typing" />
      <div v-if="$slots.chart" class="mp-bubble__chart">
        <div class="mp-bubble__chart-head"><MpIconTile v-if="chartIcon" :icon="chartIcon" :tone="chartTone" size="sm" />{{ chartTitle }}<span v-if="chartWindow" class="mp-card__window">{{ chartWindow }}</span></div>
        <div class="mp-bubble__chart-area"><slot name="chart" /></div>
      </div>
      <div v-if="notice" class="mp-bubble__notice" :data-tone="notice.tone ?? 'watch'"><MpIcon name="regular-info" /><span><b>{{ notice.title }}</b> {{ notice.text }}</span></div>
      <div v-if="sources?.length" class="mp-bubble__sources">
        {{ sourcesLabel ?? t('ui.source') }}
        <a v-for="source in sources" :key="source.label" class="mp-bubble__source" :href="source.href ?? '#'"><MpIcon v-if="source.icon" :name="source.icon" />{{ source.label }}</a>
      </div>
      <slot name="after" />
      <div v-if="actions && (actions === true || actions.length)" class="mp-bubble__actions">
        <button v-if="shows('copy')" class="mp-bubble__action" type="button" :aria-label="t('ui.chat.copy')" @click="emit('act', 'copy')"><MpIcon name="regular-copy" /></button>
        <button v-if="shows('up')" class="mp-bubble__action" type="button" :aria-label="t('ui.chat.good')" :aria-pressed="bool(rated === 'up')" @click="emit('act', 'up')"><MpIcon name="regular-thumbs-up" /></button>
        <button v-if="shows('down')" class="mp-bubble__action" type="button" :aria-label="t('ui.chat.bad')" :aria-pressed="bool(rated === 'down')" @click="emit('act', 'down')"><MpIcon name="regular-thumbs-down" /></button>
        <button v-if="shows('retry')" class="mp-bubble__action" type="button" :aria-label="retryLabel ?? t('ui.chat.retry')" @click="emit('act', 'retry')"><MpIcon name="regular-arrow-clockwise" /></button>
      </div>
    </div>
  </article>
</template>
