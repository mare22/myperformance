import { computed, inject, provide, type ComputedRef, type InjectionKey } from 'vue'

/** What `MpField` tells the control inside it: its id, what describes it, whether it is invalid. */
export interface FieldContext {
  id: ComputedRef<string>
  describedBy: ComputedRef<string | undefined>
  invalid: ComputedRef<boolean>
}

const KEY: InjectionKey<FieldContext> = Symbol('mp-field')

export function provideField(context: FieldContext): void {
  provide(KEY, context)
}

/** A control's id/aria from its own props first, then from the field around it. */
export function useFieldControl(props: { id?: string; invalid?: boolean }) {
  const field = inject(KEY, null)
  return {
    id: computed(() => props.id ?? field?.id.value),
    describedBy: computed(() => field?.describedBy.value),
    invalid: computed(() => props.invalid || field?.invalid.value || false),
  }
}
