<script setup lang="ts">
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { useRoute, useRouter } from 'vue-router'
import {
  useAddShoppingItemMutation,
  useDeleteShoppingItemMutation,
  usePatchShoppingItemMutation,
  useRegenerateShoppingMutation,
  useShoppingQuery,
  writeErrorFields,
  type ShoppingGroup,
  type ShoppingItem,
} from '../../api/nutrition'
import {
  MpAlert,
  MpButton,
  MpCard,
  MpCardGrid,
  MpCardNote,
  MpCheck,
  MpCheckList,
  MpEmpty,
  MpField,
  MpInput,
  MpProgress,
  MpSkeleton,
  MpTopbarButton,
  type IconName,
} from '../../components/ui'
import { PageFeed } from '../../layouts/templates'
import { grams as fmtGrams, num, parseDecimal } from '../../lib/format'
import { toast } from '../../lib/toast'
import { DESKTOP, useMedia } from '../training/useMedia'
import NutritionTabs from './NutritionTabs.vue'
import { usePantryWords } from './pantry/pantry'
import { shiftWeek, weekRange } from './plan/plan'

/**
 * Shopping (`/nutrition/shopping?week=`; ShoppingPayload): the week's list made
 * from the meal plan, grouped by dish, each line in grams and - where the pantry knows one - in
 * portions ("≈ 6 kom"). A whole row is the tap target for its check (in a shop the network comes and
 * goes: the check is drawn at once and sent through the outbox); a ticked line steps back but never
 * moves. The user's own lines, "Refresh" when the plan changed (it keeps every check and every own line),
 * and the list as text to share or copy.
 */
const route = useRoute()
const router = useRouter()
const wide = useMedia(DESKTOP)
const { t } = useI18n()
const words = usePantryWords()

const weekParam = computed(() => (typeof route.query.week === 'string' ? route.query.week : null))
const query = useShoppingQuery(weekParam)
const list = computed(() => query.data.value)

const patch = usePatchShoppingItemMutation()
const add = useAddShoppingItemMutation()
const del = useDeleteShoppingItemMutation()
const regen = useRegenerateShoppingMutation()

function stepWeek(by: number): void {
  const l = list.value
  if (!l) return
  void router.replace({ query: { ...route.query, week: shiftWeek(l.week_start, by) } })
}
const sub = computed(() => (list.value ? weekRange(list.value.week_start, list.value.week_end) : undefined))
const planLink = computed(() => ({ name: 'nutrition-plan', query: weekParam.value && list.value ? { week: list.value.week_start } : {} }))

// ---- the groups --------------------------------------------------------------------------------

const ICON: Record<ShoppingGroup['kind'], IconName> = {
  cook: 'duotone-cooking-pot',
  recipe: 'duotone-books',
  staple: 'duotone-bowl-food',
  shared: 'duotone-basket',
  free: 'duotone-fork-knife',
  other: 'duotone-list-plus',
  manual: 'duotone-list-plus',
}
function groupTitle(g: ShoppingGroup): string {
  return g.label ?? t(`nutrition.shopping.group.${g.kind}`)
}
function groupSub(g: ShoppingGroup): string | undefined {
  if (g.kind === 'cook') return t('nutrition.shopping.kind.cook')
  if (g.kind === 'staple') return t('nutrition.shopping.kind.staple')
  if (g.kind === 'recipe') return t('nutrition.shopping.kind.recipe')
  if (g.kind === 'shared') return t('nutrition.shopping.kind.shared')
  return undefined
}

/** "600 g · ≈ 4 kom" / "1 pak." / nothing (a line the pantry could not read) */
function amount(it: ShoppingItem): string {
  const parts: string[] = []
  if (it.grams !== null) parts.push(`${fmtGrams(it.grams)} g`)
  else if (it.quantity !== null) parts.push(`${num(it.quantity, Number.isInteger(it.quantity) ? 0 : 1)}${it.unit ? ` ${words.unit(it.unit)}` : ''}`)
  if (it.portions) parts.push(`≈ ${num(it.portions.count, Number.isInteger(it.portions.count) ? 0 : 1)} ${words.unit(it.portions.unit)}`)
  return parts.join(' · ')
}
function hint(it: ShoppingItem, g: ShoppingGroup): string {
  const parts = [amount(it)]
  if (g.kind === 'shared' && it.for.length) parts.push(it.for.join(', '))
  if (it.note) parts.push(it.note)
  if (it.source === 'plan' && it.grams === null && it.quantity === null) parts.push(t('nutrition.shopping.noQuantity'))
  return parts.filter(Boolean).join(' · ')
}

const items = computed(() => (list.value?.groups ?? []).flatMap((g) => g.items))
/** counted from the rows on screen so an optimistic check shows at once (a count of lines, not a sum of food) */
const checkedCount = computed(() => items.value.filter((i) => i.checked).length)
const total = computed(() => items.value.length)

function toggle(it: ShoppingItem, checked: boolean): void {
  patch.mutate(
    { id: it.id, patch: { checked } },
    { onError: () => toast({ title: t('nutrition.shopping.checkFailed'), text: it.name, tone: 'watch' }) },
  )
}

// ---- own lines ---------------------------------------------------------------------------------

const name = ref('')
const qty = ref('')
const unit = ref('')
const error = ref<string | null>(null)
async function addOwn(): Promise<void> {
  const n = name.value.trim()
  if (!n || add.isPending.value) return
  const q = parseDecimal(qty.value)
  if (q !== null && (Number.isNaN(q) || q <= 0)) {
    error.value = t('nutrition.shopping.add.badQuantity')
    return
  }
  error.value = null
  try {
    const r = await add.mutateAsync({ name: n, ...(list.value?.has_plan ? { week: list.value.week_start } : {}), ...(q !== null ? { quantity: q } : {}), ...(unit.value.trim() ? { unit: unit.value.trim() } : {}) })
    if (r.status === 'queued') toast({ title: t('nutrition.shopping.queued'), text: n, tone: 'info' })
    name.value = ''
    qty.value = ''
    unit.value = ''
  } catch (e) {
    error.value = Object.keys(writeErrorFields(e)).length ? t('nutrition.shopping.add.invalid') : t('nutrition.shopping.writeFailed')
  }
}

const ownChecked = computed(() => items.value.filter((i) => i.source !== 'plan' && i.checked))
async function clearOwn(): Promise<void> {
  const gone = [...ownChecked.value]
  const results = await Promise.allSettled(gone.map((it) => del.mutateAsync({ id: it.id })))
  const removed = gone.filter((_, i) => results[i]!.status === 'fulfilled')
  if (removed.length < gone.length) toast({ title: t('nutrition.shopping.writeFailed'), tone: 'watch' })
  if (!removed.length) return
  toast({
    title: t('nutrition.shopping.cleared', { n: removed.length }, removed.length),
    action: {
      label: t('nutrition.shopping.undo'),
      run: () => {
        for (const it of removed) void add.mutateAsync({ name: it.name, ...(it.quantity !== null ? { quantity: it.quantity } : {}), ...(it.unit ? { unit: it.unit } : {}), ...(it.note ? { note: it.note } : {}), ...(list.value?.has_plan ? { week: list.value.week_start } : {}) })
      },
    },
  })
}

// ---- regenerate, share -------------------------------------------------------------------------

async function regenerate(): Promise<void> {
  try {
    const r = await regen.mutateAsync({ week: list.value?.week_start ?? weekParam.value })
    toast({ title: r.status === 'queued' ? t('nutrition.shopping.queued') : t('nutrition.shopping.regenerated'), tone: r.status === 'queued' ? 'info' : 'ok' })
  } catch {
    toast({ title: t('nutrition.shopping.writeFailed'), tone: 'watch' })
  }
}

/** the open lines as plain text, grouped: what is still to buy */
const shareText = computed(() => {
  const l = list.value
  if (!l) return ''
  const lines = [`${t('nutrition.shopping.title')} · ${weekRange(l.week_start, l.week_end)}`]
  for (const g of l.groups) {
    const open = g.items.filter((i) => !i.checked)
    if (!open.length) continue
    lines.push('', groupTitle(g))
    for (const it of open) {
      const a = amount(it)
      lines.push(`- ${it.name}${a ? ` (${a})` : ''}`)
    }
  }
  return lines.join('\n')
})
async function share(): Promise<void> {
  const text = shareText.value
  const nav = navigator as Navigator & { share?: (data: { title?: string; text?: string }) => Promise<void> }
  if (nav.share && !wide.value) {
    try {
      await nav.share({ title: t('nutrition.shopping.title'), text })
      return
    } catch (e) {
      if ((e as DOMException)?.name === 'AbortError') return
    }
  }
  try {
    await navigator.clipboard.writeText(text)
    toast({ title: t('nutrition.shopping.copied'), tone: 'ok' })
  } catch {
    toast({ title: t('nutrition.shopping.copyFailed'), tone: 'watch' })
  }
}

const loading = computed(() => !list.value && query.isPending.value)
</script>

<template>
  <PageFeed :title="t('nutrition.shopping.title')" :sub="sub">
    <!-- the week bar as on the meal plan: ‹ week › (Plan is the tab under it) -->
    <template #lead><MpTopbarButton icon="regular-caret-left" :label="t('nutrition.shopping.prevWeek')" @click="stepWeek(-1)" /></template>
    <template #actions>
      <MpTopbarButton icon="regular-caret-right" :label="t('nutrition.shopping.nextWeek')" @click="stepWeek(1)" />
      <MpTopbarButton v-if="list && total" icon="regular-share-network" :label="t('nutrition.shopping.share')" @click="share" />
    </template>
    <template #filters><NutritionTabs current="plan" /></template>

    <template v-if="loading">
      <MpSkeleton shape="card" />
      <MpSkeleton shape="card" />
    </template>
    <MpEmpty v-else-if="!list" variant="card" tone="kcal" icon="duotone-wifi-slash" :title="t('nutrition.error.title')" :text="t('nutrition.error.text')">
      <template #actions><MpButton variant="secondary" icon="regular-arrow-clockwise" @click="query.refetch()">{{ t('common.retry') }}</MpButton></template>
    </MpEmpty>
    <template v-else>
      <MpCard v-if="!wide" :title="t('nutrition.shopping.progressTitle')" :window="sub" icon="duotone-basket" tone="kcal">
        <MpProgress v-if="total" tone="kcal" :value="checkedCount / total" :label="t('nutrition.shopping.bought')" :display="num(checkedCount)" :display-unit="t('nutrition.shopping.of', { n: num(total) })" />
        <MpCardNote v-else>{{ t('nutrition.shopping.emptyList') }}</MpCardNote>
      </MpCard>
      <MpAlert v-if="list.stale" tone="info" variant="compact" icon="regular-arrow-clockwise" :text="t('nutrition.shopping.stale')">
        <template #end><MpButton variant="ghost" size="sm" :loading="regen.isPending.value" @click="regenerate">{{ t('nutrition.shopping.refresh') }}</MpButton></template>
      </MpAlert>
      <MpAlert v-if="list.caveats.includes('lines_without_quantity')" tone="info" variant="compact" :text="t('nutrition.shopping.caveat.lines_without_quantity')" />
      <MpAlert v-if="!list.has_plan && total" tone="info" variant="compact" icon="regular-calendar-dots" :title="t('nutrition.shopping.noPlan.title')" :text="t('nutrition.shopping.noPlan.text')">
        <template #end><MpButton variant="ghost" size="sm" :to="planLink">{{ t('nutrition.shopping.noPlan.toPlan') }}</MpButton></template>
      </MpAlert>
      <MpEmpty v-if="!list.has_plan && !total" variant="card" tone="kcal" icon="duotone-basket" :title="t('nutrition.shopping.noPlan.title')" :text="t('nutrition.shopping.noPlan.text')">
        <template #actions><MpButton variant="secondary" icon="regular-calendar-dots" :to="planLink">{{ t('nutrition.shopping.noPlan.toPlan') }}</MpButton></template>
      </MpEmpty>
      <MpCardGrid v-if="list.groups.length">
        <MpCard v-for="g in list.groups" :key="g.key" :title="groupTitle(g)" :subtitle="groupSub(g)" :window="t('nutrition.shopping.groupCount', { done: num(g.items.filter((i) => i.checked).length), n: num(g.items.length) })" :icon="ICON[g.kind]" tone="kcal">
          <MpCheckList variant="tasks" tone="kcal">
            <MpCheck v-for="it in g.items" :key="it.id" :label="it.name" :hint="hint(it, g)" tone="kcal" :model-value="it.checked" @update:model-value="(v) => toggle(it, !!v)" />
          </MpCheckList>
          <template v-if="g.kind === 'manual' && ownChecked.length" #footer>
            <MpButton variant="ghost" size="sm" icon="regular-broom" @click="clearOwn">{{ t('nutrition.shopping.clearOwn', { n: ownChecked.length }, ownChecked.length) }}</MpButton>
          </template>
        </MpCard>
      </MpCardGrid>
    </template>

    <template v-if="list" #aside>
      <MpCard v-if="wide" :title="t('nutrition.shopping.progressTitle')" :window="sub" icon="duotone-basket" tone="kcal">
        <MpProgress v-if="total" tone="kcal" :value="checkedCount / total" :label="t('nutrition.shopping.bought')" :display="num(checkedCount)" :display-unit="t('nutrition.shopping.of', { n: num(total) })" />
        <MpCardNote v-else>{{ t('nutrition.shopping.emptyList') }}</MpCardNote>
        <div class="flex flex-wrap gap-2">
          <MpButton v-if="total" variant="secondary" icon="regular-copy" @click="share">{{ t('nutrition.shopping.copy') }}</MpButton>
          <MpButton v-if="list.has_plan" variant="ghost" icon="regular-arrow-clockwise" :loading="regen.isPending.value" @click="regenerate">{{ t('nutrition.shopping.refresh') }}</MpButton>
        </div>
      </MpCard>
      <MpCard :title="t('nutrition.shopping.add.title')" icon="duotone-list-plus" tone="kcal">
        <form class="flex flex-col gap-3" @submit.prevent="addOwn">
          <MpField :label="t('nutrition.shopping.add.name')" :error="error ?? undefined">
            <MpInput v-model="name" :placeholder="t('nutrition.shopping.add.placeholder')" enterkeyhint="done" autocomplete="off" />
          </MpField>
          <div class="grid grid-cols-2 gap-3">
            <MpField :label="t('nutrition.shopping.add.quantity')" optional>
              <MpInput v-model="qty" inputmode="decimal" placeholder="—" autocomplete="off" />
            </MpField>
            <MpField :label="t('nutrition.shopping.add.unit')" optional>
              <MpInput v-model="unit" :placeholder="t('nutrition.shopping.add.unitPlaceholder')" autocomplete="off" />
            </MpField>
          </div>
          <MpButton type="submit" variant="primary" icon="regular-plus" :disabled="!name.trim()" :loading="add.isPending.value">{{ t('nutrition.shopping.add.submit') }}</MpButton>
        </form>
      </MpCard>
      <MpButton v-if="!wide && list.has_plan" variant="ghost" icon="regular-arrow-clockwise" :loading="regen.isPending.value" @click="regenerate">{{ t('nutrition.shopping.refreshFull') }}</MpButton>
    </template>
  </PageFeed>
</template>
