<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import MpButton from './MpButton.vue'
import MpIcon from './MpIcon.vue'
import MpSpinner from './MpSpinner.vue'
import type { IconName } from './icons'

/**
 * theme: `.mp-processing` (chat.css) - the coach processing one waiting sentence (a meal to cost, a
 * gym session to parse) where it stands. `state`: `idle` (a short line + "Process", soft in the
 * coach's tone), `queued` (its place in line), `running` (coach text, spinner, a slow light along
 * the bottom edge), `needs_input` (a form: the coach's `question`, the athlete's answer in mono,
 * send - emits `send` with the trimmed text), `failed` (the reason in words, watch tone, a retry).
 * `variant="inline"`: no box, the foot of the row above it (a meal row, a list row).
 * `actionLabel` draws the strip's one button (emits `action`); `busy` puts it (or send) in its
 * loading state. Text comes through `text` or the default slot (for a `<b>` inside).
 */
const props = withDefaults(
  defineProps<{
    state: 'idle' | 'queued' | 'running' | 'needs_input' | 'failed'
    variant?: 'inline'
    text?: string
    actionLabel?: string
    actionIcon?: IconName
    busy?: boolean
    /** needs_input */
    question?: string | null
    answerLabel?: string
    answerPlaceholder?: string
    sendLabel?: string
    /** a 500-character answer at most (the API's limit) */
    maxlength?: number
  }>(),
  { maxlength: 500 },
)
const emit = defineEmits<{ action: []; send: [answer: string] }>()

const answer = ref('')
watch(
  () => props.question,
  () => (answer.value = ''),
)
const ready = computed(() => answer.value.trim() !== '' && !props.busy)
function submit(): void {
  if (!ready.value) return
  emit('send', answer.value.trim())
}

const icon = computed<IconName | null>(() =>
  props.state === 'queued' ? 'regular-clock' : props.state === 'failed' ? 'regular-warning-circle' : props.state === 'idle' ? 'duotone-chat-circle-dots' : null,
)
const buttonIcon = computed<IconName | undefined>(() => props.actionIcon ?? (props.state === 'idle' ? 'regular-chat-circle-dots' : props.state === 'failed' ? 'regular-arrow-clockwise' : undefined))
</script>

<template>
  <form v-if="state === 'needs_input'" class="mp-processing" data-state="needs_input" :data-variant="variant" @submit.prevent="submit">
    <p class="mp-processing__question"><MpIcon name="duotone-chat-circle-dots" /><span>{{ question }}</span></p>
    <div class="mp-processing__answer">
      <input
        v-model="answer"
        class="mp-input mp-mono"
        data-size="sm"
        type="text"
        enterkeyhint="send"
        autocomplete="off"
        :maxlength="maxlength"
        :aria-label="answerLabel"
        :placeholder="answerPlaceholder"
        :disabled="busy"
      />
      <MpButton type="submit" variant="soft" tone="coach" size="sm" icon="bold-paper-plane-right" :loading="busy" :disabled="!ready">{{ sendLabel }}</MpButton>
    </div>
  </form>
  <div v-else class="mp-processing" :data-state="state" :data-variant="variant" :role="state === 'idle' ? undefined : 'status'" :aria-busy="state === 'running' ? 'true' : undefined">
    <span v-if="state === 'running'" class="mp-processing__icon"><MpSpinner size="sm" /></span>
    <span v-else-if="icon && variant !== 'inline'" class="mp-processing__icon"><MpIcon :name="icon" /></span>
    <span v-else-if="icon && state !== 'idle'" class="mp-processing__icon"><MpIcon :name="icon" /></span>
    <span class="mp-processing__text"><slot>{{ text }}</slot></span>
    <MpButton v-if="actionLabel" :variant="state === 'idle' ? 'soft' : 'ghost'" :tone="state === 'idle' ? 'coach' : undefined" size="sm" :icon="buttonIcon" :loading="busy" @click="emit('action')">{{ actionLabel }}</MpButton>
  </div>
</template>
