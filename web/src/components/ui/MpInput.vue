<script setup lang="ts">
import { useFieldControl } from './field'

/**
 * theme: `.mp-input` (forms.css) - the control itself: 44 px, 16 px font (52 px / 17 px at `lg`).
 * Numbers: `type="text" inputmode="decimal"` and `num` (display font), `align="end"`; the decimal
 * comma is display, parse it with `parseDecimal`. `multiline` renders a textarea (`mono` for the
 * athlete's own words). `variant="plain"` has no box: the page is the writing surface (a note); with
 * `size="lg"` on one line it is the title. It has no visible label then, so give it an `aria-label`.
 * Every other attribute (name, autocomplete, inputmode...) goes to the control.
 */
const props = defineProps<{
  id?: string
  type?: string
  size?: 'sm' | 'lg'
  variant?: 'plain'
  align?: 'end'
  num?: boolean
  mono?: boolean
  invalid?: boolean
  multiline?: boolean
  rows?: number
}>()
const model = defineModel<string | number | null>()
const field = useFieldControl(props)
</script>

<template>
  <textarea
    v-if="multiline"
    :id="field.id.value"
    v-model="model"
    class="mp-input"
    :class="{ 'mp-num': num, 'mp-mono': mono }"
    :rows="rows ?? 4"
    :data-size="size"
    :data-variant="variant"
    :data-align="align"
    :aria-invalid="field.invalid.value ? 'true' : undefined"
    :aria-describedby="field.describedBy.value"
  />
  <input
    v-else
    :id="field.id.value"
    v-model="model"
    class="mp-input"
    :class="{ 'mp-num': num, 'mp-mono': mono }"
    :type="type ?? 'text'"
    :data-size="size"
    :data-variant="variant"
    :data-align="align"
    :aria-invalid="field.invalid.value ? 'true' : undefined"
    :aria-describedby="field.describedBy.value"
  />
</template>
