<script setup lang="ts">
import { computed } from 'vue'
import type { MealPlanPayload, PlanStatus } from '../../../api/nutrition'
import { MpBadge, MpCard, MpCardNote, MpEmpty, MpList, MpRow } from '../../../components/ui'
import { dateWeekday, kcal, num } from '../../../lib/format'
import { capital, dayPlannedText, weekRange, usePlanWords } from './plan'

/**
 * Nedelja: the week's seven days, one row each - what the meals are, what the user cooks that day, the
 * plan's kcal and what was eaten - and the plan's statuses as counts only (never a percentage, and
 * a planned meal the user did not log is "nije upisano", never "missed"). A tap opens the day.
 */
const props = defineProps<{ plan: MealPlanPayload; selected: string }>()
const emit = defineEmits<{ select: [date: string] }>()
const { t, slotName } = usePlanWords()

/** a week without a plan still lists its days when any has meals: the plain food log */
const anyLogged = computed(() => props.plan.days.some((d) => d.logged))
const ORDER: PlanStatus[] = ['eaten', 'swapped', 'skipped', 'open', 'unlogged']
const counts = computed(() => ORDER.filter((s) => props.plan.counts[s] > 0).map((s) => ({ key: s, text: t(`nutrition.plan.week.count.${s}`, { n: num(props.plan.counts[s]) }, props.plan.counts[s]) })))

const days = computed(() =>
  props.plan.days.map((d) => {
    const parts: string[] = []
    for (const slot of props.plan.slots) {
      const es = d.entries.filter((e) => e.slot === slot)
      if (es.length) parts.push(`${slotName(slot)}: ${es.map((e) => e.title).join(' + ')}`)
    }
    const cooks = props.plan.cookings.filter((c) => c.date === d.date).map((c) => t('nutrition.plan.week.cook', { name: c.name }))
    const extra = [...cooks, d.drinks_planned !== null ? t('nutrition.plan.drinks', { n: num(d.drinks_planned) }, d.drinks_planned) : null, d.context].filter(Boolean)
    const eatenKcal = d.eaten_kcal === null ? null : (d.eaten_floor ? '≥ ' : '') + kcal(d.eaten_kcal)
    const title = d.is_today ? `${capital(dateWeekday(d.date))} · ${t('nutrition.plan.today')}` : capital(dateWeekday(d.date))
    if (!props.plan.has_plan) {
      // no plan: the plain food log - what was eaten is the day's figure
      return {
        date: d.date,
        title,
        sub: extra.join(' · ') || (d.logged || d.is_future ? undefined : t('nutrition.plan.week.notLogged')),
        trailing: eatenKcal,
        trailingSub: undefined,
        selected: d.date === props.selected,
      }
    }
    return {
      date: d.date,
      title,
      sub: [...extra, ...parts].join(' · ') || t('nutrition.plan.week.noEntries'),
      trailing: dayPlannedText(d),
      trailingSub: eatenKcal === null ? undefined : t('nutrition.plan.week.eaten', { kcal: eatenKcal }),
      selected: d.date === props.selected,
    }
  }),
)
</script>

<template>
  <MpCard :title="t('nutrition.plan.week.title')" :window="weekRange(plan.week_start, plan.week_end)" icon="duotone-calendar-dots" tone="kcal">
    <MpEmpty v-if="!plan.has_plan && !anyLogged" size="sm" icon="duotone-calendar-dots" tone="kcal" :title="t('nutrition.plan.none.title')" :text="t('nutrition.plan.week.none')" />
    <template v-else>
      <MpCardNote v-if="!plan.has_plan">{{ t('nutrition.plan.none.logged') }}</MpCardNote>
      <MpCardNote v-if="plan.plan?.lede">{{ plan.plan.lede }}</MpCardNote>
      <div v-if="counts.length" class="flex flex-wrap gap-1" :aria-label="t('nutrition.plan.week.countsLabel')" role="group">
        <MpBadge v-for="c in counts" :key="c.key">{{ c.text }}</MpBadge>
      </div>
      <MpList variant="plain">
        <MpRow
          v-for="d in days"
          :key="d.date"
          as="button"
          size="sm"
          :title="d.title"
          :sub="d.sub"
          :trailing="d.trailing"
          :trailing-unit="d.trailing ? 'kcal' : undefined"
          :trailing-sub="d.trailingSub"
          :selected="d.selected"
          @click="emit('select', d.date)"
        />
      </MpList>
    </template>
  </MpCard>
</template>
