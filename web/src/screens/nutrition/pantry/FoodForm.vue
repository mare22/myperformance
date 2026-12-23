<script setup lang="ts">
import { computed, nextTick, reactive, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { useQueryClient } from '@tanstack/vue-query'
import {
  MpAlert,
  MpBadge,
  MpButton,
  MpCard,
  MpCardNote,
  MpChip,
  MpChipRow,
  MpField,
  MpInput,
  MpInputGroup,
  MpSegmented,
} from '../../../components/ui'
import {
  nutritionKeys,
  staleCurrent,
  useCopyFoodMutation,
  useCreateFoodMutation,
  usePatchFoodMutation,
  type FoodBody,
  type FoodDetail,
  type FoodSource,
  type RefusedWrite,
} from '../../../api/nutrition'
import { newClientId } from '../../../lib/outbox'
import { kcal as fmtKcal, parseDecimal } from '../../../lib/format'
import MacroSplit from './MacroSplit.vue'
import { fieldCodes, inputText, macroKcal, refusal, SOURCES, usePantryWords, userNote } from './pantry'

/**
 * A food of one's own, new or edited: the name, the composition per 100 g (kcal and the three
 * macros up front with their live energy split, the rest one tap away), where the numbers come
 * from, and the portions (unit -> grams). Composition and portions are separate on the server too.
 *
 * Edits send only what changed (+ updated_at). The source rank is the server's: a write never
 * overwrites numbers from a stronger source - what it refused comes back in `refused` and is said
 * here plainly, with the way out (the user's own numbers outrank every other source). A 409 means
 * the food changed elsewhere: the form takes the current values and says so.
 *
 * A food from the shared catalogue is never changed: saving its form makes the user's own copy
 * (copy on write, POST foods/{id}/copy with what changed) and answers that copy; the diary and the
 * recipes keep pointing at the food they used.
 */
const props = defineProps<{ food?: FoodDetail | null; initialName?: string; initialBarcode?: string }>()
const emit = defineEmits<{ saved: [food: FoodDetail | null]; cancel: [] }>()
const { t } = useI18n()
const words = usePantryWords()
const qc = useQueryClient()

const COMPOSITION = ['kcal', 'protein_g', 'carb_g', 'fat_g', 'saturated_fat_g', 'fiber_g', 'sugar_g', 'salt_g', 'ethanol_g'] as const
type CompField = (typeof COMPOSITION)[number]
const MAIN_MACROS = ['protein_g', 'carb_g', 'fat_g'] as const
const MORE: CompField[] = ['saturated_fat_g', 'fiber_g', 'sugar_g', 'salt_g', 'ethanol_g']
const MAX: Record<CompField, number> = { kcal: 950, protein_g: 100, carb_g: 100, fat_g: 100, saturated_fat_g: 100, fiber_g: 100, sugar_g: 100, salt_g: 100, ethanol_g: 100 }
/** Units that need no portion (the server skips them). */
const MASS_UNITS = ['g', 'kg', 'gr', 'gram', 'grama']
const QUICK_UNITS = ['kom', 'kašika', 'kašičica', 'šolja', 'čaša', 'kriška', 'pakovanje']

interface DraftPortion {
  key: string
  unit: string
  grams: string
  /** the row as the server has it (an own portion); absent for a new row */
  original?: { unit: string; grams: number }
  /** a portion from the shared catalogue: shown, never edited */
  readonly: boolean
}

const isNew = computed(() => !props.food)
/** editing a catalogue row: the save makes one's own copy */
const copying = computed(() => !!props.food && !props.food.own)
const clientId = newClientId()
let rowKey = 0

const form = reactive({
  name: '',
  brand: '',
  barcode: '',
  sourceNote: '',
  aliases: '',
  source: 'athlete' as FoodSource,
  values: Object.fromEntries(COMPOSITION.map((f) => [f, ''])) as Record<CompField, string>,
  portions: [] as DraftPortion[],
  removed: [] as string[],
})
const showMore = ref(false)
const submitted = ref(false)
const serverErrors = ref<Record<string, string>>({})
const refused = ref<RefusedWrite[]>([])
const notice = ref<'stale' | 'shared' | 'offline' | 'failed' | null>(null)
/** where the notices are: brought into view when a save comes back with something to say */
const top = ref<HTMLElement | null>(null)
/** Bring the notices into view under the sticky top bar (a save answered with something to say). */
function showNotices(): void {
  const el = top.value
  if (el) window.scrollTo({ top: Math.max(0, el.getBoundingClientRect().top + window.scrollY - 88) })
}

function fill(food: FoodDetail | null | undefined): void {
  form.name = food?.name ?? props.initialName ?? ''
  form.brand = food?.brand ?? ''
  form.barcode = food?.barcode ?? props.initialBarcode ?? ''
  form.sourceNote = userNote(food) ?? ''
  form.aliases = ''
  form.source = food?.source ?? 'athlete'
  for (const f of COMPOSITION) form.values[f] = inputText(food?.per_100g[f] ?? null)
  form.portions = (food?.portions ?? []).map((p) => ({
    key: `p${rowKey++}`,
    unit: p.unit,
    grams: inputText(p.grams),
    original: p.own ? { unit: p.unit, grams: p.grams } : undefined,
    readonly: !p.own,
  }))
  form.removed = []
  showMore.value = MORE.some((f) => food?.per_100g[f] !== null && food?.per_100g[f] !== undefined)
  serverErrors.value = {}
  submitted.value = false
}
watch(() => props.food?.id, () => fill(props.food), { immediate: true })

// ---- numbers -------------------------------------------------------------------------------------
const numbers = computed(() => Object.fromEntries(COMPOSITION.map((f) => [f, parseDecimal(form.values[f])])) as Record<CompField, number | null>)
const ok = (v: number | null): number | null => (v === null || Number.isNaN(v) ? null : v)
const macros = computed(() => ({ protein: ok(numbers.value.protein_g), carbs: ok(numbers.value.carb_g), fat: ok(numbers.value.fat_g) }))
const fromMacros = computed(() => macroKcal(macros.value, ok(numbers.value.ethanol_g)))

// ---- validation ---------------------------------------------------------------------------------
const clientErrors = computed(() => {
  const out: Record<string, string> = {}
  if (!form.name.trim()) out.name = 'required'
  for (const f of COMPOSITION) {
    const v = numbers.value[f]
    if (v === null) {
      if (f === 'kcal') out[f] = 'required'
    } else if (Number.isNaN(v)) out[f] = 'numeric'
    else if (v < 0 || v > MAX[f]) out[f] = 'between'
  }
  const units = new Set<string>()
  form.portions.forEach((p, i) => {
    if (p.readonly) return
    const unit = p.unit.trim().toLowerCase()
    const grams = parseDecimal(p.grams)
    if (!unit && grams === null) return
    if (!unit) out[`portions.${i}.unit`] = 'required'
    else if (MASS_UNITS.includes(unit)) out[`portions.${i}.unit`] = 'portion_is_mass'
    else if (units.has(unit)) out[`portions.${i}.unit`] = 'duplicate'
    units.add(unit)
    if (grams === null) out[`portions.${i}.grams`] = 'required'
    else if (Number.isNaN(grams)) out[`portions.${i}.grams`] = 'numeric'
    else if (grams <= 0 || grams > 5000) out[`portions.${i}.grams`] = 'between'
  })
  return out
})
function portionError(i: number, part: 'unit' | 'grams'): string | undefined {
  return errorOf(`portions.${i}.${part}`)
}
function errorOf(field: string): string | undefined {
  const code = serverErrors.value[field] ?? (submitted.value ? clientErrors.value[field] : undefined)
  return code ? words.error(code) : undefined
}

// ---- portions -----------------------------------------------------------------------------------
function addPortion(unit = ''): void {
  form.portions.push({ key: `p${rowKey++}`, unit, grams: '', readonly: false })
  const key = form.portions[form.portions.length - 1]?.key
  void nextTick(() => document.getElementById(`${key}-${unit ? 'grams' : 'unit'}`)?.focus())
}
function removePortion(index: number): void {
  const [row] = form.portions.splice(index, 1)
  if (row?.original) form.removed.push(row.original.unit)
}
const quickUnits = computed(() => QUICK_UNITS.filter((u) => !form.portions.some((p) => p.unit.trim().toLowerCase() === u)))

// ---- the body -------------------------------------------------------------------------------------
function text(v: string): string | null {
  return v.trim() === '' ? null : v.trim()
}
function same(a: number | null | undefined, b: number | null | undefined): boolean {
  if (a === null || a === undefined || b === null || b === undefined) return (a ?? null) === (b ?? null)
  return Math.abs(a - b) < 0.005
}
function portionRows(): NonNullable<FoodBody['portions']> {
  const out: NonNullable<FoodBody['portions']> = form.removed.map((unit) => ({ unit, grams: null }))
  for (const p of form.portions) {
    if (p.readonly) continue
    const unit = p.unit.trim()
    const grams = parseDecimal(p.grams)
    if (!unit || grams === null || Number.isNaN(grams)) continue
    if (!p.original) out.push({ unit, grams })
    else if (unit.toLowerCase() !== p.original.unit.toLowerCase()) out.push({ unit: p.original.unit, grams: null }, { unit, grams })
    else if (!same(grams, p.original.grams)) out.push({ unit, grams })
  }
  return out
}
/** the barcode as digits only (spaces and dashes typed with it dropped), or null */
function barcodeText(): string | null {
  const digits = form.barcode.replace(/\D+/g, '')
  return digits === '' ? null : digits
}
function aliasList(): string[] {
  return form.aliases.split(',').map((a) => a.trim()).filter(Boolean)
}

function createBody(): FoodBody {
  const body: FoodBody = { client_id: clientId, name: form.name.trim(), source: form.source }
  if (text(form.brand)) body.brand = text(form.brand)
  if (barcodeText()) body.barcode = barcodeText()
  if (text(form.sourceNote)) body.source_note = text(form.sourceNote)
  for (const f of COMPOSITION) if (numbers.value[f] !== null) body[f] = numbers.value[f]
  const portions = portionRows()
  if (portions.length) body.portions = portions
  if (aliasList().length) body.aliases = aliasList()
  return body
}

function patchBody(food: FoodDetail): FoodBody {
  const patch: FoodBody = {}
  if (form.name.trim() !== food.name) patch.name = form.name.trim()
  if (text(form.brand) !== (food.brand ?? null)) patch.brand = text(form.brand)
  if (barcodeText() !== (food.barcode ?? null)) patch.barcode = barcodeText()
  if (text(form.sourceNote) !== userNote(food)) patch.source_note = text(form.sourceNote)
  const sourceChanged = form.source !== food.source
  let composition = false
  for (const f of COMPOSITION) {
    // a new source travels with the energy at least (the server sets the source with numbers)
    if (!same(numbers.value[f], food.per_100g[f]) || (sourceChanged && f === 'kcal')) {
      patch[f] = numbers.value[f]
      composition = true
    }
  }
  const portions = portionRows()
  if (portions.length) patch.portions = portions
  if (composition || portions.length) patch.source = form.source
  if (aliasList().length) patch.aliases = aliasList()
  return patch
}

// ---- save -----------------------------------------------------------------------------------------
const create = useCreateFoodMutation()
const patchMutation = usePatchFoodMutation()
const copyMutation = useCopyFoodMutation()
const busy = computed(() => create.isPending.value || patchMutation.isPending.value || copyMutation.isPending.value)

async function save(): Promise<void> {
  submitted.value = true
  serverErrors.value = {}
  refused.value = []
  notice.value = null
  const first = Object.keys(clientErrors.value)[0]
  if (first) {
    if (MORE.includes(first as CompField)) showMore.value = true
    await nextTick()
    document.querySelector<HTMLElement>('[aria-invalid="true"]')?.focus()
    return
  }
  try {
    if (!props.food) {
      const outcome = await create.mutateAsync(createBody())
      if (outcome.status === 'sent') emit('saved', outcome.data.food)
      else {
        notice.value = 'offline'
        emit('saved', null)
      }
      return
    }
    const patch = patchBody(props.food)
    if (Object.keys(patch).length === 0) {
      emit('cancel')
      return
    }
    if (copying.value) {
      // copy on write: the catalogue row stays, one's own copy takes the edit
      const outcome = await copyMutation.mutateAsync({ id: props.food.id, edit: patch })
      if (outcome.status !== 'sent') {
        notice.value = 'offline'
        emit('saved', null)
        return
      }
      emit('saved', outcome.data.food)
      return
    }
    patch.updated_at = props.food.updated_at ?? undefined
    const outcome = await patchMutation.mutateAsync({ id: props.food.id, patch })
    if (outcome.status !== 'sent') {
      notice.value = 'offline'
      emit('saved', null)
      return
    }
    if (outcome.data.refused.length) {
      refused.value = outcome.data.refused
      // what was typed stays on screen (a stronger source is one tap away); the next save is made
      // against the row as it is now
      qc.setQueryData(nutritionKeys.food(outcome.data.food.id), outcome.data.food)
      submitted.value = false
      await nextTick()
      showNotices()
      return
    }
    emit('saved', outcome.data.food)
  } catch (error) {
    const r = refusal(error)
    if (r.status === 409) {
      const current = staleCurrent<FoodDetail>(error)
      if (current) {
        qc.setQueryData(nutritionKeys.food(current.id), current)
        fill(current)
      }
      notice.value = 'stale'
    } else if (r.status === 403) {
      notice.value = 'shared'
    } else if (r.status === 422) {
      serverErrors.value = fieldCodes(error)
      if (Object.keys(serverErrors.value).some((f) => MORE.includes(f as CompField))) showMore.value = true
      await nextTick()
      document.querySelector<HTMLElement>('[aria-invalid="true"]')?.focus()
    } else {
      notice.value = 'failed'
    }
    if (notice.value) {
      await nextTick()
      showNotices()
    }
  }
}
defineExpose({ save, busy })

// ---- words ----------------------------------------------------------------------------------------
const sourceOptions = computed(() => SOURCES.map((s) => ({ value: s, label: words.source(s) })))
const refusedFields = computed(() => {
  const names = refused.value.map((r) =>
    r.field.startsWith('portions.') ? t('nutrition.food.form.refusedPortion', { unit: words.unit(r.field.slice(9)) }) : t(`nutrition.food.fields.${r.field}`),
  )
  return names.join(', ')
})
const refusedSource = computed(() => words.source(refused.value[0]?.current_source ?? null))
const label = (f: CompField) => t(`nutrition.food.fields.${f}`)
</script>

<template>
  <form class="grid gap-3 lg:gap-4 lg:grid-cols-2 items-start" novalidate @submit.prevent="save">
    <div class="flex flex-col gap-3 lg:gap-4 min-w-0">
      <div v-if="refused.length || (notice && notice !== 'offline')" ref="top" class="flex flex-col gap-3">
        <MpAlert v-if="refused.length" tone="watch" :title="t('nutrition.food.form.refusedTitle')">
          {{ t('nutrition.food.form.refused', { fields: refusedFields, source: refusedSource }) }}
        </MpAlert>
        <MpAlert v-if="notice === 'stale'" tone="info" :text="t('nutrition.food.form.stale')" />
        <MpAlert v-else-if="notice === 'shared'" tone="info" :text="t('nutrition.food.form.shared')" />
        <MpAlert v-else-if="notice === 'failed'" tone="watch" :text="t('nutrition.pantry.errors.failed')" />
      </div>
      <MpAlert v-if="copying" tone="info" variant="compact" :text="t('nutrition.food.form.copyNote')" />

      <MpCard :title="t('nutrition.food.form.what')" icon="duotone-bowl-food" tone="kcal">
        <div class="flex flex-col gap-3">
          <MpField :label="t('nutrition.food.fields.name')" :error="errorOf('name')">
            <MpInput v-model="form.name" size="lg" autocomplete="off" enterkeyhint="next" :autofocus="isNew || undefined" />
          </MpField>
          <MpField :label="t('nutrition.food.fields.brand')" optional :error="errorOf('brand')">
            <MpInput v-model="form.brand" autocomplete="off" />
          </MpField>
          <MpField :label="t('nutrition.food.fields.barcode')" optional :hint="t('nutrition.food.form.barcodeHint')" :error="errorOf('barcode')">
            <MpInputGroup icon="regular-barcode">
              <MpInput v-model="form.barcode" inputmode="numeric" autocomplete="off" maxlength="32" />
            </MpInputGroup>
          </MpField>
        </div>
      </MpCard>

      <MpCard :title="t('nutrition.food.per100')" icon="duotone-fire" tone="kcal">
        <div class="flex flex-col gap-3">
          <MpField :label="label('kcal')" :error="errorOf('kcal')">
            <MpInputGroup unit="kcal" size="lg" tone="kcal">
              <MpInput v-model="form.values.kcal" num align="end" inputmode="decimal" autocomplete="off" placeholder="—" />
            </MpInputGroup>
          </MpField>
          <div class="grid grid-cols-3 gap-2">
            <MpField v-for="f in MAIN_MACROS" :key="f" :label="t(`nutrition.food.fieldsShort.${f}`)" :error="errorOf(f)">
              <MpInputGroup unit="g" :tone="f === 'protein_g' ? 'protein' : f === 'carb_g' ? 'carbs' : 'fat'">
                <MpInput v-model="form.values[f]" num align="end" inputmode="decimal" autocomplete="off" placeholder="—" :aria-label="label(f)" />
              </MpInputGroup>
            </MpField>
          </div>
          <MacroSplit :macros="macros" size="sm" />
          <MpCardNote>
            {{ fromMacros === null ? t('nutrition.food.form.fromMacrosUnknown') : t('nutrition.food.form.fromMacros', { kcal: fmtKcal(fromMacros) }) }}
          </MpCardNote>
          <div>
            <MpButton variant="ghost" size="sm" :icon-end="showMore ? 'bold-caret-up' : 'bold-caret-down'" :aria-expanded="showMore ? 'true' : 'false'" @click="showMore = !showMore">
              {{ t(showMore ? 'nutrition.food.form.lessValues' : 'nutrition.food.form.moreValues') }}
            </MpButton>
          </div>
          <div v-if="showMore" class="grid grid-cols-2 gap-2">
            <MpField v-for="f in MORE" :key="f" :label="label(f)" :error="errorOf(f)">
              <MpInputGroup unit="g">
                <MpInput v-model="form.values[f]" num align="end" inputmode="decimal" autocomplete="off" placeholder="—" />
              </MpInputGroup>
            </MpField>
          </div>
          <MpCardNote>{{ t('nutrition.food.form.emptyIsUnknown') }}</MpCardNote>
        </div>
      </MpCard>
    </div>

    <div class="flex flex-col gap-3 lg:gap-4 min-w-0">
      <MpCard :title="t('nutrition.food.form.source')" icon="duotone-shield-check" tone="info">
        <div class="flex flex-col gap-3">
          <MpSegmented v-model="form.source" :label="t('nutrition.food.form.source')" :options="sourceOptions" block />
          <MpCardNote>{{ t(isNew ? 'nutrition.food.form.sourceRankNew' : 'nutrition.food.form.sourceRank') }}</MpCardNote>
          <MpField :label="t('nutrition.food.fields.source_note')" optional :error="errorOf('source_note')">
            <MpInput v-model="form.sourceNote" autocomplete="off" :placeholder="t('nutrition.food.form.sourceNoteHint')" />
          </MpField>
        </div>
      </MpCard>

      <MpCard :title="t('nutrition.food.portions')" icon="duotone-scales" tone="weight">
        <div class="flex flex-col gap-3">
          <MpCardNote>{{ t('nutrition.food.form.portionsHint') }}</MpCardNote>
          <div v-for="(p, i) in form.portions" :key="p.key" class="flex flex-col gap-1">
            <div class="grid grid-cols-[minmax(0,1fr)_minmax(0,1fr)_auto] gap-2 items-center">
              <MpInput
                :id="`${p.key}-unit`"
                v-model="p.unit"
                autocomplete="off"
                :disabled="p.readonly"
                :invalid="!!portionError(i, 'unit')"
                :placeholder="t('nutrition.food.form.portionUnitHint')"
                :aria-label="t('nutrition.food.form.portionUnit')"
              />
              <MpInputGroup unit="g">
                <MpInput
                  :id="`${p.key}-grams`"
                  v-model="p.grams"
                  num
                  align="end"
                  inputmode="decimal"
                  autocomplete="off"
                  placeholder="—"
                  :disabled="p.readonly"
                  :invalid="!!portionError(i, 'grams')"
                  :aria-label="t('nutrition.food.form.portionGrams', { unit: p.unit || '…' })"
                />
              </MpInputGroup>
              <MpButton v-if="!p.readonly" variant="ghost" icon="regular-trash" :label="t('nutrition.food.form.removePortion', { unit: p.unit || '…' })" @click="removePortion(i)" />
              <MpBadge v-else size="sm">{{ t('nutrition.pantry.shared') }}</MpBadge>
            </div>
            <MpCardNote v-if="portionError(i, 'unit') || portionError(i, 'grams')" tone="watch">{{ portionError(i, 'unit') ?? portionError(i, 'grams') }}</MpCardNote>
          </div>
          <MpChipRow :label="t('nutrition.food.form.quickUnits')" wrap>
            <MpChip v-for="u in quickUnits" :key="u" size="sm" variant="outline" @click="addPortion(u)">+ {{ words.unit(u) }}</MpChip>
          </MpChipRow>
          <div>
            <MpButton variant="secondary" size="sm" icon="regular-plus" @click="addPortion()">{{ t('nutrition.food.form.addPortion') }}</MpButton>
          </div>
        </div>
      </MpCard>

      <MpCard :title="t('nutrition.food.form.aliases')" icon="duotone-magnifying-glass" tone="info">
        <div class="flex flex-col gap-3">
          <MpChipRow v-if="food?.aliases.length" :label="t('nutrition.food.form.aliases')" wrap>
            <MpChip v-for="a in food.aliases" :key="a" size="sm">{{ a }}</MpChip>
          </MpChipRow>
          <MpField :label="t('nutrition.food.form.aliasesAdd')" optional :hint="t('nutrition.food.form.aliasesHint')">
            <MpInput v-model="form.aliases" autocomplete="off" />
          </MpField>
        </div>
      </MpCard>

      <div class="flex flex-wrap justify-end gap-2">
        <MpButton variant="ghost" @click="emit('cancel')">{{ t('nutrition.pantry.cancel') }}</MpButton>
        <MpButton variant="primary" type="submit" icon="bold-check" :loading="busy">{{ busy ? t('nutrition.pantry.saving') : isNew ? t('nutrition.food.form.create') : t('nutrition.pantry.save') }}</MpButton>
      </div>
    </div>
  </form>
</template>
