<script setup lang="ts">
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { useUpdateAiSettingsMutation, type AiEffort, type AiModel, type AiSettingsPayload } from '../../api/ai'
import { MpAlert, MpButton, MpCardNote, MpField, MpSegmented, MpSheet } from '../../components/ui'
import { toast } from '../../lib/toast'
import { useCoachWords } from './coach'

/**
 * Which model answers and how long it thinks (Sonnet at medium by default): the account's own AI
 * settings (PUT /ai/settings, only the field that changed), so it holds for every next answer and
 * for Process too. The rest (whose Claude account, the budget) is Podešavanja -> AI.
 */
const props = defineProps<{ settings: AiSettingsPayload }>()
const open = defineModel<boolean>('open', { required: true })
const { t } = useI18n()
const words = useCoachWords()
const update = useUpdateAiSettingsMutation()
const failed = ref(false)

const models = computed(() => props.settings.options.models.map((m) => ({ value: m.alias, label: words.modelName(m.alias, m.model_id) })))
const efforts = computed(() => props.settings.options.efforts.map((e) => ({ value: e, label: words.effortName(e) })))
const model = computed({ get: () => props.settings.model, set: (v: AiModel) => void save({ model: v }) })
const effort = computed({ get: () => props.settings.effort, set: (v: AiEffort) => void save({ effort: v }) })

async function save(patch: { model?: AiModel; effort?: AiEffort }): Promise<void> {
  failed.value = false
  try {
    const s = await update.mutateAsync(patch)
    toast({ title: t('coach.model.saved', { model: words.picker(s) ?? '' }), tone: 'coach' })
  } catch {
    failed.value = true
  }
}
</script>

<template>
  <MpSheet v-model:open="open" :title="t('coach.model.title')" :subtitle="t('coach.model.sub')" icon="duotone-chat-circle-dots" tone="coach">
    <div class="flex flex-col gap-4">
      <MpField :label="t('coach.model.model')" label-tag="span">
        <MpSegmented v-model="model" :label="t('coach.model.model')" :options="models" block />
      </MpField>
      <MpField :label="t('coach.model.effort')" label-tag="span">
        <MpSegmented v-model="effort" :label="t('coach.model.effort')" :options="efforts" block />
      </MpField>
      <MpCardNote>{{ t('coach.model.note') }}</MpCardNote>
      <MpAlert v-if="failed" tone="watch" variant="compact" :text="t('coach.model.failed')" />
    </div>
    <template #footer>
      <MpButton variant="ghost" icon="regular-gear" :to="{ name: 'settings-ai' }" @click="open = false">{{ t('coach.model.all') }}</MpButton>
      <MpButton variant="secondary" @click="open = false">{{ t('coach.model.done') }}</MpButton>
    </template>
  </MpSheet>
</template>
