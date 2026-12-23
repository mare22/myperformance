<script setup lang="ts">
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { toApiError } from '../../api/errors'
import { useDeleteZonesMutation, usePutZonesMutation, type HrZonePut, type PaceZonePut, type TrainingProfilePayload, type ZoneWriteMode } from '../../api/profile'
import type { HrZoneBound, PaceZoneBound } from '../../api/training'
import {
  MpAlert,
  MpButton,
  MpCardNote,
  MpCheck,
  MpCheckList,
  MpEmpty,
  MpField,
  MpFieldRow,
  MpInput,
  MpInputGroup,
  MpList,
  MpModal,
  MpRow,
  MpSegmented,
  MpSheet,
} from '../../components/ui'
import { dateLong, num, pace } from '../../lib/format'
import { toast } from '../../lib/toast'
import { applySuggestion, boundErrors, draftFromZones, resizeDraft, sameBounds, zonesFromDraft, type ZoneDraft, type ZoneLike } from '../../lib/zones'
import { zoneBoundText, zoneTone } from '../training/shared'

/**
 * Profil i zone: one kind's zone sets (heart rate under Puls, pace under Tempo). The set in
 * force is listed as the Zone tab prints it; "Izmeni zone" opens the editor: the bounds between
 * neighbouring zones (where each zone above the lowest starts), the number of zones, the server's
 * suggestion from the thresholds on file ("Popuni iz pragova": it fills the fields and saves
 * nothing) and, when a set exists, whether the bounds hold from today or correct the set in
 * force. Older sets are listed by date and can be deleted while another set remains.
 */
const props = defineProps<{ profile: TrainingProfilePayload; kind: 'hr' | 'pace' }>()
const { t } = useI18n()
const put = usePutZonesMutation()
const del = useDeleteZonesMutation()

const sets = computed(() => props.profile.zones[props.kind])
const zones = computed<Array<HrZoneBound | PaceZoneBound>>(() => sets.value.zones)
const unit = computed(() => (props.kind === 'hr' ? t('screens.feed.units.hr') : '/km'))
const range = computed(() => (props.kind === 'hr' ? props.profile.limits.zone_bpm : props.profile.limits.zone_pace_s_per_km))
// a heart-rate bound is where a zone above the lowest starts: at least 1
const boundRange = computed<[number, number]>(() => [Math.max(range.value[0], props.kind === 'hr' ? 1 : range.value[0]), range.value[1]])

const title = (z: { name: string; label: string | null }) => (z.label ? `${z.name} · ${z.label}` : z.name)
const rows = computed(() => zones.value.map((z) => ({ key: z.zone_index, title: title(z), bound: zoneBoundText(z) ?? '', tone: zoneTone(z.zone_index) })))

// ------------------------------------------------------------------ the editor
const draft = ref<ZoneDraft | null>(null)
const opened = ref<ZoneDraft | null>(null)
const mode = ref<ZoneWriteMode>('new')
const suggested = ref(false)
const shown = ref(false) // errors show once a save was tried
const failure = ref<'invalid' | 'failed' | null>(null)

const open = computed({
  get: () => draft.value !== null,
  set: (value) => {
    if (!value && !put.isPending.value) draft.value = null
  },
})
function edit(): void {
  const next = draftFromZones(props.kind, zones.value as ZoneLike[], props.profile.limits.zone_count[1])
  draft.value = next
  opened.value = { ...next, bounds: [...next.bounds] }
  mode.value = 'new'
  suggested.value = false
  shown.value = false
  failure.value = null
}

const counts = computed(() => {
  const [min, max] = props.profile.limits.zone_count
  return Array.from({ length: max - min + 1 }, (_, i) => ({ value: min + i, label: num(min + i) }))
})
const count = computed({
  get: () => (draft.value ? draft.value.bounds.length + 1 : 0),
  set: (value) => {
    if (draft.value) draft.value = resizeDraft(draft.value, value)
  },
})

const suggestion = computed(() => sets.value.suggestion)
const suggestionText = computed(() => {
  const s = suggestion.value
  if (!s) return sets.value.suggestion_reason ? t(`profileSettings.zones.sheet.noSuggestion.${sets.value.suggestion_reason}`) : ''
  return t(`profileSettings.zones.sheet.basis.${s.basis}`, { value: props.kind === 'hr' ? num(s.anchor) : pace(s.anchor) })
})
function fill(): void {
  if (!draft.value || !suggestion.value) return
  draft.value = applySuggestion(draft.value, suggestion.value.zones as ZoneLike[])
  suggested.value = true
  failure.value = null
}

const errors = computed(() => (draft.value ? boundErrors(draft.value, boundRange.value) : []))
const valid = computed(() => errors.value.every((e) => e === null))
function errorText(i: number): string | undefined {
  const code = errors.value[i]
  if (!shown.value || !code) return undefined
  if (code === 'required') return t('profileSettings.zones.sheet.errors.required')
  const values = props.kind === 'hr' ? { min: num(boundRange.value[0]), max: num(boundRange.value[1]) } : { min: pace(boundRange.value[0]), max: pace(boundRange.value[1]) }
  return t(`profileSettings.zones.sheet.errors.${code}.${props.kind}`, values)
}

/** The zones the draft stands for, as the list above prints a stored set; a bound that cannot be read leaves its zones without a range. */
const preview = computed(() => {
  const d = draft.value
  if (!d) return []
  const built = valid.value ? zonesFromDraft(d) : null
  return Array.from({ length: d.bounds.length + 1 }, (_, i) => {
    const name = d.names[i] ?? `${props.kind === 'hr' ? 'Z' : 'P'}${i + 1}`
    const zone = built?.[i]
    const bound = zone ? zoneBoundText({ ...zone, zone_index: i, name, label: null, unit: props.kind === 'hr' ? 'bpm' : 's_per_km' } as HrZoneBound | PaceZoneBound) : undefined
    return { key: i, name, title: title({ name, label: d.labels[i] ?? null }), bound: bound ?? null, tone: zoneTone(i) }
  })
})

/** the set in force is not today's: a save either starts a new set today or corrects that one */
const hasChoice = computed(() => sets.value.valid_from !== null && sets.value.valid_from !== props.profile.today)
const dirty = computed(() => draft.value !== null && opened.value !== null && !sameBounds(draft.value, opened.value))

async function save(): Promise<void> {
  const d = draft.value
  if (!d || put.isPending.value) return
  shown.value = true
  failure.value = null
  if (!valid.value) return
  const built = zonesFromDraft(d)
  try {
    const saved = await put.mutateAsync(
      props.kind === 'hr' ? { kind: 'hr', mode: mode.value, zones: built as HrZonePut[] } : { kind: 'pace', mode: mode.value, zones: built as PaceZonePut[] },
    )
    draft.value = null
    rederived(t('profileSettings.zones.sheet.saved'), saved)
  } catch (error) {
    failure.value = toApiError(error).status === 422 ? 'invalid' : 'failed'
  }
}

function rederived(titleText: string, saved: TrainingProfilePayload): void {
  const n = saved.rederive?.activities ?? 0
  toast({
    title: titleText,
    text: n > 0 ? (saved.rederive?.queued ? t('profileSettings.rederive', { n: num(n) }, n) : t('profileSettings.rederiveLater')) : undefined,
    tone: 'ok',
  })
}

// ------------------------------------------------------------------ deleting a set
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
    rederived(t('profileSettings.zones.remove.done'), await del.mutateAsync({ kind: props.kind, validFrom }))
  } catch {
    toast({ title: t('profileSettings.zones.remove.failed'), tone: 'watch' })
  } finally {
    removing.value = null
  }
}
</script>

<template>
  <div class="flex flex-col gap-3 min-w-0">
    <template v-if="rows.length">
      <MpList variant="plain" :title="t(`profileSettings.zones.title.${kind}`)" :count="sets.valid_from ? t('profileSettings.zones.validFrom', { date: dateLong(sets.valid_from) }) : undefined">
        <MpRow v-for="r in rows" :key="r.key" size="sm" :dot="r.tone" :title="r.title" :trailing="r.bound" :trailing-unit="unit" />
      </MpList>
      <div>
        <MpButton variant="secondary" icon="regular-pencil-line" @click="edit">{{ t('profileSettings.zones.edit') }}</MpButton>
      </div>
    </template>
    <MpEmpty v-else size="sm" variant="dashed" :title="t(`profileSettings.zones.empty.${kind}.title`)" :text="t(`profileSettings.zones.empty.${kind}.text`)">
      <template #actions>
        <MpButton variant="secondary" icon="regular-plus" @click="edit">{{ t('profileSettings.zones.add') }}</MpButton>
      </template>
    </MpEmpty>

    <!-- every set by date; any of them can go while another remains -->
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

    <MpSheet v-model:open="open" :title="t(`profileSettings.zones.title.${kind}`)" :icon="kind === 'hr' ? 'duotone-heartbeat' : 'duotone-gauge'" :tone="kind === 'hr' ? 'hr' : 'pace'" footer-align="end">
      <form v-if="draft" :id="`zones-form-${kind}`" class="flex flex-col gap-4" novalidate @submit.prevent="save">
        <MpAlert v-if="failure === 'failed'" tone="watch" variant="compact" :text="t('profileSettings.failed')" />
        <MpAlert v-if="failure === 'invalid'" tone="watch" variant="compact" :text="t('profileSettings.zones.sheet.invalid')" />

        <div class="flex flex-col gap-2">
          <MpCardNote>{{ suggestionText }}</MpCardNote>
          <div v-if="suggestion">
            <MpButton variant="secondary" size="sm" icon="regular-sliders-horizontal" @click="fill">{{ t('profileSettings.zones.sheet.suggest') }}</MpButton>
          </div>
          <MpAlert v-if="suggested" tone="info" variant="compact" :text="t('profileSettings.zones.sheet.suggested')" />
        </div>

        <MpSegmented v-model="count" :label="t('profileSettings.zones.sheet.count')" :options="counts" size="sm" block />

        <MpFieldRow>
          <MpField
            v-for="(_, i) in draft.bounds"
            :id="`zones-${kind}-${i}`"
            :key="i"
            :label="t('profileSettings.zones.sheet.startsAt', { zone: preview[i + 1]?.name ?? '' })"
            :error="errorText(i)"
          >
            <MpInputGroup :unit="unit" :tone="preview[i + 1]?.tone">
              <MpInput v-model="draft.bounds[i]" num :inputmode="kind === 'hr' ? 'numeric' : 'text'" :placeholder="kind === 'pace' ? '5:15' : undefined" autocomplete="off" enterkeyhint="next" />
            </MpInputGroup>
          </MpField>
        </MpFieldRow>

        <MpList variant="plain" :title="t('profileSettings.zones.sheet.preview')">
          <MpRow v-for="z in preview" :key="z.key" size="sm" :dot="z.tone" :title="z.title" :trailing="z.bound" :trailing-unit="unit" />
        </MpList>

        <MpCheckList v-if="hasChoice" role="radiogroup" :aria-label="t('profileSettings.zones.sheet.mode.label')">
          <MpCheck v-model="mode" type="radio" :name="`zones-mode-${kind}`" value="new" layout="row" :label="t('profileSettings.zones.sheet.mode.new')" :hint="t('profileSettings.zones.sheet.mode.newHint')" />
          <MpCheck
            v-model="mode"
            type="radio"
            :name="`zones-mode-${kind}`"
            value="replace"
            layout="row"
            :label="t('profileSettings.zones.sheet.mode.replace')"
            :hint="t('profileSettings.zones.sheet.mode.replaceHint', { date: dateLong(sets.valid_from) })"
          />
        </MpCheckList>
        <MpCardNote v-else-if="sets.valid_from === null">{{ t('profileSettings.zones.sheet.first') }}</MpCardNote>
      </form>
      <template #footer>
        <MpButton :disabled="put.isPending.value" @click="open = false">{{ t('profileSettings.cancel') }}</MpButton>
        <MpButton type="submit" :form="`zones-form-${kind}`" variant="primary" :loading="put.isPending.value" :disabled="put.isPending.value || (!dirty && sets.valid_from !== null)">
          {{ put.isPending.value ? t('profileSettings.saving') : t('profileSettings.save') }}
        </MpButton>
      </template>
    </MpSheet>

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
  </div>
</template>
