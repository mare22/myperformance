import { ref } from 'vue'

/** Copy text to the clipboard and say how it went ('copied' | 'failed' | null). */
export function useCopy() {
  const state = ref<'copied' | 'failed' | null>(null)
  let timer: ReturnType<typeof setTimeout> | undefined

  async function copy(text: string): Promise<void> {
    clearTimeout(timer)
    try {
      await navigator.clipboard.writeText(text)
      state.value = 'copied'
    } catch {
      state.value = 'failed'
    }
    timer = setTimeout(() => (state.value = null), 4000)
  }

  return { state, copy }
}
