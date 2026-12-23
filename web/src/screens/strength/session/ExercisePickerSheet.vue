<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { useExerciseSearchQuery, type MovementHit } from '../../../api/strength'
import { MpBadge, MpButton, MpEmpty, MpInput, MpInputGroup, MpList, MpRow, MpSheet, MpSkeletonRow } from '../../../components/ui'
import { liftAlt, liftDate, liftName, metricIcon, useStrengthWords } from '../strength'

/**
 * "Dodaj vežbu" (theme tpl-ishrana's search sheet, for the gym): before typing, the athlete's own
 * movements, most recent first, each with last time's sets; while typing, the catalogue and the
 * book by the English name, the Serbian gloss and the aliases (diacritics folded on the server),
 * trained ones first. It only proposes: one tap picks. A name nothing knows can be added as a
 * movement of the athlete's own (English; the Serbian word goes in its aliases later). Arrow keys and Enter
 * work on desktop.
 */
const open = defineModel<boolean>('open', { default: false })
const emit = defineEmits<{ pick: [movement: MovementHit]; create: [name: string] }>()
const { t } = useI18n()
const words = useStrengthWords()

const q = ref('')
const dq = ref('')
let timer: ReturnType<typeof setTimeout> | undefined
watch(q, (value) => {
  clearTimeout(timer)
  timer = setTimeout(() => (dq.value = value.trim()), value.trim() === '' ? 0 : 160)
})
onBeforeUnmount(() => clearTimeout(timer))
const query = useExerciseSearchQuery(() => ({ q: dq.value.trim(), limit: 30 }), open)
const results = computed(() => query.data.value?.results ?? [])
const loading = computed(() => query.isPending.value || (query.isFetching.value && query.isPlaceholderData.value && dq.value.trim() !== (query.data.value?.q ?? '')))
const typed = computed(() => q.value.trim())
const exact = computed(() => results.value.some((r) => r.matched?.exact))
const active = ref(0)
const inputWrap = ref<HTMLElement | null>(null)

watch(open, async (isOpen) => {
  if (!isOpen) return
  q.value = ''
  dq.value = ''
  active.value = 0
  await nextTick()
  // the keyboard opens on phone too: picking starts with typing, or with the list right under it
  if (window.matchMedia('(pointer: fine)').matches) inputWrap.value?.querySelector('input')?.focus()
})
watch(results, () => (active.value = 0))

function sub(r: MovementHit): string {
  const parts: string[] = []
  const alt = liftAlt(r)
  if (alt) parts.push(alt)
  if (r.last?.sets.length) parts.push(`${words.setsText(r.last.sets.filter((s) => s.kind !== 'warmup'), false)} · ${liftDate(r.last.local_date)}`)
  else if (!r.sessions) parts.push(t('strength.picker.never'))
  return parts.join(' · ')
}

function pick(r: MovementHit): void {
  emit('pick', r)
  open.value = false
}
function onKey(e: KeyboardEvent): void {
  const n = results.value.length
  if (e.key === 'ArrowDown' && n) {
    e.preventDefault()
    active.value = (active.value + 1) % n
  } else if (e.key === 'ArrowUp' && n) {
    e.preventDefault()
    active.value = (active.value - 1 + n) % n
  } else if (e.key === 'Enter') {
    e.preventDefault()
    const r = results.value[active.value]
    if (r) pick(r)
  }
}
function create(): void {
  emit('create', typed.value)
  open.value = false
}
</script>

<template>
  <MpSheet v-model:open="open" :title="t('strength.picker.title')" :subtitle="t('strength.picker.subtitle')" icon="duotone-barbell" tone="strength" size="full">
    <div class="flex flex-col gap-3">
      <div ref="inputWrap">
        <MpInputGroup icon="regular-magnifying-glass" size="lg" tone="strength">
          <MpInput
            v-model="q"
            type="search"
            size="lg"
            autocomplete="off"
            enterkeyhint="search"
            :placeholder="t('strength.picker.placeholder')"
            :aria-label="t('strength.picker.label')"
            @keydown="onKey"
          />
        </MpInputGroup>
      </div>
      <div v-if="loading && !results.length" class="flex flex-col gap-2" aria-busy="true"><MpSkeletonRow /><MpSkeletonRow /><MpSkeletonRow /></div>
      <div v-else>
        <MpList v-if="results.length" :title="dq.trim() ? t('strength.picker.found') : t('strength.picker.yours')" :count="results.length" variant="plain">
          <MpRow
            v-for="(r, i) in results"
            :key="r.ref"
            as="button"
            :title="liftName(r)"
            :sub="sub(r)"
            :icon="metricIcon(r.metric)"
            tone="strength"
            :selected="i === active && !!dq.trim()"
            @click="pick(r)"
          >
            <template v-if="r.key_lift" #trailing><MpBadge tone="strength" size="sm">{{ t('strength.picker.keyLift') }}</MpBadge></template>
          </MpRow>
        </MpList>
        <MpEmpty v-else-if="typed" size="sm" variant="dashed" icon="duotone-magnifying-glass" tone="strength" :title="t('strength.picker.noMatch', { q: typed })" :text="t('strength.picker.noMatchText')" />
        <MpEmpty v-else size="sm" variant="dashed" icon="duotone-barbell" tone="strength" :title="t('strength.picker.emptyTitle')" :text="t('strength.picker.emptyText')" />
      </div>
      <MpButton v-if="typed && !exact" variant="secondary" block icon="regular-plus-circle" @click="create">{{ t('strength.picker.create', { name: typed }) }}</MpButton>
    </div>
  </MpSheet>
</template>
