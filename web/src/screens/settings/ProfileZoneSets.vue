<script setup lang="ts">
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { useDeleteZonesMutation, type TrainingProfilePayload } from '../../api/profile'
import { MpButton, MpList, MpModal, MpRow } from '../../components/ui'
import { dateLong, num } from '../../lib/format'
import { toast } from '../../lib/toast'

/**
 * Profile and zones: every zone set of one kind by the date it holds from, newest first, shown once
 * there is more than one. Any of them can be deleted while another remains; the sessions it
 * covered are then judged by the set before it (or, for the earliest, the one after).
 */
const props = defineProps<{ profile: TrainingProfilePayload; kind: 'hr' | 'pace' }>()
const { t } = useI18n()
const del = useDeleteZonesMutation()
const sets = computed(() => props.profile.zones[props.kind])

const removing = ref<string | null>(null)
const removeOpen = computed({
  get: () => removing.value !== null,
  set: (value) => {
    if (!value && !del.isPending.value) removing.value = null
  },
})
async function remove(): Promise<void> {
  const validFrom = removing.value
  if (!validFrom || del.isPending.value) return
  try {
    const saved = await del.mutateAsync({ kind: props.kind, validFrom })
    const n = saved.rederive?.activities ?? 0
    toast({
      title: t('profileSettings.zones.remove.done'),
      text: n > 0 ? (saved.rederive?.queued ? t('profileSettings.rederive', { n: num(n) }, n) : t('profileSettings.rederiveLater')) : undefined,
      tone: 'ok',
    })
  } catch {
    toast({ title: t('profileSettings.zones.remove.failed'), tone: 'watch' })
  } finally {
    removing.value = null
  }
}
</script>

<template>
  <MpList v-if="sets.sets.length > 1" variant="plain" :title="t('profileSettings.zones.sets')" :count="num(sets.sets.length)">
    <MpRow
      v-for="from in [...sets.sets].reverse()"
      :key="from"
      size="sm"
      :title="t('profileSettings.zones.setFrom', { date: dateLong(from) })"
      :sub="from === sets.valid_from ? t('profileSettings.zones.current') : undefined"
    >
      <template #trailing>
        <MpButton variant="ghost" size="sm" icon="regular-trash" :label="t('profileSettings.zones.removeLabel', { date: dateLong(from) })" @click="removing = from" />
      </template>
    </MpRow>
  </MpList>

  <MpModal
    v-model:open="removeOpen"
    variant="confirm"
    size="sm"
    icon="duotone-trash"
    tone="danger"
    :title="t('profileSettings.zones.remove.title', { date: removing ? dateLong(removing) : '' })"
  >
    <p>{{ t(removing === sets.sets[0] ? 'profileSettings.zones.remove.textEarliest' : 'profileSettings.zones.remove.text') }}</p>
    <template #footer>
      <MpButton :disabled="del.isPending.value" @click="removeOpen = false">{{ t('profileSettings.cancel') }}</MpButton>
      <MpButton variant="danger" :loading="del.isPending.value" @click="remove">{{ t('profileSettings.zones.remove.confirm') }}</MpButton>
    </template>
  </MpModal>
</template>
