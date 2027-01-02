<script setup lang="ts">
import type { FunctionalComponent } from 'vue'
import { useI18n } from 'vue-i18n'
import { useRouter } from 'vue-router'
import { isMissing } from '../../lib/format'
import MpButton from './MpButton.vue'
import MpIcon from './MpIcon.vue'
import type { IconName } from './icons'
import type { MealItemProps } from './types'
import { useSwipeRows } from './useSwipeRows'

/**
 * theme: `.mp-meal` (sport.css) - one meal slot of the food day. `kcal` null with nothing logged =
 * the empty slot; `floor` prints "≥" before the kcal and each macro (an uncosted item in the slot). Items: `pending` (the athlete's
 * own sentence, waiting to be costed; hatched), `planned` (from the meal plan, with an action; the
 * theme prints the word "Planned:" before its name from `data-prefix`),
 * `skipped`, `queued` (written offline, waiting to be sent). An item with `select` is a button
 * (emits `select` with its key: the edit sheet); with `select` AND `action` (a waiting sentence's
 * "Process") it is a `<div>` whose `.mp-meal__hit` button carries the edit and the action sits
 * beside it - nothing interactive nests. `fresh` makes a row that just arrived glow once. The
 * `item-after` slot (`{ item }`) draws under a row: the `MpProcessing` strip of a waiting sentence.
 * An item with `copyable` or `removable`, swiped left, brings in "Copy" / "Delete" from the right
 * over its amount and kcal, its name left readable (`.mp-meal__swipe`, useSwipeRows: one open row
 * on the page, a tap elsewhere closes it, a drag never selects); they emit `copy` / `remove` with
 * its key. Closed, the actions are inert: the edit sheet is the way to them for a mouse, a keyboard
 * or a screen reader.
 * `macros` puts the slot's macros under the title
 * (values formatted; null = dash). Emits `add`, `secondary` (a second foot action beside "add",
 * `secondaryLabel`), and `action` for a planned item's button. Item shape: `MealItemProps`.
 */
defineProps<{
  title: string
  time?: string
  kcal: string | null
  floor?: boolean
  items: MealItemProps[]
  addLabel?: string
  macroLabels?: { p: string; c: string; f: string }
  /** the slot's macros in the head, already formatted (null = the dash) */
  macros?: { p: string | null; c: string | null; f: string | null }
  secondaryLabel?: string
  secondaryIcon?: IconName
}>()
const emit = defineEmits<{
  add: []
  secondary: []
  action: [key: string | number]
  select: [key: string | number]
  copy: [key: string | number]
  remove: [key: string | number]
}>()
const router = useRouter()
const { t } = useI18n()
const rows = useSwipeRows()
const prefix = (item: MealItemProps) => (item.state === 'planned' ? t('ui.meal.planned') : undefined)
const MACROS = [
  { key: 'p', tone: 'protein', short: 'P' },
  { key: 'c', tone: 'carbs', short: 'UH' },
  { key: 'f', tone: 'fat', short: 'M' },
] as const

/** a row without actions is drawn as it is, with no wrapper around it */
const Bare: FunctionalComponent = (_, { slots }) => slots.default?.()
const swipes = (item: MealItemProps) => !item.to && (!!item.copyable || !!item.removable)
function wrapper(item: MealItemProps): Record<string, unknown> {
  if (!swipes(item)) return {}
  return {
    class: 'mp-meal__swipe',
    'data-open': rows.isOpen(item.key) ? '' : undefined,
    'data-drag': rows.isDragging(item.key) ? '' : undefined,
    'data-peek': rows.state.peek === item.key ? '' : undefined,
    style: rows.offset(item.key),
    // on the wrapper: a drag that starts on the open actions counts too (to the right, it closes them)
    onPointerdown: (event: PointerEvent) => rows.down(event, item.key),
  }
}
/** a tap on the row: the edit sheet, unless it ended a drag or closes the open row */
function choose(item: MealItemProps): void {
  if (rows.consumeClick()) return
  if (rows.isOpen(item.key)) return rows.close()
  emit('select', item.key)
}
function act(item: MealItemProps): void {
  if (!rows.consumeClick()) emit('action', item.key)
}
function swiped(what: 'copy' | 'remove', item: MealItemProps): void {
  if (rows.consumeClick()) return
  rows.close()
  if (what === 'copy') emit('copy', item.key)
  else emit('remove', item.key)
}
</script>

<template>
  <section class="mp-meal" :data-state="!items.length && isMissing(kcal) ? 'empty' : undefined">
    <header class="mp-meal__head">
      <h3 class="mp-meal__title">{{ title }}<span v-if="time" class="mp-meal__time">{{ time }}</span></h3>
      <span class="mp-meal__kcal mp-num" :data-state="floor ? 'floor' : undefined"><span v-if="isMissing(kcal)" class="mp-dash">—</span><template v-else>{{ kcal }}<span class="mp-num__unit">kcal</span></template></span>
      <span v-if="macros" class="mp-meal__macros" :data-state="floor ? 'floor' : undefined">
        <span v-for="m in MACROS" :key="m.key" :data-tone="m.tone">{{ macroLabels?.[m.key] ?? m.short }} <span v-if="isMissing(macros[m.key])" class="mp-dash">—</span><b v-else>{{ macros[m.key] }}</b></span>
      </span>
    </header>
    <template v-for="item in items" :key="item.key">
      <component :is="swipes(item) ? 'div' : Bare" v-bind="wrapper(item)">
        <div v-if="swipes(item)" class="mp-meal__swipe-actions" :inert="!rows.isOpen(item.key)">
          <button v-if="item.copyable" class="mp-meal__swipe-btn" type="button" data-act="copy" :aria-label="t('ui.meal.copyItem', { name: item.name })" @click="swiped('copy', item)">
            <MpIcon name="regular-copy" />{{ t('ui.meal.copy') }}
          </button>
          <button v-if="item.removable" class="mp-meal__swipe-btn" type="button" data-act="delete" :aria-label="t('ui.meal.deleteItem', { name: item.name })" @click="swiped('remove', item)">
            <MpIcon name="regular-trash" />{{ t('ui.meal.delete') }}
          </button>
        </div>
        <!-- tappable AND with its own action: a div, the edit through the stretched hit button -->
        <div v-if="item.select && item.action && !item.to" class="mp-meal__item" :data-state="item.state" :data-fresh="item.fresh ? '' : undefined">
          <button class="mp-meal__hit" type="button" :aria-label="item.label ?? item.name" @click="choose(item)" />
          <span class="mp-meal__name" :data-prefix="prefix(item)">{{ item.name }}</span>
          <span v-if="item.serving" class="mp-meal__serving">{{ item.serving }}</span>
          <span class="mp-meal__item-kcal mp-num"><span v-if="isMissing(item.kcal)" class="mp-dash">—</span><template v-else>{{ item.kcal }}</template></span>
          <MpButton class="mp-meal__item-action" variant="soft" :tone="item.actionTone" size="sm" :icon="item.actionIcon" :loading="item.actionLoading" @click.stop="act(item)">{{ item.action }}</MpButton>
        </div>
        <component
          :is="item.to ? 'a' : item.select ? 'button' : 'div'"
          v-else
          class="mp-meal__item"
          :type="item.select && !item.to ? 'button' : undefined"
          :href="item.to ? router.resolve(item.to).href : undefined"
          :aria-label="item.label"
          :data-state="item.state"
          :data-fresh="item.fresh ? '' : undefined"
         
          @click="item.to ? ($event.preventDefault(), router.push(item.to)) : item.select && choose(item)"
        >
          <span class="mp-meal__name" :data-prefix="prefix(item)">{{ item.name }}</span>
          <span v-if="item.macros" class="mp-meal__item-macros">
            <span v-if="item.serving">{{ item.serving }}</span><span data-tone="protein">{{ macroLabels?.p ?? 'P' }} {{ item.macros.p }}</span><span data-tone="carbs">{{ macroLabels?.c ?? 'UH' }} {{ item.macros.c }}</span><span data-tone="fat">{{ macroLabels?.f ?? 'M' }} {{ item.macros.f }}</span>
          </span>
          <span v-else-if="item.serving" class="mp-meal__serving">{{ item.serving }}</span>
          <span class="mp-meal__item-kcal mp-num"><span v-if="isMissing(item.kcal)" class="mp-dash">—</span><template v-else>{{ item.kcal }}</template></span>
          <MpButton v-if="item.action" class="mp-meal__item-action" variant="soft" :tone="item.actionTone" size="sm" :icon="item.actionIcon" :loading="item.actionLoading" @click.stop="act(item)">{{ item.action }}</MpButton>
        </component>
      </component>
      <slot name="item-after" :item="item" />
    </template>
    <div v-if="addLabel && secondaryLabel" class="mp-meal__actions">
      <button class="mp-meal__add" type="button" @click="emit('add')"><MpIcon name="bold-plus" />{{ addLabel }}</button>
      <button class="mp-meal__add" type="button" data-variant="secondary" @click="emit('secondary')"><MpIcon :name="secondaryIcon ?? 'regular-copy'" />{{ secondaryLabel }}</button>
    </div>
    <button v-else-if="addLabel" class="mp-meal__add" type="button" @click="emit('add')"><MpIcon name="bold-plus" />{{ addLabel }}</button>
  </section>
</template>
