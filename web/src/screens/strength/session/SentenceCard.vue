<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import type { SessionHeader } from '../../../api/strength'
import { MpBadge, MpButton, MpCard, MpCardNote, MpField, MpInput } from '../../../components/ui'
import ObradiStrip from '../../ai/ObradiStrip.vue'
import { strengthObradiable } from '../../ai/useObradi'

/**
 * A session in the athlete's own words. New (`session` null): a text area and "Sačuvaj" - the
 * sentence is stored verbatim and waits to be processed. Waiting: the sentence in mono,
 * "Čeka obradu", "Obradi" (the coach parses it into sets where it stands: queued, running, its
 * question with an answer field, or why it failed - screens/ai/ObradiStrip, the screen provides the Obradi context), and editing it while
 * it waits. Processed: the sentence as written (a manual session's is composed from its sets).
 */
const props = defineProps<{ session: (SessionHeader & { editable?: { sentence: boolean } }) | null; busy?: boolean }>()
const emit = defineEmits<{ save: [sentence: string]; cancel: [] }>()
const { t } = useI18n()

const editing = ref(props.session === null)
const text = ref(props.session?.sentence ?? '')
watch(
  () => props.session?.sentence,
  (s) => {
    if (!editing.value) text.value = s ?? ''
  },
)
const waiting = computed(() => !!props.session && props.session.status !== 'parsed')
const lines = computed(() => (props.session?.sentence ?? '').split('\n').filter((l) => l.trim() !== ''))
const ready = computed(() => text.value.trim() !== '' && text.value.trim() !== (props.session?.sentence ?? '').trim())
const canObradi = computed(() => strengthObradiable(props.session))

function save(): void {
  if (!ready.value) return
  emit('save', text.value.trim())
  if (props.session) editing.value = false
}
function cancel(): void {
  text.value = props.session?.sentence ?? ''
  editing.value = false
  emit('cancel')
}
</script>

<template>
  <MpCard :title="session ? t('strength.sentence.title') : t('strength.sentence.newTitle')" icon="duotone-notebook" tone="strength" :window="waiting ? undefined : session ? t('strength.sentence.composed') : undefined">
    <template v-if="waiting" #header-end><MpBadge tone="strength" variant="outline" size="sm">{{ t(`strength.status.${session!.status}`) }}</MpBadge></template>
    <template v-if="editing">
      <MpField :label="t('strength.sentence.label')" :hint="t('strength.sentence.hint')">
        <MpInput v-model="text" multiline mono :rows="5" maxlength="4000" :placeholder="t('strength.sentence.placeholder')" @keydown.enter.meta.prevent="save" @keydown.enter.ctrl.prevent="save" />
      </MpField>
    </template>
    <template v-else>
      <MpCardNote v-for="(line, i) in lines" :key="i" mono>{{ line }}</MpCardNote>
      <MpCardNote v-if="session?.question && !canObradi">{{ t('strength.sentence.question', { q: session.question }) }}</MpCardNote>
      <MpCardNote v-if="waiting">{{ t('strength.sentence.waiting') }}</MpCardNote>
      <ObradiStrip v-if="canObradi" kind="strength" :item="session" idle />
    </template>
    <template v-if="editing || (waiting && session?.editable?.sentence)" #footer>
      <template v-if="editing">
        <MpButton v-if="session" variant="ghost" @click="cancel">{{ t('strength.sentence.cancel') }}</MpButton>
        <MpButton variant="primary" icon="bold-check" :disabled="!ready" :loading="busy" @click="save">{{ t('strength.sentence.save') }}</MpButton>
      </template>
      <MpButton v-else variant="secondary" icon="regular-pencil-simple" @click="editing = true">{{ t('strength.sentence.edit') }}</MpButton>
    </template>
  </MpCard>
</template>
