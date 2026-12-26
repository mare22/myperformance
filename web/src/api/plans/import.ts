/**
 * Bringing in a training plan as text: GET /plan/template (the shipped template and the limits)
 * and POST /plan/import {source_md, dry_run}. A check (`dry_run: true`) answers what the text is
 * and every error and warning without writing; a save answers the same shape with `saved: true`.
 * Straight to the server, never through the offline outbox: a plan is checked before it is saved,
 * and a save that waited offline would land on a plan nobody checked against.
 *
 * Refusals are 422 with `errors.source_md`: `plan_errors` (the body is the check itself, with
 * its notes) or a reason the text was not read at all (`too_long`, `too_many_weeks`...).
 */

import { useMutation, useQuery, useQueryClient } from '@tanstack/vue-query'
import axios from 'axios'
import { toValue, type MaybeRefOrGetter } from 'vue'
import { http } from '../http'
import { planKeys } from './queries'

export interface PlanImportLimits {
  max_bytes: number
  max_lines: number
  max_line_bytes: number
  max_weeks: number
  max_sessions: number
}

/** One error or warning: where (a line, or null for the plan as a whole), what, and the line itself. */
export interface PlanImportNote {
  line: number | null
  level: 'error' | 'warning'
  /** a stable word the screen translates (`row_date`, `dose`, `no_title`...) */
  code: string
  /** the value as it was written, cut short; for `out_of_range` the field's name */
  value: string | null
  /** the English sentence without the value (shown when the code is unknown here) */
  note: string
  /** the text of that line, cut short */
  text: string | null
}

export type PlanStatus = 'draft' | 'upcoming' | 'active' | 'archived'

export interface PlanImportCheck {
  dry_run: boolean
  saved: boolean
  /** why nothing was (or would be) written: `errors`, or null */
  refused: string | null
  bytes: number
  limits: PlanImportLimits
  plan: {
    /** null until the plan is on file */
    id: number | null
    slug: string
    title: string
    start_date: string
    end_date: string
    status: PlanStatus
    weeks: number
    /** rows that are not rest */
    sessions: number
    rest_days: number
    goal_race: { id: number; name: string; date: string } | null
  } | null
  /** the plan on file this text is a new version of (updated in place) */
  replaces: {
    id: number
    title: string
    start_date: string
    end_date: string
    sessions: number
    /** sessions changed by hand that the text puts back */
    hand_edited: number
    same_text: boolean
  } | null
  /** other plans in force on the same days; both stay */
  overlaps: Array<{ id: number; title: string; status: PlanStatus; start_date: string; end_date: string }>
  /** the plan the Plan and Today screens show today once this one is on file */
  shown: { id: number | null; title: string; this: boolean } | null
  /** the athlete's races from the plan's start on, when the goal race named is not one of them */
  races: Array<{ slug: string; name: string; date: string }>
  notes: PlanImportNote[]
  counts: { errors: number; warnings: number }
  written: Record<string, { created: number; updated: number; unchanged: number; deleted: number }> | null
}

export interface PlanTemplate {
  text: string
  limits: PlanImportLimits
}

/** The shipped template and the limits; it changes only with the app, so it is read once. */
export function usePlanTemplateQuery(enabled: MaybeRefOrGetter<boolean> = true) {
  return useQuery({
    queryKey: ['plan-template'] as const,
    queryFn: async ({ signal }) => (await http.get<PlanTemplate>('/plan/template', { signal })).data,
    enabled: () => toValue(enabled),
    staleTime: Infinity,
  })
}

/** Check a plan text: nothing is written. */
export function useCheckPlanMutation() {
  return useMutation({
    mutationFn: async (text: string) => (await http.post<PlanImportCheck>('/plan/import', { source_md: text, dry_run: true })).data,
  })
}

/** Save a plan text; every plan, season and Today query refetches once it lands. */
export function useSavePlanMutation() {
  const qc = useQueryClient()
  return useMutation({
    mutationFn: async (text: string) => (await http.post<PlanImportCheck>('/plan/import', { source_md: text, dry_run: false })).data,
    onSuccess: () => {
      void qc.invalidateQueries({ queryKey: planKeys.all })
      void qc.invalidateQueries({ queryKey: ['training', 'today'] })
    },
  })
}

/**
 * What a 422 says: the reason on `source_md`, the check when the plan itself had errors, and the
 * limits when the text was not read at all. Null for any other failure.
 */
export function planImportRefusal(error: unknown): { code: string; check: PlanImportCheck | null; limits: PlanImportLimits | null } | null {
  if (!axios.isAxiosError(error) || error.response?.status !== 422) return null
  const body = error.response.data as (Partial<PlanImportCheck> & { errors?: { source_md?: string[] } }) | undefined
  const code = body?.errors?.source_md?.[0]
  if (!code) return null
  return { code, check: code === 'plan_errors' && Array.isArray(body.notes) ? (body as PlanImportCheck) : null, limits: body.limits ?? null }
}
