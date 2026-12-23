<script setup lang="ts">
import { onBeforeUnmount, onMounted, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import MpButton from './MpButton.vue'
import MpIcon from './MpIcon.vue'

/**
 * theme: `.mp-composer` (chat.css) - the message field, sticky above the tab bar; the send button is
 * the one primary. `loading` turns send into stop (emits `stop`); send is disabled while empty.
 * `context` shows what the question is about (emits `clearContext`); `hint` the line under it;
 * `picker` puts the model picker beside the hint (`.mp-composer__meta`, `.mp-composer__model`;
 * emits `picker`). `disabled`:
 * the field takes nothing (no AI set up). Enter sends where there is a keyboard and a fine pointer
 * (Shift+Enter is a new line); on a phone Enter is a new line and the button sends.
 * Its height goes on the root as `--composer-h`, for what stays in sight right above it. Exposes
 * `focus()`.
 */
const props = defineProps<{
  placeholder?: string
  label?: string
  context?: string
  hint?: string
  loading?: boolean
  attach?: boolean
  disabled?: boolean
  maxlength?: number
  /** the model picker's text: the model and how long it thinks ("Sonnet 5.5 · srednje") */
  picker?: string
  /** the picker's accessible name */
  pickerLabel?: string
}>()
const text = defineModel<string>({ default: '' })
const emit = defineEmits<{ send: [text: string]; stop: []; attach: []; clearContext: []; picker: [] }>()
const { t } = useI18n()
const input = ref<HTMLTextAreaElement | null>(null)

function submit(): void {
  if (props.loading) emit('stop')
  else if (!props.disabled && text.value.trim()) emit('send', text.value.trim())
}
function enterSends(): boolean {
  return typeof window !== 'undefined' && 'matchMedia' in window && window.matchMedia('(hover: hover) and (pointer: fine)').matches
}
function onKey(event: KeyboardEvent): void {
  if (event.key === 'Enter' && !event.shiftKey && !event.isComposing && enterSends()) {
    event.preventDefault()
    // while an answer is being written Enter does not stop it: only the button does
    if (!props.loading) submit()
  }
}
const form = ref<HTMLElement | null>(null)
let observer: ResizeObserver | null = null
onMounted(() => {
  if (!form.value || typeof ResizeObserver === 'undefined') return
  observer = new ResizeObserver(() => document.documentElement.style.setProperty('--composer-h', `${form.value?.offsetHeight ?? 0}px`))
  observer.observe(form.value)
})
onBeforeUnmount(() => {
  observer?.disconnect()
  document.documentElement.style.removeProperty('--composer-h')
})
defineExpose({ focus: (options?: FocusOptions) => input.value?.focus(options) })
</script>

<template>
  <form ref="form" class="mp-composer" :data-state="loading ? 'loading' : undefined" @submit.prevent="submit">
    <div v-if="context" class="mp-composer__context">
      <MpIcon name="regular-link" />{{ context }}
      <MpButton variant="ghost" size="sm" icon="regular-x" :label="t('ui.chat.removeContext')" @click="emit('clearContext')" />
    </div>
    <button v-if="attach" class="mp-composer__btn" type="button" :aria-label="t('ui.chat.attach')" :disabled="disabled" @click="emit('attach')"><MpIcon name="regular-paperclip" /></button>
    <div class="mp-composer__field">
      <textarea ref="input" v-model="text" class="mp-composer__input" rows="1" :placeholder="placeholder" :aria-label="label ?? placeholder" :disabled="disabled" :maxlength="maxlength" enterkeyhint="enter" @keydown="onKey" />
    </div>
    <button class="mp-composer__btn mp-composer__send" type="submit" :aria-label="loading ? t('ui.chat.stop') : t('ui.chat.send')" :disabled="!loading && (disabled || !text.trim())">
      <MpIcon :name="loading ? 'fill-stop' : 'bold-paper-plane-right'" />
    </button>
    <div v-if="picker" class="mp-composer__meta">
      <button class="mp-composer__model" type="button" aria-haspopup="dialog" :aria-label="pickerLabel" @click="emit('picker')">{{ picker }}<MpIcon name="regular-caret-down" /></button>
      <span v-if="hint" class="mp-composer__hint">{{ hint }}</span>
    </div>
    <span v-else-if="hint" class="mp-composer__hint">{{ hint }}</span>
  </form>
</template>
