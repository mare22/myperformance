<script setup lang="ts">
import { computed, ref, useId } from 'vue'
import { useI18n } from 'vue-i18n'
import { MpButton, MpField, MpInput, MpScale } from '../../../components/ui'

/**
 * How hard a session was: Borg CR10 0-10 as one big scale with its words (the reading names the
 * number: "7 Vrlo teško"), and a note one tap away (open by itself when there is one). Shared by
 * the "Kako je bilo?" card on an activity and the Za upis sheet. v-model:rpe (number or null:
 * not rated, never 0) and v-model:note.
 */
const props = defineProps<{ error?: string }>()
const rpe = defineModel<number | null>('rpe', { default: null })
const note = defineModel<string>('note', { default: '' })
const { t } = useI18n()
const uid = useId()

const word = (n: number) => t(`screens.activity.rpe.words.${n}`)
const noteOpen = ref(false)
const showNote = computed(() => noteOpen.value || note.value.trim() !== '')
</script>

<template>
  <MpField :label="t('wellness.rpe.question')" label-tag="span" :error="props.error">
    <MpScale v-model="rpe" :count="11" size="lg" tone="fatigue" :label="t('wellness.rpe.scale')" :legend="[word(0), word(10)]" :reading="word" />
  </MpField>
  <MpField v-if="showNote" :id="`${uid}-note`" :label="t('wellness.rpe.note')" optional>
    <MpInput v-model="note" multiline mono :rows="2" maxlength="2000" :placeholder="t('wellness.rpe.notePlaceholder')" />
  </MpField>
  <MpButton v-else variant="ghost" size="sm" icon="regular-plus" class="self-start" @click="noteOpen = true">{{ t('wellness.rpe.addNote') }}</MpButton>
</template>
