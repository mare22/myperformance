<script setup lang="ts">
import { computed, ref, useId } from 'vue'
import { isMissing } from '../../lib/format'
import MpIcon from './MpIcon.vue'
import MpMenu from './MpMenu.vue'
import MpMuscleArt from './MpMuscleArt.vue'
import { DASH } from './exerciseLayout'
import type { IconName } from './icons'
import type { MuscleName } from './muscleArt'
import { bool } from './types'

/**
 * theme: `.mp-exercise` (exercise.css) - the card of one exercise of a gym session. The head is the
 * same in every variant: the picture of the `muscle`, the `name`, a grey line of facts (`sub`: "7
 * sets · 40 reps") and one large number (`value` + `unit`, already formatted; null = the dash) with
 * a medal when it is a `record` (`recordLabel` says it in words).
 * `variant`:
 *  - `fold` (phone): the head opens the card in place, v-model:open;
 *  - `item` (the desktop's list): the whole card is a button (listen to `click`), `selected` marks the
 *    exercise that stands open beside the list; no body;
 *  - `panel` (desktop): the chosen exercise, always open;
 *  - `edit`: always open, no large number; slot `menu` (MpMenuItem rows) puts the "..." button in the
 *    head, `menuLabel` is its accessible name ("More for Bench press").
 * Slots: default (the body: MpExerciseSets) and `foot` (two ghost MpButtons under it).
 * Exposed: `focusMore()` gives the "..." button the focus (after the card was moved, or another removed).
 */
const props = withDefaults(
  defineProps<{
    variant: 'fold' | 'item' | 'panel' | 'edit'
    name: string
    sub: string
    muscle: MuscleName | null
    value?: string | null
    unit?: string
    record?: boolean
    recordLabel?: string
    selected?: boolean
    menuLabel?: string
    headingTag?: 'h3' | 'h4'
  }>(),
  { headingTag: 'h3' },
)
const open = defineModel<boolean>('open', { default: false })
const bodyId = `exercise-${useId()}`
const fold = computed(() => props.variant === 'fold')
const hasBody = computed(() => (fold.value ? open.value : props.variant !== 'item'))

/** The elements of the one head: what can be pressed is a button, and the name is in a heading except inside a list item. */
const tags = computed(() =>
  props.variant === 'item'
    ? { card: 'button', heading: 'span', head: 'span', name: 'span' }
    : fold.value
      ? { card: 'article', heading: props.headingTag, head: 'button', name: 'span' }
      : { card: 'article', heading: 'div', head: 'div', name: props.headingTag },
)
const glyph = computed<IconName | null>(() => (fold.value ? 'bold-caret-down' : props.variant === 'item' ? 'bold-caret-right' : null))

const menuOpen = ref(false)
const more = ref<HTMLButtonElement | null>(null)
function press(): void {
  if (fold.value) open.value = !open.value
}
defineExpose({ focusMore: () => more.value?.focus({ preventScroll: true }) })
</script>

<template>
  <component
    :is="tags.card"
    class="mp-exercise"
    :data-variant="variant"
    :type="variant === 'item' ? 'button' : undefined"
    :aria-current="variant === 'item' && selected ? 'true' : undefined"
  >
    <component :is="tags.heading" class="mp-exercise__heading">
      <component
        :is="tags.head"
        class="mp-exercise__head"
        :type="fold ? 'button' : undefined"
        :aria-expanded="fold ? bool(open) : undefined"
        :aria-controls="fold && open ? bodyId : undefined"
        @click="press"
      >
        <MpMuscleArt :muscle="muscle" />
        <component :is="tags.name" class="mp-exercise__name">{{ name }}</component>
        <span class="mp-exercise__facts">
          <span class="mp-exercise__sub">{{ sub }}</span>
          <span v-if="variant !== 'edit' && value !== undefined" class="mp-exercise__value mp-num">
            <MpIcon v-if="record" name="bold-medal" class="mp-exercise__medal" :label="recordLabel" />
            <span v-if="isMissing(value)" class="mp-exercise__dash">{{ DASH }}</span>
            <template v-else>{{ value }}<span v-if="unit" class="mp-num__unit">{{ unit }}</span></template>
          </span>
        </span>
        <span v-if="glyph" class="mp-exercise__control"><span class="mp-exercise__glyph"><MpIcon :name="glyph" /></span></span>
        <template v-else-if="variant === 'edit' && $slots.menu">
          <button ref="more" type="button" class="mp-exercise__control" aria-haspopup="menu" :aria-expanded="bool(menuOpen)" :aria-label="menuLabel" @click="menuOpen = !menuOpen">
            <span class="mp-exercise__glyph"><MpIcon name="bold-dots-three" /></span>
          </button>
          <MpMenu v-model:open="menuOpen" :label="menuLabel ?? name" :trigger="more" size="lg"><slot name="menu" /></MpMenu>
        </template>
      </component>
    </component>
    <div v-if="hasBody" :id="bodyId" class="mp-exercise__body">
      <slot />
      <div v-if="$slots.foot" class="mp-exercise__foot"><slot name="foot" /></div>
    </div>
  </component>
</template>
