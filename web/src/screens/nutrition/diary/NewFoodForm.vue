<script setup lang="ts">
import { computed, nextTick, onMounted, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { useCreateFoodMutation, writeErrorFields, type FoodRow } from '../../../api/nutrition'
import { MpButton, MpCardNote, MpField, MpFieldRow, MpInput, MpInputGroup, MpQuickadd, MpRow } from '../../../components/ui'
import { parseDecimal } from '../../../lib/format'
import { toast } from '../../../lib/toast'

/**
 * "Nema je u ostavi": a new food of one's own, right in the add flow - its name (what was typed),
 * composition per 100 g (kcal required; an empty macro is unknown, never 0) and, if it is counted in
 * pieces, one portion (unit -> grams). Saved as the user's own (source athlete); then the portion
 * step opens with it. Everything else about a food (aliases, label photo, more portions) lives on
 * Namirnice: "Otvori celu formu" hands the typed name over to its form.
 */
const props = defineProps<{ name: string; barcode?: string | null }>()
const emit = defineEmits<{ back: []; created: [food: FoodRow] }>()
const { t } = useI18n()
const create = useCreateFoodMutation()

const name = ref(props.name.trim())
const per = ref({ kcal: '', protein: '', carbs: '', fat: '' })
const unit = ref('')
const unitGrams = ref('')
const errors = ref<Record<string, string[]>>({})
const busy = ref(false)
const root = ref<HTMLElement | null>(null)

onMounted(async () => {
  await nextTick()
  root.value?.querySelector<HTMLInputElement>(name.value ? '.mp-quickadd__input' : 'input')?.focus({ preventScroll: true })
})

function value(text: string): number | null {
  const v = parseDecimal(text)
  return v === null || Number.isNaN(v) ? null : v
}
function bad(text: string, max: number): boolean {
  const v = parseDecimal(text)
  return v !== null && (Number.isNaN(v) || v < 0 || v > max)
}

const invalid = computed(() => ({
  kcal: per.value.kcal.trim() === '' || bad(per.value.kcal, 950),
  protein: bad(per.value.protein, 100),
  carbs: bad(per.value.carbs, 100),
  fat: bad(per.value.fat, 100),
}))
const portionBad = computed(() => (unit.value.trim() !== '') !== (unitGrams.value.trim() !== '') || bad(unitGrams.value, 5000) || (value(unitGrams.value) ?? 1) <= 0)
const canSave = computed(() => !busy.value && name.value.trim() !== '' && !Object.values(invalid.value).some(Boolean) && !portionBad.value)

function errorText(field: string): string | undefined {
  const code = errors.value[field]?.[0]
  return code ? t(`nutrition.diary.errors.${code}`, t('nutrition.diary.errors.invalid')) : undefined
}

async function save(): Promise<void> {
  if (!canSave.value) return
  busy.value = true
  errors.value = {}
  try {
    const outcome = await create.mutateAsync({
      name: name.value.trim(),
      source: 'athlete',
      kcal: value(per.value.kcal),
      ...(value(per.value.protein) !== null ? { protein_g: value(per.value.protein) } : {}),
      ...(value(per.value.carbs) !== null ? { carb_g: value(per.value.carbs) } : {}),
      ...(value(per.value.fat) !== null ? { fat_g: value(per.value.fat) } : {}),
      ...(unit.value.trim() ? { portions: [{ unit: unit.value.trim(), grams: value(unitGrams.value) }] } : {}),
      ...(props.barcode ? { barcode: props.barcode } : {}),
    })
    if (outcome.status === 'sent') emit('created', outcome.data.food)
    else {
      toast({ title: t('nutrition.diary.newFood.queued', { name: name.value.trim() }), tone: 'info' })
      emit('back')
    }
  } catch (error) {
    errors.value = writeErrorFields(error)
    if (!Object.keys(errors.value).length) toast({ title: t('nutrition.diary.toast.saveFailed'), tone: 'watch' })
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <div ref="root" class="flex flex-col gap-4">
    <MpRow :title="t('nutrition.diary.newFood.title')" :sub="barcode ? t('nutrition.barcode.newSub', { code: barcode }) : t('nutrition.diary.newFood.sub')">
      <template #leading><MpButton variant="ghost" icon="regular-caret-left" :label="t('nutrition.diary.add.back')" @click="emit('back')" /></template>
    </MpRow>
    <MpField :label="t('nutrition.diary.newFood.name')" :error="errorText('name')">
      <MpInput v-model="name" autocomplete="off" enterkeyhint="next" />
    </MpField>
    <MpQuickadd v-model="per" :hint="t('nutrition.diary.newFood.hint')" :invalid="invalid" @submit="save" />
    <MpCardNote v-if="errorText('kcal') || errorText('protein_g') || errorText('carb_g') || errorText('fat_g')" tone="watch">
      {{ errorText('kcal') ?? errorText('protein_g') ?? errorText('carb_g') ?? errorText('fat_g') }}
    </MpCardNote>
    <MpFieldRow>
      <MpField :label="t('nutrition.diary.newFood.unit')" optional :hint="t('nutrition.diary.newFood.unitHint')">
        <MpInput v-model="unit" autocomplete="off" :invalid="portionBad" />
      </MpField>
      <MpField :label="t('nutrition.diary.newFood.unitGrams')" optional>
        <MpInputGroup unit="g">
          <MpInput v-model="unitGrams" num inputmode="decimal" autocomplete="off" :invalid="portionBad" @keydown.enter.prevent="save" />
        </MpInputGroup>
      </MpField>
    </MpFieldRow>
    <MpButton variant="primary" size="lg" block :disabled="!canSave" :loading="busy" @click="save">{{ t('nutrition.diary.newFood.save') }}</MpButton>
    <!-- the hand-off: everything this short form leaves out lives on the pantry's own form -->
    <MpButton variant="ghost" block icon="regular-note-pencil" :to="{ name: 'nutrition-food-new', query: { ...(name.trim() ? { name: name.trim() } : {}), ...(barcode ? { barcode } : {}) } }">{{ t('nutrition.diary.newFood.fullForm') }}</MpButton>
  </div>
</template>
