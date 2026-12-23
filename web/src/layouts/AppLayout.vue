<script setup lang="ts">
import { useI18n } from 'vue-i18n'
import { RouterView } from 'vue-router'
import { MpLogo, MpShell, MpSidebar, MpTabbar, MpToastStack } from '../components/ui'
import { useNavigation } from '../navigation'
import InboxSheet from '../screens/wellness/InboxSheet.vue'

/**
 * The signed-in frame (theme `.mp-shell`): the sidebar from 1024 px, the screen, the phone tab bar
 * and the toasts. Each screen renders its own top bar and page through a page template
 * (layouts/templates), so the frame never decides a title. The Za upis sheet is mounted here once.
 */
const { t } = useI18n()
const nav = useNavigation()
</script>

<template>
  <MpShell>
    <template #sidebar>
      <MpSidebar :label="t('nav.main')" :items="nav.sidebarItems.value" :group-label="t('nav.more')" :links="nav.links.value" :profile="nav.profile.value">
        <template #logo><MpLogo :to="{ name: 'today' }" size="sm" :label="t('nav.home')" /></template>
      </MpSidebar>
    </template>
    <RouterView />
    <template #tabbar>
      <MpTabbar :label="t('nav.main')" :items="nav.tabs.value" />
    </template>
    <template #overlay>
      <MpToastStack />
      <!-- Za upis: one sheet for the whole app (Danas, ?inbox=open, openInbox()) -->
      <InboxSheet />
    </template>
  </MpShell>
</template>
