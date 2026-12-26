<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { MpTabs } from '../../components/ui'
import { STATS_TABS, statsLink, type StatsTab } from '../../router/links'

/** The Statistics tab strip (routed tabs): every tab file puts it in PageAnalytics' `tabs` slot. */
const props = defineProps<{ current: StatsTab }>()
const { t } = useI18n()

const items = computed(() => STATS_TABS.map((tab) => ({ value: tab, label: t(`screens.stats.${tab}`), to: statsLink(tab) })))
const model = computed(() => props.current)

/** a tab past the phone's edge (Strength, Nutrition) is scrolled into the strip when its screen opens */
const strip = ref<{ $el: HTMLElement } | null>(null)
onMounted(() => {
  const row = strip.value?.$el
  const tab = row?.querySelector<HTMLElement>('[aria-selected="true"]')
  if (!row || !tab || row.scrollWidth <= row.clientWidth) return
  const at = tab.getBoundingClientRect().left - row.getBoundingClientRect().left
  row.scrollLeft += at - (row.clientWidth - tab.offsetWidth) / 2
})
</script>

<template>
  <MpTabs ref="strip" :label="t('screens.stats.tabs')" :items="items" :model-value="model" />
</template>
