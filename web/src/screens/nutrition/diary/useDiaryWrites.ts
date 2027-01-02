import { useQueryClient } from '@tanstack/vue-query'
import { inject, provide, type InjectionKey } from 'vue'
import { useI18n } from 'vue-i18n'
import {
  nutritionKeys,
  useAddMealMutation,
  useCopySlotMutation,
  useDeleteMealItemMutation,
  useDeleteMealMutation,
  writeErrorFields,
  type AddMealBody,
  type DiaryPayload,
  type Meal,
  type MealItem,
  type MealPreview,
  type MealSlot,
  type WithoutClientId,
} from '../../../api/nutrition'
import { kcal } from '../../../lib/format'
import { newClientId, OutboxRejected } from '../../../lib/outbox'
import { toast } from '../../../lib/toast'
import { useOutbox } from '../../../lib/useOutbox'
import { undoBody } from './diary'

/**
 * The diary's writes with their feedback, made once by the screen and shared (provide/inject) with
 * the add panel and the edit sheet, so an undo toast outlives the sheet that started it.
 *  - `log`: a food, a recipe serving, a quick add or a sentence (optimistic, through the outbox);
 *    the toast says it landed or waits to be sent, and "Undo" takes it back.
 *  - `remove`: one row (an item, or a sentence still waiting); "Restore" writes it again with the same
 *    date, slot, time and amount (diary.ts undoBody). A row still waiting in the outbox is simply
 *    taken out of it.
 *  - `copySlot`: "Copy from yesterday" (a slot, or the whole day).
 *  - `copyItems`: the copy sheet - one row, or the ticked part of a slot, into a slot of any day;
 *    the toast says where it went ("Copied to dinner · tomorrow"), and "Undo" deletes the copies
 *    (or drops the write still waiting to be sent). Resolves with the copies the server made ([]
 *    while queued), null when it was refused.
 */
export interface DiaryWrites {
  log(body: WithoutClientId<AddMealBody>, preview: MealPreview | undefined, what: string): Promise<boolean>
  remove(meal: Meal, item: MealItem | null): Promise<void>
  copySlot(fromDate: string, fromSlot: MealSlot | 'all', toDate: string, toSlot?: MealSlot | null): Promise<boolean>
  copyItems(from: CopySource, to: { date: string; slot: MealSlot }, words: { where: string; what: string }): Promise<Meal[] | null>
}

/** What the copy sheet copies: items of one slot of one day. */
export interface CopySource {
  date: string
  slot: MealSlot | null
  itemIds: number[]
}

const KEY: InjectionKey<DiaryWrites> = Symbol('diary-writes')

export function provideDiaryWrites(): DiaryWrites {
  const writes = createDiaryWrites()
  provide(KEY, writes)
  return writes
}

export function useDiaryWrites(): DiaryWrites {
  const writes = inject(KEY, null)
  if (!writes) throw new Error('useDiaryWrites() outside DiaryScreen')
  return writes
}

function createDiaryWrites(): DiaryWrites {
  const { t, te } = useI18n()
  const qc = useQueryClient()
  const add = useAddMealMutation()
  const delItem = useDeleteMealItemMutation()
  const delMeal = useDeleteMealMutation()
  const copy = useCopySlotMutation()
  const box = useOutbox()

  /** Why the server refused, in words (the 422 codes are translated; anything else is generic). */
  function refusal(error: unknown): string {
    const fields = writeErrorFields(error)
    const code = Object.values(fields)[0]?.[0]
    if (code && te(`nutrition.diary.errors.${code}`)) return t(`nutrition.diary.errors.${code}`)
    if (error instanceof OutboxRejected && error.error.status === 404) return t('nutrition.diary.errors.not_found')
    return t('nutrition.diary.toast.saveFailedText')
  }

  /** A write still waiting in the outbox: take it out, and its optimistic row out of every cached day. */
  function dropQueued(clientId: string | null): void {
    if (!clientId) return
    for (const entry of box.entries()) if (entry.clientId === clientId) void box.discard(entry.id)
    for (const [key, day] of qc.getQueriesData<DiaryPayload>({ queryKey: nutritionKeys.diaryAll })) {
      if (!day) continue
      const next = structuredClone(day)
      let hit = false
      for (const slot of next.slots) {
        const i = slot.meals.findIndex((m) => m.client_id === clientId)
        if (i < 0) continue
        const [gone] = slot.meals.splice(i, 1)
        slot.meal_ids = slot.meal_ids.filter((id) => id !== gone?.id)
        hit = true
      }
      if (hit) qc.setQueryData(key, next)
    }
  }

  async function log(body: WithoutClientId<AddMealBody>, preview: MealPreview | undefined, what: string): Promise<boolean> {
    const vars = { body: { ...body, client_id: body.client_id || newClientId() } as WithoutClientId<AddMealBody>, preview }
    const clientId = vars.body.client_id as string
    try {
      const outcome = await add.mutateAsync(vars)
      const sent = outcome.status === 'sent'
      toast({
        title: t(sent ? 'nutrition.diary.toast.added' : 'nutrition.diary.toast.addedQueued', { name: what }),
        tone: sent ? 'ok' : 'info',
        action: {
          label: t('nutrition.diary.toast.undo'),
          run: () => {
            if (outcome.status === 'sent') delMeal.mutate({ id: outcome.data.meal.id, date: outcome.data.meal.local_date })
            else dropQueued(clientId)
          },
        },
      })
      return true
    } catch (error) {
      toast({ title: t('nutrition.diary.toast.addFailed'), text: refusal(error), tone: 'watch' })
      return false
    }
  }

  async function remove(meal: Meal, item: MealItem | null): Promise<void> {
    const name = item ? item.name || t('nutrition.diary.quickName') : meal.sentence.trim() || t('nutrition.photos.mealName')
    if (meal.id < 0 || meal.queued) {
      dropQueued(meal.client_id)
      toast({ title: t('nutrition.diary.toast.deleted', { name }), tone: 'info' })
      return
    }
    const again = undoBody(meal, item)
    try {
      if (item) await delItem.mutateAsync({ id: item.id, mealId: meal.id, date: meal.local_date })
      else await delMeal.mutateAsync({ id: meal.id, date: meal.local_date })
      toast({
        title: t('nutrition.diary.toast.deleted', { name }),
        text: item ? t('nutrition.diary.toast.deletedKcal', { kcal: kcal(item.kcal) }) : undefined,
        tone: 'info',
        action: again ? { label: t('nutrition.diary.toast.restore'), run: () => void add.mutateAsync({ body: again }).catch(() => undefined) } : undefined,
      })
    } catch (error) {
      toast({ title: t('nutrition.diary.toast.deleteFailed'), text: refusal(error), tone: 'watch' })
    }
  }

  type CopyOutcome = Awaited<ReturnType<typeof copy.mutateAsync>>

  /** "Undo" of a copy: the copies go, or the write still waiting in the outbox is dropped. */
  function undoCopy(outcome: CopyOutcome, clientId: string): void {
    if (outcome.status === 'sent') for (const m of outcome.data.meals) delMeal.mutate({ id: m.id, date: m.local_date })
    else dropQueued(clientId)
  }

  async function copySlot(fromDate: string, fromSlot: MealSlot | 'all', toDate: string, toSlot?: MealSlot | null): Promise<boolean> {
    const clientId = newClientId()
    try {
      const outcome = await copy.mutateAsync({ client_id: clientId, from_date: fromDate, from_slot: fromSlot, to_date: toDate, ...(toSlot !== undefined ? { to_slot: toSlot } : {}) })
      const n = outcome.status === 'sent' ? outcome.data.meals.length : 0
      toast({
        title: outcome.status === 'sent' ? t('nutrition.diary.toast.copied', { n }, n) : t('nutrition.diary.toast.copiedQueued'),
        tone: outcome.status === 'sent' ? 'ok' : 'info',
        action: { label: t('nutrition.diary.toast.undo'), run: () => undoCopy(outcome, clientId) },
      })
      return true
    } catch (error) {
      toast({ title: t('nutrition.diary.toast.copyFailed'), text: refusal(error), tone: 'watch' })
      return false
    }
  }

  async function copyItems(from: CopySource, to: { date: string; slot: MealSlot }, words: { where: string; what: string }): Promise<Meal[] | null> {
    const clientId = newClientId()
    try {
      const outcome = await copy.mutateAsync({ client_id: clientId, from_date: from.date, from_slot: from.slot, item_ids: from.itemIds, to_date: to.date, to_slot: to.slot })
      const sent = outcome.status === 'sent'
      toast({
        title: sent ? t('nutrition.diary.toast.copiedTo', { where: words.where }) : t('nutrition.diary.toast.copiedQueued'),
        text: words.what,
        tone: sent ? 'ok' : 'info',
        action: { label: t('nutrition.diary.toast.undo'), run: () => undoCopy(outcome, clientId) },
      })
      return sent ? outcome.data.meals : []
    } catch (error) {
      // an item that went meanwhile (deleted on another device): the day is read again, so the
      // refusal's words ("the day was refreshed") hold
      if (writeErrorFields(error).item_ids) void qc.invalidateQueries({ queryKey: nutritionKeys.diaryAll })
      toast({ title: t('nutrition.diary.toast.copyFailed'), text: refusal(error), tone: 'watch' })
      return null
    }
  }

  return { log, remove, copySlot, copyItems }
}
