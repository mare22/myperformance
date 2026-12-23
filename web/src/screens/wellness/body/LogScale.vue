<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import type { JournalType } from '../../../api/wellness'
import { MpScale } from '../../../components/ui'
import { num } from '../../../lib/format'

/**
 * The 0-10 rating of a day under an injury ("how much did it hurt at its worst") or an illness
 * ("how bad do you feel"), with the words of both ends and a 0 that is an answer of its own.
 * Nothing is preselected and a tap on the chosen number clears it: not rated is never a zero.
 * `last` is the record's newest rating, said beside the scale.
 */
const props = defineProps<{ type: JournalType; last?: { rating: number } | null }>()
const model = defineModel<number | null>({ default: null })
const { t } = useI18n()
const kind = computed(() => (props.type === 'illness' ? 'illness' : 'injury'))
</script>

<template>
  <MpScale
    v-model="model"
    tone="watch"
    :label="t(`wellness.body.log.${kind}Scale`)"
    :zero-label="t(`wellness.body.log.${kind}Zero`)"
    :legend="[t(`wellness.body.log.${kind}Low`), t(`wellness.body.log.${kind}High`)]"
    :previous-text="last ? t('wellness.body.record.last', { n: num(last.rating) }) : undefined"
  />
</template>
