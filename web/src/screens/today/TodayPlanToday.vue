<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import type { StripDay } from '../../api/training'
import { MpSection, MpSession } from '../../components/ui'
import { sportIcon, sportName, sportTone } from '../../lib/sport'
import { planTitle, plannedKm, plannedMinutes } from './today'

/**
 * "Today in the plan" (theme tpl-today): today's planned sessions as the hero session card. The
 * dose is the plan's own (distance range, a ceiling, minutes); nothing is estimated. A rest day
 * reads as rest. Plan vs actual is not matched here (that is the plan screen's).
 */
const props = defineProps<{ day: StripDay }>()
const { t, te } = useI18n()

const sessions = computed(() =>
  props.day.planned.map((p) => {
    const rest = p.is_rest || p.sport_type === 'Rest'
    const km = plannedKm(p, (v) => t('screens.today.plan.ceiling', { v }))
    const minutes = plannedMinutes(p)
    const main = km ?? minutes
    const [value, unit] = main ? [main.replace(/\s(km|min)$/, ''), main.endsWith('km') ? 'km' : 'min'] : [undefined, undefined]
    return {
      id: p.id,
      rest,
      title: rest ? t('screens.today.plan.rest') : planTitle(p, sportName(t, te, p.sport_type)),
      target: rest ? undefined : [km && minutes ? minutes : null, sportName(t, te, p.sport_type), p.is_key ? t('screens.today.plan.key') : null].filter(Boolean).join(' · '),
      icon: rest ? ('duotone-moon' as const) : sportIcon(p.sport_type),
      tone: rest ? ('recovery' as const) : sportTone(p.sport_type),
      minutes: rest ? undefined : value,
      minutesUnit: unit,
    }
  }),
)
</script>

<template>
  <div class="flex flex-col gap-3">
    <MpSection size="sm" :eyebrow="t('screens.today.plan.eyebrow')" :action-label="t('screens.today.plan.action')" :action-to="{ name: 'plan' }" />
    <MpSession
      v-for="s in sessions"
      :key="s.id"
      variant="card"
      :state="s.rest ? 'rest' : 'today'"
      :title="s.title"
      :target="s.target"
      :icon="s.icon"
      :tone="s.tone"
      :minutes="s.minutes"
      :minutes-unit="s.minutesUnit"
      :state-label="t('screens.today.plan.today')"
      :to="{ name: 'plan' }"
    />
  </div>
</template>
