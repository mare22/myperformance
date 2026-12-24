import type { RouteLocationRaw } from 'vue-router'
import type { AiSettingsPayload } from '../../api/ai'
import type { IconName, Tone } from '../../components/ui'

/**
 * The first-run setup as a run of screens: the welcome (no step in the address), the six steps
 * in this order, and the end. A step's key is its address (/onboarding/zones) and the key of its
 * words (`onboarding.steps.<key>`).
 */
export const STEPS = ['profile', 'zones', 'goal', 'source', 'coach', 'about'] as const
export type StepKey = (typeof STEPS)[number]
export type Stage = 'welcome' | StepKey | 'done'

/** The icon and the tone a step has wherever it is listed (the welcome, the end). */
export const STEP_LOOK: Record<StepKey, { icon: IconName; tone: Tone }> = {
  profile: { icon: 'duotone-user-circle', tone: 'accent' },
  zones: { icon: 'duotone-heartbeat', tone: 'hr' },
  goal: { icon: 'duotone-fork-knife', tone: 'kcal' },
  source: { icon: 'duotone-pulse', tone: 'ok' },
  coach: { icon: 'duotone-chat-circle-dots', tone: 'coach' },
  about: { icon: 'duotone-notebook', tone: 'coach' },
}

/** The steps whose title has an "i" (`onboarding.steps.<key>.info`). */
export const STEP_INFO: ReadonlySet<StepKey> = new Set<StepKey>(['profile', 'coach'])

/**
 * How far the coach is: connected once Claude answered on the credential, only saved while a
 * credential is on file that nothing has proved (its test failed for another reason, or never ran).
 */
export function coachState(ai: Pick<AiSettingsPayload, 'ready' | 'secret'>): 'connected' | 'saved' | 'skipped' {
  if (!ai.ready) return 'skipped'
  return ai.secret.proved ? 'connected' : 'saved'
}

export function isStep(value: unknown): value is StepKey {
  return typeof value === 'string' && (STEPS as readonly string[]).includes(value)
}

/** The screen an address means: the route's `step` parameter, absent on the welcome. */
export function stageOf(param: unknown): Stage {
  const value = Array.isArray(param) ? param[0] : param
  if (value === 'done') return 'done'
  return isStep(value) ? value : 'welcome'
}

export function stageRoute(stage: Stage): RouteLocationRaw {
  return stage === 'welcome' ? { name: 'onboarding' } : { name: 'onboarding', params: { step: stage } }
}

/** What follows a step: the next one, or the end after the last. */
export function after(step: StepKey): Stage {
  return STEPS[STEPS.indexOf(step) + 1] ?? 'done'
}

/** What precedes a step: the one before, or the welcome before the first. */
export function before(step: StepKey): Stage {
  return STEPS[STEPS.indexOf(step) - 1] ?? 'welcome'
}
