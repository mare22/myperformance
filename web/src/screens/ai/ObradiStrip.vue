<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import { MpObradi } from '../../components/ui'
import { useObradi, useObradiWords, type ObradiItem, type ObradiKind } from './useObradi'

/**
 * One waiting item's Obradi strip (MpObradi), wired to the screen's Obradi (provideObradi):
 * queued (cancel), running (stop), the coach's question with the answer field, failed (retry),
 * and - with `idle` - "Obradi" itself. A processed item draws nothing.
 */
const props = defineProps<{ kind: ObradiKind; item: ObradiItem | null | undefined; variant?: 'inline'; idle?: boolean }>()
const { t } = useI18n()
const obradi = useObradi()
const words = useObradiWords()
const view = computed(() => obradi.viewOf(props.kind, props.item))
const shown = computed(() => view.value.state !== null && (view.value.state !== 'idle' || props.idle))

function act(): void {
  const v = view.value
  if (!props.item) return
  if ((v.state === 'queued' || v.state === 'running') && v.run) void obradi.cancel(v.run)
  else void obradi.start(props.kind, props.item)
}
function send(answer: string): void {
  if (props.item) void obradi.answer(props.kind, props.item, answer)
}
</script>

<template>
  <MpObradi
    v-if="shown && view.state"
    :state="view.state"
    :variant="variant"
    :text="variant === 'inline' && view.state === 'idle' ? t(`obradi.idleShort.${kind}`) : words.text(kind, view)"
    :action-label="words.action(view)"
    :busy="view.busy"
    :question="item?.question"
    :answer-label="t('obradi.answer.label')"
    :answer-placeholder="t(`obradi.answer.placeholder.${kind}`)"
    :send-label="t('obradi.answer.send')"
    @action="act"
    @send="send"
  />
</template>
