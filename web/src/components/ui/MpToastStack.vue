<script setup lang="ts">
import { dismissToast, toasts } from '../../lib/toast'
import MpToast from './MpToast.vue'

/** theme: `.mp-toast-stack` (feedback.css) - fixed above the tab bar; draws lib/toast.ts. */
function run(id: number, action: () => void): void {
  action()
  dismissToast(id)
}
</script>

<template>
  <div class="mp-toast-stack" role="status" aria-live="polite">
    <MpToast
      v-for="item in toasts"
      :key="item.id"
      :title="item.title"
      :text="item.text"
      :tone="item.tone"
      :icon="item.icon"
      :action-label="item.action?.label"
      :closable="!item.action"
      @action="item.action && run(item.id, item.action.run)"
      @close="dismissToast(item.id)"
    />
  </div>
</template>
