<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import { MpProcessing } from '../../components/ui'
import { useProcessing, useProcessingWords, type ProcessingItem, type ProcessingKind } from './useProcessing'

/**
 * One waiting item's strip (MpProcessing), wired to what the screen processes (provideProcessing):
 * queued (cancel), running (stop), the coach's question with the answer field, failed (retry),
 * and - with `idle` - "Process" itself. A processed item draws nothing.
 */
const props = defineProps<{ kind: ProcessingKind; item: ProcessingItem | null | undefined; variant?: 'inline'; idle?: boolean }>()
const { t } = useI18n()
const processing = useProcessing()
const words = useProcessingWords()
const view = computed(() => processing.viewOf(props.kind, props.item))
const shown = computed(() => view.value.state !== null && (view.value.state !== 'idle' || props.idle))

function act(): void {
  const v = view.value
  if (!props.item) return
  if ((v.state === 'queued' || v.state === 'running') && v.run) void processing.cancel(v.run)
  else void processing.start(props.kind, props.item)
}
function send(answer: string): void {
  if (props.item) void processing.answer(props.kind, props.item, answer)
}
</script>

<template>
  <MpProcessing
    v-if="shown && view.state"
    :state="view.state"
    :variant="variant"
    :text="variant === 'inline' && view.state === 'idle' ? t(`processing.idleShort.${kind}`) : words.text(kind, view)"
    :action-label="words.action(view)"
    :busy="view.busy"
    :question="item?.question"
    :answer-label="t('processing.answer.label')"
    :answer-placeholder="t(`processing.answer.placeholder.${kind}`)"
    :send-label="t('processing.answer.send')"
    @action="act"
    @send="send"
  />
</template>
