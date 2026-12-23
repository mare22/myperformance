<script setup lang="ts">
import { useI18n } from 'vue-i18n'

/**
 * theme: `.mp-quickadd` (sport.css) - kcal and macros without a food. v-model holds the four texts
 * as typed (either decimal separator; parse with `parseDecimal`): an empty field is unknown, never 0
 * (placeholder "—"). `invalid` marks fields by key. Slot `actions` holds the buttons (submit = save).
 */
defineProps<{
  hint?: string
  invalid?: Partial<Record<'kcal' | 'protein' | 'carbs' | 'fat', boolean>>
}>()
const model = defineModel<{ kcal: string; protein: string; carbs: string; fat: string }>({ required: true })
const emit = defineEmits<{ submit: [] }>()
const { t } = useI18n()
const FIELDS = [
  { key: 'kcal', tone: 'kcal', mode: 'decimal' },
  { key: 'protein', tone: 'protein', mode: 'decimal' },
  { key: 'carbs', tone: 'carbs', mode: 'decimal' },
  { key: 'fat', tone: 'fat', mode: 'decimal' },
] as const
</script>

<template>
  <form class="mp-quickadd" novalidate @submit.prevent="emit('submit')">
    <div class="mp-quickadd__fields">
      <label v-for="field in FIELDS" :key="field.key" class="mp-quickadd__field" :data-tone="field.tone">
        <span>{{ t(`ui.quickadd.${field.key}`) }}</span>
        <input v-model="model[field.key]" class="mp-quickadd__input" :inputmode="field.mode" placeholder="—" :aria-invalid="invalid?.[field.key] ? 'true' : undefined" />
      </label>
    </div>
    <span v-if="hint" class="mp-quickadd__hint">{{ hint }}</span>
    <div v-if="$slots.actions" class="mp-quickadd__row"><slot name="actions" /></div>
  </form>
</template>
