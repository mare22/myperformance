<script setup lang="ts" generic="T extends SearchItem">
import { bool } from './types'
import { computed, ref, useId, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import MpIcon from './MpIcon.vue'
import MpIconTile from './MpIconTile.vue'
import { useFieldControl } from './field'
import type { SearchItem } from './types'

/**
 * theme: `.mp-search` + `.mp-search__menu` (forms.css) - search with autosuggest (food, exercise,
 * activity): type, pick, confirm. The menu is rendered only while open; arrow keys move, Enter picks,
 * Escape closes. The screen filters `items` for the query (the wrapper never searches); an item
 * with `recent` shows the clock instead of its tile. Slots: `item` (custom row content), `footer`.
 * Item shape: `SearchItem` in types.ts.
 */

const props = defineProps<{
  items: T[]
  placeholder?: string
  /** accessible name when there is no MpField label */
  label?: string
  id?: string
  /** shown when the query has no match (default "Nema rezultata.") */
  emptyText?: string
  /** keep the menu closed (e.g. while the query is shorter than 2 letters) */
  closed?: boolean
  size?: 'lg'
}>()
const emit = defineEmits<{ select: [item: T] }>()
const query = defineModel<string>({ default: '' })

const { t } = useI18n()
const field = useFieldControl(props)
const menuId = `search-${useId()}`
const focused = ref(false)
const dismissed = ref(false)
const active = ref(0)

const open = computed(() => focused.value && !dismissed.value && !props.closed && query.value.trim() !== '')
const activeId = computed(() => (open.value && props.items[active.value] ? `${menuId}-${active.value}` : undefined))

watch(
  () => [props.items, query.value],
  () => {
    active.value = 0
    dismissed.value = false
  },
)

function groupStarts(index: number): string | undefined {
  const item = props.items[index]
  if (!item?.group) return undefined
  return index === 0 || props.items[index - 1]?.group !== item.group ? item.group : undefined
}

function pick(item: T): void {
  emit('select', item)
  dismissed.value = true
}

function onKey(event: KeyboardEvent): void {
  if (!open.value) return
  const n = props.items.length
  if (event.key === 'ArrowDown' && n) {
    event.preventDefault()
    active.value = (active.value + 1) % n
  } else if (event.key === 'ArrowUp' && n) {
    event.preventDefault()
    active.value = (active.value - 1 + n) % n
  } else if (event.key === 'Enter' && props.items[active.value]) {
    event.preventDefault()
    pick(props.items[active.value]!)
  } else if (event.key === 'Escape') {
    dismissed.value = true
  }
}

function onBlur(): void {
  // a tap on an option lands before the blur is processed (mousedown.prevent on the menu)
  focused.value = false
}
</script>

<template>
  <div class="mp-search">
    <div class="mp-input-group" :data-size="size">
      <span class="mp-input-group__leading"><MpIcon name="regular-magnifying-glass" /></span>
      <input
        :id="field.id.value"
        v-model="query"
        class="mp-input"
        type="search"
        autocomplete="off"
        :placeholder="placeholder"
        :aria-label="label"
        role="combobox"
        :aria-expanded="bool(open)"
        :aria-controls="menuId"
        aria-autocomplete="list"
        :aria-activedescendant="activeId"
        :aria-describedby="field.describedBy.value"
        @focus="focused = true"
        @blur="onBlur"
        @keydown="onKey"
      />
    </div>
    <ul v-if="open" :id="menuId" class="mp-search__menu" role="listbox" @mousedown.prevent>
      <template v-for="(item, index) in items" :key="item.id">
        <li v-if="groupStarts(index)" class="mp-search__group" role="presentation">{{ groupStarts(index) }}</li>
        <li
          :id="`${menuId}-${index}`"
          class="mp-search__item"
          role="option"
          :aria-selected="bool(index === active)"
          :data-recent="item.recent ? '' : undefined"
          :data-tone="item.tone"
          @click="pick(item)"
          @mousemove="active = index"
        >
          <slot name="item" :item="item">
            <MpIcon v-if="item.recent" name="regular-clock-counter-clockwise" />
            <MpIconTile v-else-if="item.icon" :icon="item.icon" :tone="item.tone" size="sm" />
            <span class="mp-search__name">{{ item.name }}</span>
            <span v-if="item.meta" class="mp-search__meta">{{ item.meta }}</span>
            <span v-if="item.value !== undefined" class="mp-search__kcal">{{ item.value }}<span v-if="item.unit" class="mp-num__unit">{{ item.unit }}</span></span>
          </slot>
        </li>
      </template>
      <li v-if="!items.length" class="mp-search__empty" role="presentation">{{ emptyText ?? t('ui.noResults') }}</li>
      <li v-if="$slots.footer" class="mp-search__footer" role="presentation"><slot name="footer" /></li>
    </ul>
  </div>
</template>
