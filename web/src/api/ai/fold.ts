/**
 * Folding a run's live events into the blocks a screen draws - the same rules the server stores
 * the answer by (App\Domain\Ai\Chat::blocks): text in order per model message, one block
 * per tool call, a message the safety filter withheld dropped. Pure; useRunStream uses it.
 */

import type { RunStreamEvent, ToolBlock } from './types'

export interface LiveText {
  type: 'text'
  text: string
  messageId: string | null
}

/** Fold one event into the live blocks (the same rules the server stores the answer by). */
export function foldEvent(blocks: LiveBlock[], refused: Set<string>, event: RunStreamEvent): void {
  switch (event.type) {
    case 'text_delta': {
      const last = blocks[blocks.length - 1]
      if (last && last.type === 'text' && last.messageId === event.message_id) last.text += event.text
      else blocks.push({ type: 'text', text: event.text, messageId: event.message_id })
      break
    }
    case 'tool_start':
      blocks.push({ type: 'tool', id: event.id, tool: event.tool, name: event.allowed ? null : (event.name ?? null), allowed: event.allowed, args: event.args ?? null, ok: null, ms: null, error: null })
      break
    case 'tool_end': {
      const tool = blocks.find((b): b is ToolBlock => b.type === 'tool' && b.id === event.id)
      if (tool) {
        tool.ok = event.ok
        tool.ms = event.ms
        tool.error = event.error
      }
      break
    }
    case 'error':
      if (event.kind === 'refused' && event.message_id) refused.add(event.message_id)
      break
    default:
      break
  }
}

/** A text block while it streams: which model message it belongs to (for a withheld one). */
export type LiveBlock = LiveText | ToolBlock
