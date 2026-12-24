/**
 * The coach's credential between being stored and its test's end: on file, and not known to work.
 * A step that is left in that time takes it back (`forget`), because nobody is there any more to
 * hear that Claude refused it. `forget` may fail: the credential then stays on file, unproved.
 */
export function unprovedCredential(forget: () => Promise<unknown>) {
  let left = false
  let waiting = false
  const takeBack = () => void forget().catch(() => undefined)
  return {
    /** the step is gone */
    left: () => left,
    /** The credential is on file now. False when the step was left meanwhile: it is taken back and there is nothing to test. */
    stored(): boolean {
      if (left) takeBack()
      else waiting = true
      return !left
    },
    /** The test ended, or could not start: what becomes of the credential is the step's to decide. */
    settled(): void {
      waiting = false
    },
    leave(): void {
      left = true
      if (waiting) takeBack()
      waiting = false
    },
  }
}
