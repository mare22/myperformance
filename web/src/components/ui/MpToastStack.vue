<script setup lang="ts">
import { dismissToast, toasts } from '../../lib/toast'
import MpToast from './MpToast.vue'
import { toastHost } from './toastHost'

/**
 * theme: `.mp-toast-stack` (feedback.css) - fixed above the tab bar; while a sheet is open, in the
 * sheet above its footer, where it covers nothing (toastHost.ts). Draws lib/toast.ts.
 */
function run(id: number, action: () => void): void {
  action()
  dismissToast(id)
}
</script>

<template>
  <Teleport :to="toastHost ?? 'body'" :disabled="!toastHost">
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
  </Teleport>
</template>
