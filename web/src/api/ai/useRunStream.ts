/**
 * Follow one run live and fold its events into what a screen draws: the answer's blocks in
 * order (text as it streams, one block per tool call), notices,
 * and at the end the run and the stored message from `done`. Reconnects and resumes on its own
 * (followRun); stops when the run ends, when the component unmounts or when the id changes.
 *
 * When the run ends it refreshes what the run may have changed: the thread and its list, the
 * month's usage, proposals (a chat run may make some), and for processing the diary and the gym log.
 */

import { useQueryClient } from '@tanstack/vue-query'
import { onScopeDispose, ref, shallowRef, toValue, watch, type MaybeRefOrGetter } from 'vue'
import { followRun, type FollowState, type RunFollower, type StreamFailure } from './stream'
import { aiKeys } from './queries'
import { invalidateAfterProcessing } from './mutations'
import { foldEvent, type LiveBlock } from './fold'
import type { AiRun, ChatMessage, MessageBlock } from './types'

export type RunStreamStatus = 'idle' | 'connecting' | 'streaming' | 'waiting' | 'done' | 'error'

export function useRunStream(runId: MaybeRefOrGetter<number | null | undefined>) {
  const qc = useQueryClient()
  const blocks = ref<MessageBlock[]>([])
  const status = ref<RunStreamStatus>('idle')
  const run = shallowRef<AiRun | null>(null)
  const message = shallowRef<ChatMessage | null>(null)
  const notices = ref<{ kind: string; message: string; final: boolean }[]>([])
  const failure = shallowRef<StreamFailure | null>(null)
  let follower: RunFollower | null = null

  const stop = () => {
    follower?.close()
    follower = null
  }

  const start = (id: number) => {
    stop()
    const live: LiveBlock[] = []
    const refused = new Set<string>()
    blocks.value = []
    notices.value = []
    run.value = null
    message.value = null
    failure.value = null
    status.value = 'connecting'
    const publish = () => {
      blocks.value = live
        .filter((b) => b.type !== 'text' || (!(b.messageId && refused.has(b.messageId)) && b.text !== ''))
        .map((b) => (b.type === 'text' ? { type: 'text' as const, text: b.text } : { ...b }))
    }
    const mine = followRun(id, {
      onState: (s: FollowState) => {
        if (status.value === 'done' || status.value === 'error') return
        status.value = s === 'open' ? 'streaming' : s === 'waiting' ? 'waiting' : s === 'connecting' ? 'connecting' : status.value
      },
      onEvent: (event) => {
        if (event.type === 'done') {
          run.value = event.run
          message.value = event.message
          if (event.message) blocks.value = event.message.blocks
          status.value = 'done'
          qc.setQueryData(aiKeys.run(event.run.id), event.run)
          if (event.run.thread_id) void qc.invalidateQueries({ queryKey: aiKeys.thread(event.run.thread_id) })
          void qc.invalidateQueries({ queryKey: aiKeys.threadsAll() })
          void qc.invalidateQueries({ queryKey: aiKeys.settings() })
          void qc.invalidateQueries({ queryKey: aiKeys.proposalsAll() })
          // only a processing run has an item
          if (event.run.subject) invalidateAfterProcessing(qc)
          return
        }
        if (event.type === 'error') notices.value = [...notices.value, { kind: event.kind, message: event.message, final: event.final }]
        foldEvent(live, refused, event)
        publish()
      },
      onError: (f) => {
        failure.value = f
        status.value = 'error'
      },
    })
    follower = mine
  }

  watch(
    () => toValue(runId),
    (id) => (id ? start(id) : stop()),
    { immediate: true },
  )
  onScopeDispose(stop)

  return {
    /** the answer so far: text and tool calls in order (the stored message's blocks once done) */
    blocks,
    status,
    /** the run as it ended (from done) */
    run,
    /** chat: the stored assistant message (from done) */
    message,
    /** notices along the way (a retry, a withheld part) and the final error, if it failed */
    notices,
    /** the stream was refused (401/403/404): following stopped */
    failure,
    /** stop following (the run goes on; cancel it with useCancelRunMutation) */
    stop,
    /** the last event id seen, to resume elsewhere */
    lastEventId: () => follower?.lastEventId ?? null,
  }
}
