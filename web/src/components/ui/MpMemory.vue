<script setup lang="ts">
import { useI18n } from 'vue-i18n'
import MpButton from './MpButton.vue'
import MpIcon from './MpIcon.vue'
import MpIconTile from './MpIconTile.vue'

/**
 * theme: `.mp-memory` (chat.css) - what the coach remembers, which the user can see, edit and delete
 * (emits `edit` / `remove` with the item key). Items in the user's or the coach's words (mono).
 * `clamp` on an item: its `meta` is the first lines of a longer text, cut after two lines.
 */
defineProps<{
  title: string
  items: Array<{ key: string | number; text: string; meta?: string; clamp?: boolean; isNew?: boolean; removable?: boolean }>
  foot?: string
}>()
const emit = defineEmits<{ edit: [key: string | number]; remove: [key: string | number] }>()
const { t } = useI18n()
</script>

<template>
  <article class="mp-card mp-memory" data-tone="coach">
    <header class="mp-card__header">
      <MpIconTile icon="duotone-brain" size="sm" />
      <h3 class="mp-card__title">{{ title }}</h3>
      <slot name="header-end" />
    </header>
    <div class="mp-memory__list">
      <div v-for="item in items" :key="item.key" class="mp-memory__item" :data-state="item.isNew ? 'new' : undefined">
        <MpIcon name="regular-note-pencil" />
        <span class="mp-memory__text">{{ item.text }}<span v-if="item.meta" class="mp-memory__meta" :data-clamp="item.clamp ? '' : undefined">{{ item.meta }}</span></span>
        <span class="mp-memory__edit">
          <MpButton variant="ghost" size="sm" icon="regular-pencil-line" :label="t('ui.edit')" @click="emit('edit', item.key)" />
          <MpButton v-if="item.removable" variant="ghost" size="sm" icon="regular-trash" :label="t('ui.delete')" @click="emit('remove', item.key)" />
        </span>
      </div>
    </div>
    <div v-if="foot || $slots.foot" class="mp-memory__foot"><span>{{ foot }}</span><slot name="foot" /></div>
  </article>
</template>
