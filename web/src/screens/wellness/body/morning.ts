import { useQueryClient } from '@tanstack/vue-query'
import { fetchBody, wellnessKeys, type BodyPayload } from '../../../api/wellness'
import { morningDue, type MorningMark } from '../../../lib/body'

/**
 * The step after the morning check-in (/body/morning) is asked once a day on a device: the day it
 * was last finished or skipped is kept here, in localStorage. Whether there is anything to ask is
 * the Body page's answer (what is open, and what yesterday already holds); the rule is
 * lib/body.ts `morningDue`.
 */
const KEY = 'mp.body.morning'

/** Never throws: private mode or cleared data reads as "not asked yet" (one extra question, never a crash). */
export function readMorningMark(): MorningMark | null {
  try {
    const parsed = JSON.parse(localStorage.getItem(KEY) ?? 'null') as Partial<MorningMark> | null
    if (!parsed || typeof parsed.date !== 'string' || (parsed.state !== 'done' && parsed.state !== 'skipped')) return null
    return { date: parsed.date, state: parsed.state }
  } catch {
    return null
  }
}

export function writeMorningMark(mark: MorningMark): void {
  try {
    localStorage.setItem(KEY, JSON.stringify(mark))
  } catch {
    // nothing to keep it in: the step may be offered once more today
  }
}

export function useMorningStep() {
  const qc = useQueryClient()

  /**
   * Whether to show the step now, right after a check-in was saved. Asks the API what is open;
   * without a connection it goes by the Body page as this device last saw it, and without that
   * there is nothing to ask about. The answer must come now or not at all: the request runs
   * whatever the browser says about the network (`networkMode: 'always'`, where the default would
   * hold it until the connection is back and answer minutes later), fails at once without one,
   * is not tried again, and does not join a request of the Body page that is itself waiting for
   * the connection.
   */
  async function due(): Promise<boolean> {
    const key = wellnessKeys.body({})
    let body: BodyPayload | undefined
    try {
      if (qc.getQueryState(key)?.fetchStatus === 'paused') throw new Error('offline')
      body = await qc.fetchQuery({ queryKey: key, queryFn: ({ signal }) => fetchBody(signal), staleTime: 0, networkMode: 'always', retry: false })
    } catch {
      body = qc.getQueryData<BodyPayload>(key)
    }
    return morningDue(body, readMorningMark())
  }

  return { due }
}
