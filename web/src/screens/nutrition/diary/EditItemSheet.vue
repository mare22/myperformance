<script setup lang="ts">
import { computed, ref, useId, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import {
  MEAL_SLOTS,
  useAttachPhotosMutation,
  useDeletePhotoMutation,
  useFoodQuery,
  usePatchMealItemMutation,
  usePatchMealMutation,
  usePatchPhotoMutation,
  writeErrorFields,
  type Meal,
  type MealItem,
  type MealItemPatch,
  type MealSlot,
} from '../../../api/nutrition'
import {
  MpAlert,
  MpButton,
  MpCardNote,
  MpChipRow,
  MpDropzone,
  MpField,
  MpInput,
  MpInputGroup,
  MpKpi,
  MpKpiGrid,
  MpModal,
  MpPhotoViewer,
  MpPhotos,
  MpQuickadd,
  MpSegmented,
  MpSheet,
  MpStepper,
  type PhotoTile,
} from '../../../components/ui'
import { OutboxRejected } from '../../../lib/outbox'
import { grams as fmtGrams, kcal, num, parseDecimal } from '../../../lib/format'
import { toast } from '../../../lib/toast'
import { usePantryWords } from '../pantry/pantry'
import { choiceFor, isMassUnit, itemPreview, mealName, recipeByWeight, unitChoices, viewerPhotos, type UnitChoice } from './diary'
import { MAX_PHOTOS, usePhotoDraft } from './usePhotoDraft'

/**
 * Tap a row of the day: its amount and unit (a food or a costed line rescales its own frozen
 * numbers), the servings of a recipe serving (or its grams, when the serving's mass is known), a quick add's numbers, the meal's slot - and delete.
 * The preview is the item's own numbers times the new amount (what the server will store); the
 * save sends only what changed, with the version it was made against (409 = changed elsewhere). A
 * sentence still waiting is shown verbatim (it is never edited): its slot can move, or it goes.
 * The meal's photos: open one full screen, say what it is (Dish / Label), delete it (asked
 * first), add more - the button, a paste or a drop; each goes up and onto the meal at once.
 * "Copy" (a costed row, not a waiting sentence: it has no numbers yet) hands the row to the copy
 * sheet - the way to it for a mouse, a keyboard and a screen reader, where the diary's swipe is not.
 * A copy is of the row as saved, so while the sheet holds a change not saved (`unsaved`) Copy waits,
 * and says why to a screen reader.
 */
const props = defineProps<{ row: { meal: Meal; item: MealItem | null } | null }>()
const open = defineModel<boolean>('open', { default: false })
const emit = defineEmits<{ remove: [meal: Meal, item: MealItem | null]; copy: [meal: Meal, item: MealItem] }>()
const { t, te } = useI18n()
const words = usePantryWords()

const patchMeal = usePatchMealMutation()
const patchItem = usePatchMealItemMutation()

const meal = computed(() => props.row?.meal ?? null)
const item = computed(() => props.row?.item ?? null)
const kind = computed(() => {
  const it = item.value
  if (!it) return 'pending' as const
  if (it.kind === 'quick') return 'quick' as const
  if (it.kind === 'recipe') return 'recipe' as const
  return 'amount' as const
})

const food = useFoodQuery(() => (kind.value === 'amount' ? (item.value?.food_id ?? null) : null))

/** the units this item can be counted in: the food's own (when we know it), else only its own unit */
const choices = computed<UnitChoice[]>(() => {
  const it = item.value
  if (!it) return []
  const f = food.data.value
  if (f) return unitChoices(f)
  const each = it.grams !== null && it.amount ? it.grams / it.amount : 1
  return [{ key: 'own', unit: it.unit ?? 'g', portionId: null, gramsEach: each, mass: isMassUnit(it.unit) }]
})

// ---- form state (reset whenever another row opens)
const slot = ref<MealSlot | null>(null)
const amountText = ref('')
const choiceKey = ref<string>('')
const servings = ref<number | null>(1)
/** a recipe serving by weight: the mass of one serving is what the item weighed per serving */
type RecipeMode = 'servings' | 'g'
const recipeMode = ref<RecipeMode>('servings')
const recipeGramsText = ref('')
const quick = ref({ kcal: '', protein: '', carbs: '', fat: '' })
const quickName = ref('')
const errors = ref<Record<string, string[]>>({})
const saving = ref(false)

function text(v: number | null | undefined, digits = 1): string {
  if (v === null || v === undefined) return ''
  return num(v, Number.isInteger(v) ? 0 : digits)
}

watch(
  () => [props.row?.meal.id, props.row?.item?.id, open.value] as const,
  () => {
    const it = item.value
    slot.value = meal.value?.slot ?? null
    amountText.value = text(it?.amount ?? it?.grams ?? null)
    choiceKey.value = ''
    servings.value = it?.servings ?? it?.amount ?? 1
    recipeMode.value = it && recipeByWeight(it) ? 'g' : 'servings'
    recipeGramsText.value = text(it?.grams ?? null)
    quick.value = { kcal: text(it?.kcal ?? null, 0), protein: text(it?.protein_g), carbs: text(it?.carb_g), fat: text(it?.fat_g) }
    quickName.value = it?.name ?? ''
    errors.value = {}
  },
  { immediate: true },
)

const original = computed(() => choiceFor(choices.value, item.value?.unit) ?? choices.value[0] ?? null)
const choice = computed(() => choices.value.find((c) => c.key === choiceKey.value) ?? original.value)
const unitOptions = computed(() =>
  choices.value.map((c) => ({ value: c.key, label: c.mass ? words.unit(c.unit) : `${words.unit(c.unit)} · ${fmtGrams(c.gramsEach)} g` })),
)
const choiceModel = computed({
  get: () => choice.value?.key ?? '',
  set: (v: string | number | (string | number)[] | null | undefined) => {
    if (typeof v === 'string') choiceKey.value = v
  },
})

const servingG = computed(() => {
  const it = item.value
  const s = it?.servings ?? it?.amount ?? null
  return kind.value === 'recipe' && it && it.grams !== null && it.grams > 0 && s !== null && s > 0 ? it.grams / s : null
})
const recipeGrams = computed(() => parseDecimal(recipeGramsText.value))
const recipeGramsValid = computed(() => recipeGrams.value !== null && !Number.isNaN(recipeGrams.value) && recipeGrams.value > 0)
const byGrams = computed(() => servingG.value !== null && recipeMode.value === 'g')
const recipeModes = computed(() => [
  { value: 'servings' as const, label: t('nutrition.diary.add.recipeByServings') },
  { value: 'g' as const, label: t('nutrition.diary.add.recipeByGrams') },
])
const recipeModeModel = computed({
  get: () => recipeMode.value,
  set: (v: RecipeMode | undefined) => {
    if (!v || v === recipeMode.value || servingG.value === null) return
    if (v === 'g') recipeGramsText.value = text((servings.value ?? 1) * servingG.value, 0)
    else if (recipeGramsValid.value) servings.value = Math.min(60, Math.max(0.5, Math.round((recipeGrams.value! / servingG.value) * 2) / 2))
    recipeMode.value = v
  },
})

const amount = computed(() => parseDecimal(amountText.value))
const amountValid = computed(() => amount.value !== null && !Number.isNaN(amount.value) && amount.value > 0)
const rescalable = computed(() => (item.value?.grams ?? 0) > 0 || (item.value?.amount ?? 0) > 0)

/** the factor the server will rescale this item's own numbers by */
const factor = computed<number | null>(() => {
  const it = item.value
  if (!it) return null
  if (kind.value === 'recipe') {
    if (byGrams.value) return recipeGramsValid.value ? recipeGrams.value! / it.grams! : null
    const old = it.servings ?? it.amount ?? 1
    return servings.value && servings.value > 0 ? servings.value / old : null
  }
  if (kind.value !== 'amount' || !amountValid.value || !choice.value) return null
  if (it.grams && it.grams > 0) return (amount.value! * choice.value.gramsEach) / it.grams
  if (it.amount && it.amount > 0) return amount.value! / it.amount
  return null
})

const preview = computed(() => {
  const it = item.value
  if (!it) return null
  if (kind.value === 'quick') {
    const n = (s: string) => {
      const v = parseDecimal(s)
      return v === null || Number.isNaN(v) ? null : v
    }
    return { kcal: n(quick.value.kcal), protein_g: n(quick.value.protein), carb_g: n(quick.value.carbs), fat_g: n(quick.value.fat) }
  }
  return factor.value === null ? null : itemPreview(it, factor.value)
})

const tiles = computed(() => {
  const p = preview.value
  return [
    { key: 'kcal', label: t('nutrition.diary.preview.kcal'), tone: 'kcal' as const, value: p?.kcal == null ? null : kcal(p.kcal) },
    { key: 'p', label: t('nutrition.diary.preview.protein'), tone: 'protein' as const, value: p?.protein_g == null ? null : fmtGrams(p.protein_g), unit: 'g' },
    { key: 'c', label: t('nutrition.diary.preview.carbs'), tone: 'carbs' as const, value: p?.carb_g == null ? null : fmtGrams(p.carb_g), unit: 'g' },
    { key: 'f', label: t('nutrition.diary.preview.fat'), tone: 'fat' as const, value: p?.fat_g == null ? null : fmtGrams(p.fat_g), unit: 'g' },
  ]
})

const slotOptions = computed(() => MEAL_SLOTS.map((s) => ({ value: s, label: t(`nutrition.diary.slot.${s}`) })))
const slotModel = computed({
  get: () => slot.value ?? undefined,
  set: (v: MealSlot | undefined) => {
    slot.value = v ?? null
  },
})

/** the item's changed fields only (an untouched field is never sent) */
const itemPatch = computed<MealItemPatch | null>(() => {
  const it = item.value
  if (!it) return null
  const patch: MealItemPatch = {}
  if (kind.value === 'recipe') {
    if (byGrams.value) {
      if (recipeGramsValid.value && recipeGrams.value !== it.grams) patch.grams = recipeGrams.value!
    } else if (servings.value !== null && servings.value !== (it.servings ?? it.amount)) patch.servings = servings.value
  } else if (kind.value === 'quick') {
    const n = (s: string) => {
      const v = parseDecimal(s)
      return v === null || Number.isNaN(v) ? null : v
    }
    const kc = n(quick.value.kcal)
    if (kc !== null && kc !== it.kcal) patch.kcal = kc
    if (n(quick.value.protein) !== it.protein_g) patch.protein_g = n(quick.value.protein)
    if (n(quick.value.carbs) !== it.carb_g) patch.carb_g = n(quick.value.carbs)
    if (n(quick.value.fat) !== it.fat_g) patch.fat_g = n(quick.value.fat)
    if (quickName.value.trim() !== it.name) patch.name = quickName.value.trim()
  } else if (amountValid.value && choice.value) {
    const unitChanged = choice.value.key !== original.value?.key
    if (unitChanged || amount.value !== (it.amount ?? it.grams)) {
      patch.amount = amount.value!
      if (unitChanged) {
        if (choice.value.portionId !== null) patch.portion_id = choice.value.portionId
        else patch.unit = choice.value.unit
      }
    }
  }
  return Object.keys(patch).length ? patch : null
})

const slotChanged = computed(() => !!meal.value && slot.value !== meal.value.slot)
const quickInvalid = computed(() => {
  if (kind.value !== 'quick') return {}
  const bad = (s: string) => {
    const v = parseDecimal(s)
    return v !== null && (Number.isNaN(v) || v < 0)
  }
  const kc = parseDecimal(quick.value.kcal)
  return { kcal: kc === null || Number.isNaN(kc) || kc < 0, protein: bad(quick.value.protein), carbs: bad(quick.value.carbs), fat: bad(quick.value.fat) }
})
const invalid = computed(
  () =>
    (kind.value === 'amount' && rescalable.value && !amountValid.value) ||
    (byGrams.value && !recipeGramsValid.value) ||
    Object.values(quickInvalid.value).some(Boolean),
)
const dirty = computed(() => slotChanged.value || itemPatch.value !== null)
/** anything typed and not saved: also what cannot be saved as it stands (an emptied amount), which `dirty` leaves out */
const unsaved = computed(() => dirty.value || invalid.value || (kind.value === 'recipe' && !byGrams.value && servings.value === null))

const servingsDigits = computed(() => (servings.value !== null && !Number.isInteger(servings.value) ? 1 : 0))

function errorText(field: string): string | undefined {
  const code = errors.value[field]?.[0]
  if (!code) return undefined
  return t(`nutrition.diary.errors.${code}`, t('nutrition.diary.errors.invalid'))
}

async function save(): Promise<void> {
  const m = meal.value
  const it = item.value
  if (!m || saving.value || invalid.value || !dirty.value) return
  saving.value = true
  errors.value = {}
  try {
    // the meal first: an item edit touches its meal, so the other order would read as stale
    if (slotChanged.value) await patchMeal.mutateAsync({ id: m.id, patch: { slot: slot.value, ...(m.updated_at ? { updated_at: m.updated_at } : {}) } })
    if (it && itemPatch.value) await patchItem.mutateAsync({ id: it.id, patch: { ...itemPatch.value, ...(it.updated_at ? { updated_at: it.updated_at } : {}) } })
    open.value = false
  } catch (error) {
    if (error instanceof OutboxRejected && error.error.status === 409) {
      toast({ title: t('nutrition.diary.toast.stale'), tone: 'watch' })
      open.value = false
    } else {
      errors.value = writeErrorFields(error)
      if (!Object.keys(errors.value).length) toast({ title: t('nutrition.diary.toast.saveFailed'), tone: 'watch' })
    }
  } finally {
    saving.value = false
  }
}

function remove(): void {
  if (!meal.value) return
  emit('remove', meal.value, item.value)
  open.value = false
}

/** the row as saved goes to the copy sheet; with a change not saved, Copy is disabled until it is saved or undone */
const copyWaitsId = `copy-waits-${useId()}`
function copy(): void {
  if (!meal.value || !item.value || unsaved.value) return
  emit('copy', meal.value, item.value)
  open.value = false
}

const title = computed(() => {
  const it = item.value
  if (!it) return meal.value ? mealName(meal.value, t) : ''
  if (it.kind === 'quick' && !it.name) return t('nutrition.diary.quickName')
  return it.name
})
const subtitle = computed(() => {
  const slotName = meal.value?.slot ? t(`nutrition.diary.slot.${meal.value.slot}`) : t('nutrition.diary.slot.none')
  return item.value ? slotName : `${slotName} · ${t(meal.value?.status === 'needs_input' ? 'nutrition.diary.needsInput' : 'nutrition.diary.pending')}`
})
const otherItems = computed(() => (meal.value ? Math.max(0, meal.value.items.length - 1) : 0))

// ---- photos ------------------------------------------------------------------------------------

const attach = useAttachPhotosMutation()
const patchPhoto = usePatchPhotoMutation()
const deletePhoto = useDeletePhotoMutation()
const saved = computed(() => meal.value?.photos ?? [])
/** a meal on the server (not one still drawn or waiting in the outbox) can take photos */
const photoable = computed(() => !!meal.value && meal.value.id > 0 && !meal.value.optimistic && !meal.value.queued)
const draft = usePhotoDraft({ room: () => MAX_PHOTOS - saved.value.length })
const photoError = ref<string | null>(null)
watch(open, (isOpen) => {
  if (!isOpen) {
    draft.clear()
    photoError.value = null
  }
})

function refusal(error: unknown): string {
  const fields = writeErrorFields(error)
  const code = (error instanceof OutboxRejected ? error.error.code : null) ?? Object.values(fields)[0]?.[0] ?? null
  return code && te(`nutrition.photos.errors.${code}`) ? t(`nutrition.photos.errors.${code}`) : t('nutrition.diary.toast.saveFailedText')
}

// an upload that is up goes onto the meal at once (its kind as it is now)
const attaching = new Set<string>()
watch(
  () => draft.done.value.map((p) => p.key),
  async (keys) => {
    const m = meal.value
    if (!m || m.id <= 0) return
    for (const key of keys) {
      if (attaching.has(key)) continue
      attaching.add(key)
      const refs = draft.refs([key])
      try {
        await attach.mutateAsync({ mealId: m.id, photos: refs })
        draft.release([key])
      } catch (error) {
        photoError.value = refusal(error)
        draft.remove(key)
      } finally {
        attaching.delete(key)
      }
    }
  },
)

const photoTilesAll = computed<PhotoTile[]>(() => [
  ...saved.value.map((p) => ({ key: p.id, src: p.thumb_url, kind: p.kind })),
  ...draft.tiles.value,
])
const photoAlert = computed(() => {
  if (photoError.value) return photoError.value
  const code = draft.error.value
  return code ? t(`nutrition.photos.errors.${code}`, t('nutrition.photos.errors.failed')) : null
})
function addPhotos(files: File[]): void {
  if (!photoable.value) return
  photoError.value = null
  const { left } = draft.add(files)
  if (left > 0) photoError.value = t('nutrition.photos.tooMany', { n: MAX_PHOTOS })
}

async function toggleSavedKind(id: number): Promise<void> {
  const p = saved.value.find((x) => x.id === id)
  if (!p) return
  try {
    await patchPhoto.mutateAsync({ id, kind: p.kind === 'food_label' ? 'meal' : 'food_label' })
  } catch (error) {
    photoError.value = refusal(error)
  }
}
function onKind(key: string | number): void {
  if (typeof key === 'number') void toggleSavedKind(key)
  else draft.toggleKind(key)
}

const confirmOpen = ref(false)
const confirmId = ref<number | null>(null)
function onRemove(key: string | number): void {
  if (typeof key === 'string') return draft.remove(key)
  confirmId.value = key
  viewerOpen.value = false
  confirmOpen.value = true
}
async function removeSaved(): Promise<void> {
  const id = confirmId.value
  confirmOpen.value = false
  if (id === null || !meal.value) return
  try {
    await deletePhoto.mutateAsync({ id, date: meal.value.local_date })
    toast({ title: t('nutrition.photos.deleted'), tone: 'info' })
  } catch (error) {
    photoError.value = refusal(error)
  }
}

const viewerOpen = ref(false)
const viewerIndex = ref(0)
const viewerList = computed(() => {
  const m = meal.value
  const context = m?.slot ? t(`nutrition.diary.slot.${m.slot}`) : undefined
  return viewerPhotos(
    [
      ...saved.value.map((p) => ({ key: p.id as string | number, src: p.url, kind: p.kind as string })),
      ...draft.items.value.filter((p) => p.preview).map((p) => ({ key: p.key, src: p.preview!, kind: p.kind })),
    ],
    t,
    context,
  )
})
function openPhoto(index: number): void {
  const key = photoTilesAll.value[index]?.key
  const at = viewerList.value.findIndex((v) => v.key === key)
  if (at < 0) return
  viewerIndex.value = at
  viewerOpen.value = true
}
</script>

<template>
  <MpSheet v-model:open="open" :title="title" :subtitle="subtitle" icon="duotone-bowl-food" tone="kcal">
    <MpDropzone v-if="row" :hint="t('nutrition.photos.drop')" :disabled="!photoable" @files="addPhotos">
    <div class="flex flex-col gap-4">
      <!-- a sentence waiting to be processed: verbatim, never edited -->
      <MpCardNote v-if="kind === 'pending'" tone="watch">{{ t('nutrition.diary.edit.pendingNote') }}</MpCardNote>

      <!-- a food or a costed line: amount and unit -->
      <template v-else-if="kind === 'amount'">
        <MpField v-if="rescalable" :label="t('nutrition.diary.edit.amount')" :error="errorText('amount') ?? errorText('unit') ?? errorText('portion_id')">
          <MpInputGroup size="lg" :unit="words.unit(choice?.unit)">
            <MpInput v-model="amountText" num inputmode="decimal" enterkeyhint="done" autocomplete="off" size="lg" :invalid="!amountValid" @keydown.enter.prevent="save" />
          </MpInputGroup>
        </MpField>
        <MpCardNote v-else>{{ t('nutrition.diary.edit.notRescalable') }}</MpCardNote>
        <MpChipRow v-if="rescalable && unitOptions.length > 1" v-model="choiceModel" :label="t('nutrition.diary.edit.unit')" :options="unitOptions" wrap />
      </template>

      <!-- a recipe serving: servings from its frozen per-serving figures -->
      <template v-else-if="kind === 'recipe'">
        <MpSegmented v-if="servingG !== null" v-model="recipeModeModel" :label="t('nutrition.diary.add.recipeBy')" :options="recipeModes" size="sm" block />
        <MpField v-if="byGrams" :label="t('nutrition.diary.edit.amount')" :error="errorText('grams')">
          <MpInputGroup size="lg" :unit="words.unit('g')">
            <MpInput v-model="recipeGramsText" num inputmode="decimal" enterkeyhint="done" autocomplete="off" size="lg" :invalid="!recipeGramsValid" @keydown.enter.prevent="save" />
          </MpInputGroup>
        </MpField>
        <MpField v-else :label="t('nutrition.diary.edit.servings')" label-tag="span" :error="errorText('servings')">
          <MpStepper v-model="servings" :label="t('nutrition.diary.edit.servings')" :step="0.5" :min="0.5" :max="60" :digits="servingsDigits" size="lg" block tone="kcal" />
        </MpField>
        <MpCardNote v-if="row.meal.recipe?.stale || row.meal.recipe?.gone">{{ t(row.meal.recipe?.gone ? 'nutrition.diary.edit.recipeGone' : 'nutrition.diary.edit.recipeStale') }}</MpCardNote>
      </template>

      <!-- a quick add: its own numbers and words -->
      <template v-else-if="kind === 'quick'">
        <MpField :label="t('nutrition.diary.quick.label')" optional>
          <MpInput v-model="quickName" autocomplete="off" @keydown.enter.prevent="save" />
        </MpField>
        <MpQuickadd v-model="quick" :hint="t('nutrition.diary.quick.hint')" :invalid="quickInvalid" @submit="save" />
      </template>

      <MpKpiGrid v-if="kind !== 'pending' && kind !== 'quick'" :cols="4">
        <MpKpi v-for="tile in tiles" :key="tile.key" size="sm" :label="tile.label" :value="tile.value" :unit="tile.unit" :tone="tile.tone" />
      </MpKpiGrid>

      <MpField :label="t('nutrition.diary.edit.slot')" label-tag="span" :hint="otherItems ? t('nutrition.diary.edit.movesMeal', { n: otherItems + 1 }) : undefined">
        <MpSegmented v-model="slotModel" :label="t('nutrition.diary.edit.slot')" :options="slotOptions" variant="accent" tone="accent" block />
      </MpField>

      <MpField v-if="photoable || saved.length" :label="t('nutrition.photos.field')" label-tag="span">
        <MpPhotos
          :items="photoTilesAll"
          :label="t('nutrition.photos.label')"
          :removable="photoable"
          :kind-toggle="photoable"
          :add-label="photoable && photoTilesAll.length < MAX_PHOTOS ? t('nutrition.photos.add') : undefined"
          @files="addPhotos"
          @open="openPhoto"
          @remove="onRemove"
          @kind="onKind"
          @retry="(k) => draft.retry(String(k))"
        />
      </MpField>
      <MpAlert v-if="photoAlert" tone="watch" variant="compact" :text="photoAlert" />
    </div>
    </MpDropzone>
    <template #footer>
      <MpButton variant="danger" icon="regular-trash" @click="remove">{{ t('nutrition.diary.edit.delete') }}</MpButton>
      <MpButton v-if="item" variant="secondary" icon="regular-copy" :disabled="unsaved" :aria-describedby="unsaved ? copyWaitsId : undefined" @click="copy">{{ t('nutrition.diary.edit.copy') }}</MpButton>
      <span v-if="item && unsaved" :id="copyWaitsId" class="sr-only">{{ t('nutrition.diary.edit.copyWaits') }}</span>
      <MpButton variant="primary" :disabled="!dirty || invalid" :loading="saving" @click="save">{{ t('nutrition.diary.edit.save') }}</MpButton>
    </template>
  </MpSheet>

  <MpPhotoViewer v-model:open="viewerOpen" v-model:index="viewerIndex" :photos="viewerList" :label="t('nutrition.photos.viewer')">
    <template v-if="photoable" #actions="{ photo }">
      <template v-if="typeof photo.key === 'number'">
        <MpButton variant="secondary" size="sm" :icon="photo.kind === 'food_label' ? 'regular-bowl-food' : 'regular-receipt'" @click="onKind(photo.key)">{{
          t(photo.kind === 'food_label' ? 'nutrition.photos.makeMeal' : 'nutrition.photos.makeLabel')
        }}</MpButton>
        <MpButton variant="ghost" size="sm" icon="regular-trash" @click="onRemove(photo.key)">{{ t('nutrition.photos.delete') }}</MpButton>
      </template>
    </template>
  </MpPhotoViewer>

  <MpModal v-model:open="confirmOpen" variant="confirm" :title="t('nutrition.photos.deleteTitle')" icon="duotone-trash" tone="watch" size="sm">
    <p>{{ t('nutrition.photos.deleteText') }}</p>
    <template #footer>
      <MpButton variant="ghost" @click="confirmOpen = false">{{ t('nutrition.photos.cancel') }}</MpButton>
      <MpButton variant="danger" icon="regular-trash" @click="removeSaved">{{ t('nutrition.photos.deleteConfirm') }}</MpButton>
    </template>
  </MpModal>
</template>
