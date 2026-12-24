import { inject, onBeforeUnmount, provide, shallowRef, type InjectionKey, type Ref, type ShallowRef } from 'vue'

/**
 * What a step of the first-run setup tells the shell that draws its buttons.
 *
 * `form`: the step has fields that "Dalje" saves. The shell calls `save()` only while `dirty`
 * is true and moves on only when it answers true (saved, or nothing to save); on false the step
 * stays open with the errors on its fields. With nothing changed "Dalje" just moves on, and
 * "Preskoči" always moves on and saves nothing. While a form says it is not `valid` (what is
 * typed cannot be saved as it stands) "Dalje" is off; a form that does not say is asked by
 * `save()`. This is the contract of the forms shared with Podešavanja (`useHrZonesForm`,
 * `useGoalForm`), so such a form is passed as it is.
 *
 * `foot`: which of the two buttons the step has. A step that is done by a button of its own
 * (connecting a source or the coach) shows only "Preskoči" until that is done and only "Dalje"
 * after; every other step shows both.
 *
 * `busy`: a request of the step's own button is under way. Every way out the shell draws waits for
 * it, as for a save of the form. The browser's own back does not: a step whose request must not
 * outlive it cleans up when it is torn down.
 */
export interface WizardStepForm {
  dirty: Readonly<Ref<boolean>>
  saving: Readonly<Ref<boolean>>
  valid?: Readonly<Ref<boolean>>
  save: () => Promise<boolean>
}
export type WizardFoot = 'both' | 'next' | 'skip'
export interface WizardStep {
  form?: WizardStepForm
  foot?: Readonly<Ref<WizardFoot>>
  busy?: Readonly<Ref<boolean>>
}

const KEY: InjectionKey<ShallowRef<WizardStep | null>> = Symbol('wizard-step')

/** The shell's side: the step that is open now, or null while it has not said anything. */
export function provideWizardStep(): ShallowRef<WizardStep | null> {
  const current = shallowRef<WizardStep | null>(null)
  provide(KEY, current)
  return current
}

/** The step's side: called once in the setup of the step (or of the form inside it). */
export function useWizardStep(step: WizardStep): void {
  const current = inject(KEY, null)
  if (!current) return
  current.value = step
  onBeforeUnmount(() => {
    // the next step may already have spoken: only this step's own word is taken back
    if (current.value === step) current.value = null
  })
}
