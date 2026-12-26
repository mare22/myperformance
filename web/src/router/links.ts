import type { JournalType } from '../api/wellness/types'

/**
 * Links whose address holds one word of a fixed list. vue-router does not check a param against
 * its route's pattern: a word that is not on the list still makes an address, and the screen
 * behind it has nothing to draw. So these two links are made only here, where the word has a type
 * (scripts/test-addresses.mjs fails on one written by hand).
 */

/** The tabs of Statistics, as they stand in its address and in the order of the strip. */
export const STATS_TABS = ['running', 'load', 'zones', 'efficiency', 'strength', 'nutrition'] as const
export type StatsTab = (typeof STATS_TABS)[number]

export const statsLink = (tab: StatsTab) => ({ name: 'stats', params: { tab } })

/** The records a person starts on the Body page: every type of the journal but a weight, which the check-in writes. */
export const ENTRY_KINDS = ['injury', 'illness', 'note'] as const satisfies readonly JournalType[]
export type EntryKind = (typeof ENTRY_KINDS)[number]

export const newEntryLink = (kind: EntryKind) => ({ name: 'body-new-entry', params: { kind } })
