<script setup lang="ts">
import { computed, useSlots } from 'vue'
import type { RouteLocationRaw } from 'vue-router'
import MpIcon from './MpIcon.vue'
import type { IconName } from './icons'
import { bool, flag, type Tone } from './types'
import { useAction } from './useAction'

/**
 * theme: `.mp-btn` (actions.css). One `primary` per screen; `danger` only destroys; `soft` and
 * `ghost` follow `tone`. Icon-only: give `label` (it becomes the aria-label) and no text. With
 * `to`/`href` it is a link that looks like a button. The default slot (the visible text) is
 * rendered inside `.mp-btn__label`, so a button with text never matches the icon-only rule.
 */
const props = withDefaults(
  defineProps<{
    variant?: 'primary' | 'secondary' | 'ghost' | 'danger' | 'soft'
    size?: 'sm' | 'md' | 'lg'
    tone?: Tone
    /** full width */
    block?: boolean
    /** the label carries typed text (a name, a search): it wraps inside the button, three lines at most */
    wrap?: boolean
    /** spinner before the label; the label should say what is happening ("Saving…") */
    loading?: boolean
    disabled?: boolean
    /** leading icon */
    icon?: IconName
    /** trailing icon (e.g. bold-arrow-right) */
    iconEnd?: IconName
    /** icon-only buttons: the accessible name (never set it on a button with visible text) */
    label?: string
    type?: 'button' | 'submit' | 'reset'
    pressed?: boolean
    /** a count after the label (`.mp-count`, e.g. active filters); null/undefined draws none */
    count?: number | string | null
    to?: RouteLocationRaw
    href?: string
  }>(),
  { type: 'button', pressed: undefined },
)

const slots = useSlots()
const action = useAction(props, 'button')
const iconOnly = computed(() => !slots.default && props.label !== undefined)
</script>

<template>
  <component
    :is="action.tag.value"
    class="mp-btn"
    :href="action.href.value"
    :type="action.isLink.value ? undefined : type"
    :disabled="action.isLink.value ? undefined : disabled"
    :aria-disabled="action.isLink.value && disabled ? 'true' : undefined"
    :data-variant="variant"
    :data-size="size"
    :data-tone="tone"
    :data-block="flag(block)"
    :data-wrap="flag(wrap)"
    :data-state="loading ? 'loading' : undefined"
    :aria-busy="loading ? 'true' : undefined"
    :aria-pressed="pressed === undefined ? undefined : bool(pressed)"
    :aria-label="iconOnly ? label : undefined"
    @click="action.navigate"
  >
    <span v-if="loading" class="mp-spinner" aria-hidden="true" />
    <MpIcon v-else-if="icon" :name="icon" />
    <span v-if="slots.default" class="mp-btn__label"><slot /></span>
    <span v-if="count !== undefined && count !== null" class="mp-count">{{ count }}</span>
    <MpIcon v-if="iconEnd" :name="iconEnd" />
  </component>
</template>
