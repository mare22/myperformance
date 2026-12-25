<script setup lang="ts">
import { bool } from './types'
import type { RouteLocationRaw } from 'vue-router'
import MpIcon from './MpIcon.vue'
import type { IconName } from './icons'
import { useAction } from './useAction'

/**
 * theme: `.mp-menu__item` (overlays.css) - one row of a menu, sheet menu or drawer. `checked`
 * (true/false) makes it a menuitemradio with the check mark, or with `toggle` a menuitemcheckbox: on
 * or off by itself, not one of several ("Reps per leg"); trailing: `kbd`, `value`, or the
 * `trailing` slot (a count, a status).
 */
const props = withDefaults(defineProps<{
  label: string
  sub?: string
  icon?: IconName
  kbd?: string
  value?: string
  checked?: boolean
  toggle?: boolean
  variant?: 'danger'
  disabled?: boolean
  to?: RouteLocationRaw
  href?: string
}>(), { checked: undefined })
const action = useAction(props, 'button')
</script>

<template>
  <component
    :is="action.tag.value"
    class="mp-menu__item"
    :href="action.href.value"
    :type="action.isLink.value ? undefined : 'button'"
    :role="checked === undefined ? 'menuitem' : toggle ? 'menuitemcheckbox' : 'menuitemradio'"
    :aria-checked="checked === undefined ? undefined : bool(checked)"
    :data-variant="variant"
    :disabled="action.isLink.value ? undefined : disabled"
    @click="action.navigate"
  >
    <MpIcon v-if="icon" :name="icon" />
    <span class="mp-menu__label">{{ label }}<span v-if="sub" class="mp-menu__sub">{{ sub }}</span></span>
    <span v-if="kbd" class="mp-menu__kbd">{{ kbd }}</span>
    <span v-if="value" class="mp-menu__value">{{ value }}</span>
    <slot name="trailing" />
    <MpIcon v-if="checked !== undefined" name="bold-check" class="mp-menu__check" />
  </component>
</template>
