/**
 * The arithmetic of the exercise cards while they are edited: what the API sent as a card becomes a
 * card that can be typed in, every tap makes a new list of them, and the list becomes the body of
 * the PUT (or of the POST of a session written by hand). Pure and without a word of any language:
 * numbers stay numbers here, the text of a field is kept beside its number only while it is typed.
 *
 * - A set as it came goes back as it came (kind, RPE, a second number such as the repetitions of a
 *   timed set), so what the editor does not show is never lost by saving it.
 * - Missing is null and never zero: an empty weight is no weight on file, a typed 0 kg too.
 */
import type { CardCount, ExerciseCard, ExerciseInput, ExerciseOption, LiftUnit, Limb, Muscle, SetKind } from '../api/strength/types'

/** The two numbers of a set, as MpExerciseSets names its columns. */
export type SetField = 'count' | 'weight'

export const COUNTS: readonly CardCount[] = ['reps', 'time', 'distance']

/** What a card is counted in: the field of a set that holds it, and the unit of its total. */
const FIELD = { reps: 'reps', time: 'seconds', distance: 'distance_m' } as const
const UNIT: Record<CardCount, LiftUnit> = { reps: 'reps', time: 's', distance: 'm' }

type Counted = Record<CardCount, number | null>
const NOTHING: Counted = { reps: null, time: null, distance: null }
const UNFILED = { ...NOTHING, weight_kg: null }

export interface EditSet {
  /** identity of the line while sets come and go */
  key: string
  /** the number the set shows under each count */
  counted: Counted
  /** the numbers it came with: null everywhere for a set added here */
  filed: Counted & { weight_kg: number | null }
  /** the counts whose number was only carried over from another one, not typed and not on file */
  carried: CardCount[]
  weight_kg: number | null
  kind: SetKind
  rpe: number | null
  /** the record of the day, as long as its numbers are the ones it came with */
  record: boolean
  /** the text of a field being typed in; null = the field shows its number */
  typed: Record<SetField, string | null>
}

/** The exercise of a card: from the session, from the picker, or a new name (all ids null). */
export interface Movement {
  user_exercise_id: number | null
  exercise_id: string | null
  name: string
  name_sr: string | null
  muscle: Muscle | null
  limb: Limb | null
  added_load: boolean
  /** what it is done with while no set has a weight */
  bare: 'bodyweight' | 'band' | null
}

export interface EditCard {
  /** the card's own `key` for one from the session, a new one otherwise */
  key: string
  /** the line that keeps its words of the sentence and its note; null for an exercise added here */
  line_id: number | null
  movement: Movement
  count: CardCount
  per_side: boolean
  sets: EditSet[]
}

/**
 * Keys made here are new in every page load too: an edit kept in the outbox comes back with the keys
 * of the page it was made on, and one of them met by a new card would tie the two together.
 */
const page = Math.random().toString(36).slice(2, 10)
let made = 0
const newKey = (kind: string) => `${kind}:${page}:${++made}`

// ------------------------------------------------------------------------------- in

function movementOfCard(card: ExerciseCard): Movement {
  const { user_exercise_id, exercise_id, name, name_sr, muscle, limb, added_load, load } = card
  // once the last weight is deleted: the body's own for an added-load exercise, else not known here
  const bare = load === 'weight' ? (added_load ? 'bodyweight' : null) : load
  return { user_exercise_id, exercise_id, name, name_sr, muscle, limb, added_load, bare }
}

function movementOfOption(option: ExerciseOption): Movement {
  const { user_exercise_id, exercise_id, name, name_sr, muscle, limb, added_load, load } = option
  return { user_exercise_id, exercise_id, name, name_sr, muscle, limb, added_load, bare: load }
}

/** An exercise nothing knows yet: named in the search field, the athlete's own once it is saved. */
function namedMovement(name: string): Movement {
  return { user_exercise_id: null, exercise_id: null, name, name_sr: null, muscle: null, limb: 'side', added_load: false, bare: null }
}

/** The session's cards as the editor holds them. */
export function editCards(cards: ReadonlyArray<ExerciseCard>): EditCard[] {
  return cards.map((card) => ({
    key: card.key,
    line_id: card.line_ids[0] ?? null,
    movement: movementOfCard(card),
    count: card.count,
    per_side: card.per_side,
    sets: card.sets.map((set) => {
      const counted: Counted = { reps: set.reps, time: set.seconds, distance: set.distance_m }
      return { key: newKey('set'), counted, filed: { ...counted, weight_kg: set.weight_kg }, carried: [], weight_kg: set.weight_kg, kind: set.kind, rpe: set.rpe, record: set.record, typed: { count: null, weight: null } }
    }),
  }))
}

function emptySet(): EditSet {
  return { key: newKey('set'), counted: { ...NOTHING }, filed: UNFILED, carried: [], weight_kg: null, kind: 'normal', rpe: null, record: false, typed: { count: null, weight: null } }
}

/** A card for a chosen exercise, counted and done as it was the last time, with one empty set. */
export function newCard(from: ExerciseOption | string): EditCard {
  const known = typeof from !== 'string'
  return {
    key: newKey('card'),
    line_id: null,
    movement: known ? movementOfOption(from) : namedMovement(from),
    count: known ? from.count : 'reps',
    per_side: known ? from.per_side : false,
    sets: [emptySet()],
  }
}

// ------------------------------------------------------------------------------- edits

/** The list with one card replaced by what `change` makes of it. */
export function changeCard(cards: EditCard[], key: string, change: (card: EditCard) => EditCard): EditCard[] {
  return cards.map((card) => (card.key === key ? change(card) : card))
}

/** Another exercise under the same sets. "Per side" goes where the new one is not done so, and the medal goes: it was the other one's. */
export function changeMovement(card: EditCard, to: ExerciseOption | string): EditCard {
  const movement = typeof to === 'string' ? namedMovement(to) : movementOfOption(to)
  return { ...card, movement, per_side: card.per_side && movement.limb !== null, sets: card.sets.map((set) => ({ ...set, record: false })) }
}

/**
 * What the sets are counted in. The number stays and changes its unit (45 repetitions, 0:45, 45 m);
 * a count that has numbers of its own, on file or typed, shows those again, so going back undoes
 * the switch. Weights stay as they are.
 */
export function setCount(card: EditCard, to: CardCount): EditCard {
  if (to === card.count) return card
  const from = card.count
  return {
    ...card,
    count: to,
    sets: card.sets.map((set) => {
      const typed = { ...set.typed, count: null }
      if (set.counted[to] !== null && !set.carried.includes(to)) return { ...set, typed }
      const value = set.counted[from]
      const carried = value === null ? null : to === 'distance' ? value : Math.round(value)
      return { ...set, typed, counted: { ...set.counted, [to]: carried }, carried: [...set.carried.filter((c) => c !== to), to] }
    }),
  }
}

/** "Reps per leg": one set on each side in turn. */
export function setSide(card: EditCard, on: boolean): EditCard {
  return { ...card, per_side: on && card.movement.limb !== null }
}

/** One more set like the last one: an ordinary set, without its RPE. */
export function addSet(card: EditCard): EditCard {
  const last = card.sets[card.sets.length - 1]
  const set = emptySet()
  if (last) {
    set.counted = { ...NOTHING, [card.count]: last.counted[card.count] }
    set.weight_kg = last.weight_kg
  }
  return { ...card, sets: [...card.sets, set] }
}

/** A keystroke in a field: the text as the field will show it, and the number it stands for. */
export function typeInto(card: EditCard, row: number, field: SetField, text: string): EditCard {
  const count = card.count
  return changeSet(card, row, (set) => {
    if (field === 'weight') {
      const next = typedDecimal(text)
      return { ...set, weight_kg: next.value, typed: { ...set.typed, weight: next.text } }
    }
    const next = count === 'time' ? typedTime(text) : count === 'reps' ? typedWhole(text) : typedDecimal(text)
    return {
      ...set,
      counted: { ...set.counted, [count]: next.value },
      carried: set.carried.filter((c) => c !== count),
      typed: { ...set.typed, count: next.text },
    }
  })
}

/** The field was left: from now on it shows its number, written the usual way ("0:90" is 1:30). */
export function leaveField(card: EditCard, row: number, field: SetField): EditCard {
  return changeSet(card, row, (set) => (set.typed[field] === null ? set : { ...set, typed: { ...set.typed, [field]: null } }))
}

function changeSet(card: EditCard, row: number, change: (set: EditSet) => EditSet): EditCard {
  return { ...card, sets: card.sets.map((set, i) => (i === row ? change(set) : set)) }
}

/** The card one place up (-1) or down (1); the ends hold it. */
export function moveCard(cards: EditCard[], key: string, by: -1 | 1): EditCard[] {
  const at = cards.findIndex((card) => card.key === key)
  const to = at + by
  if (at < 0 || to < 0 || to >= cards.length) return cards
  const next = [...cards]
  ;[next[at], next[to]] = [next[to]!, next[at]!]
  return next
}

/** What was taken out and from where: an exercise, or one set of an exercise that stays. */
export type Removed = { at: number; card: EditCard } | { at: number; set: EditSet; from: string }

export function removeCard(cards: EditCard[], key: string): { cards: EditCard[]; removed: Removed | null } {
  const at = cards.findIndex((card) => card.key === key)
  const card = cards[at]
  return card ? { cards: cards.filter((c) => c.key !== key), removed: { at, card } } : { cards, removed: null }
}

/** A set less; an exercise without its last set goes too. */
export function removeSet(cards: EditCard[], key: string, row: number): { cards: EditCard[]; removed: Removed | null } {
  const card = cards.find((c) => c.key === key)
  const set = card?.sets[row]
  if (!card || !set) return { cards, removed: null }
  if (card.sets.length === 1) return removeCard(cards, key)
  return { cards: changeCard(cards, key, (c) => ({ ...c, sets: c.sets.filter((s) => s !== set) })), removed: { at: row, set, from: key } }
}

/** Undo: what was taken out goes back to its place, as it was. */
export function restore(cards: EditCard[], removed: Removed): EditCard[] {
  if ('card' in removed) return [...cards.slice(0, removed.at), removed.card, ...cards.slice(removed.at)]
  return changeCard(cards, removed.from, (c) => ({ ...c, sets: [...c.sets.slice(0, removed.at), removed.set, ...c.sets.slice(removed.at)] }))
}

// ------------------------------------------------------------------------------- typing

export interface Typed {
  text: string
  value: number | null
}

/** More digits than any field holds are not taken. */
const DIGITS = 6

/**
 * A time fills from the right, two digits at a time: "45" is 0:45, "130" is 1:30, "12345" is
 * 1:23:45. Minutes over 59 seconds stay as typed ("0:90") until the field is left.
 */
export function typedTime(text: string): Typed {
  const digits = text.replace(/\D/g, '').replace(/^0+/, '').slice(0, DIGITS)
  if (digits === '') return { text: '', value: null }
  const part = (from: number) => Number(digits.padStart(DIGITS, '0').slice(from, from + 2))
  const value = part(0) * 3600 + part(2) * 60 + part(4)
  const seconds = digits.padStart(2, '0').slice(-2)
  const minutes = digits.slice(0, -2).slice(-2)
  const hours = digits.slice(0, -4)
  return { text: hours ? `${hours}:${minutes}:${seconds}` : `${minutes || '0'}:${seconds}`, value }
}

/** A whole number; nothing typed is null, a typed 0 is 0 (a repetition that did not go). */
export function typedWhole(text: string): Typed {
  const digits = text.replace(/\D/g, '').replace(/^0+(?=\d)/, '').slice(0, DIGITS)
  return { text: digits, value: digits === '' ? null : Number(digits) }
}

/** Kilograms or metres: a comma and a point both part the decimals, two at most; 0 is nothing. */
export function typedDecimal(text: string): Typed {
  const parts = /^(\d*)(?:([.,])(\d{0,2}))?/.exec(text.replace(/[^\d.,]/g, ''))
  const whole = (parts?.[1] ?? '').replace(/^0+(?=\d)/, '').slice(0, DIGITS)
  const rest = parts?.[3] ?? ''
  const value = Number(`${whole || '0'}.${rest || '0'}`)
  return { text: `${whole}${parts?.[2] ?? ''}${rest}`, value: value > 0 ? value : null }
}

// ------------------------------------------------------------------------------- out

/** Whether a set says nothing: no number of the kind the card counts, and no weight. */
const isEmpty = (card: EditCard, set: EditSet) => set.counted[card.count] === null && set.weight_kg === null

/** The first set that cannot be saved as it stands. */
export function firstEmpty(cards: EditCard[]): { key: string; row: number } | null {
  for (const card of cards) {
    const row = card.sets.findIndex((set) => isEmpty(card, set))
    if (row >= 0) return { key: card.key, row }
  }
  return null
}

/** The `exercises` of the PUT and of the POST: all of them, in order. */
export function exercisesBody(cards: ReadonlyArray<EditCard>): ExerciseInput[] {
  return cards.map((card) => {
    const { user_exercise_id, exercise_id, name } = card.movement
    const ref = user_exercise_id !== null ? { user_exercise_id } : exercise_id !== null ? { exercise: exercise_id } : { name }
    return {
      ...ref,
      ...(card.line_id === null ? {} : { line_ids: [card.line_id] }),
      count: card.count,
      per_side: card.per_side,
      sets: card.sets.map((set) => {
        // a second number on file (the repetitions of a timed set) goes back too, unless the shown
        // one is gone or was carried over from it: then it is the same number, not a second one
        const second = set.counted[card.count] !== null && set.filed[card.count] !== null
        const value = (count: CardCount) => (count === card.count || (second && set.filed[count] !== null) ? set.counted[count] : null)
        return { reps: value('reps'), weight_kg: set.weight_kg, seconds: value('time'), distance_m: value('distance'), kind: set.kind, rpe: set.rpe }
      }),
    }
  })
}

/** Whether saving would write anything else than what is there. */
export function isChanged(now: ReadonlyArray<EditCard>, before: ReadonlyArray<EditCard>): boolean {
  return JSON.stringify(exercisesBody(now)) !== JSON.stringify(exercisesBody(before))
}

type Named = Pick<Movement, 'user_exercise_id' | 'exercise_id' | 'name'>

/** The same exercise, also when only one of the two knows its place in the book yet. */
function sameMovement(a: Named, b: Named): boolean {
  if (a.user_exercise_id !== null && b.user_exercise_id !== null) return a.user_exercise_id === b.user_exercise_id
  if (a.exercise_id !== null && b.exercise_id !== null) return a.exercise_id === b.exercise_id
  return a.name.toLowerCase() === b.name.toLowerCase()
}

/**
 * Whether two sessions say the same: the same exercises in the same order with the same sets,
 * whatever their lines are. A save refused because the version moved on may be sent again over a
 * session that still says what the editor started from: only this device's own earlier write, which
 * landed meanwhile or whose answer was lost, stood in between.
 */
export function sameExercises(one: ReadonlyArray<EditCard>, other: ReadonlyArray<EditCard>): boolean {
  const facts = (card: EditCard) => {
    const [{ count, per_side, sets }] = exercisesBody([card]) as [ExerciseInput]
    return JSON.stringify([count, per_side, sets])
  }
  return one.length === other.length && one.every((card, i) => sameMovement(card.movement, other[i]!.movement) && facts(card) === facts(other[i]!))
}

/** The same edits over a session that changed meanwhile: a line that is gone is no longer named. */
export function onLines(cards: EditCard[], lineIds: ReadonlySet<number>): EditCard[] {
  return cards.map((card) => (card.line_id === null || lineIds.has(card.line_id) ? card : { ...card, line_id: null }))
}

const isRecord = (card: EditCard, set: EditSet) => set.record && set.counted[card.count] === set.filed[card.count] && set.weight_kg === set.filed.weight_kg

/**
 * An edited card as a card of the session, with the totals and the headline the API gives it once
 * it is saved: for the list beside the editor, and for a session that waits to be sent.
 */
export function cardOf(card: EditCard): ExerciseCard {
  const { bare, ...movement } = card.movement
  const sets = exercisesBody([card])[0]!.sets.map((set, i) => ({
    reps: set.reps ?? null,
    weight_kg: set.weight_kg ?? null,
    seconds: set.seconds ?? null,
    distance_m: set.distance_m ?? null,
    kind: set.kind ?? 'normal',
    rpe: set.rpe ?? null,
    record: isRecord(card, card.sets[i]!),
  }))
  const sum = (values: Array<number | null>): number | null => {
    const known = values.filter((v): v is number => v !== null)
    return known.length ? Math.round(known.reduce((a, b) => a + b, 0) * 100) / 100 : null
  }
  const heaviest = (pool: typeof sets): number | null => {
    const weights = pool.flatMap((set) => (set.weight_kg === null ? [] : [set.weight_kg]))
    return weights.length ? Math.max(...weights) : null
  }
  const totals = { sets: sets.length, reps: sum(sets.map((s) => s.reps)), seconds: sum(sets.map((s) => s.seconds)), distance_m: sum(sets.map((s) => s.distance_m)) }
  // the heaviest working set; a warm-up only where no working set has a weight
  const kg = heaviest(sets.filter((s) => s.kind !== 'warmup')) ?? heaviest(sets)
  return {
    ...movement,
    key: card.key,
    line_ids: card.line_id === null ? [] : [card.line_id],
    ref: movement.user_exercise_id === null ? null : `ue:${movement.user_exercise_id}`,
    count: card.count,
    per_side: card.per_side,
    load: kg !== null ? 'weight' : bare,
    totals,
    headline:
      kg === null
        ? { unit: UNIT[card.count], value: totals[FIELD[card.count]], record: false }
        : { unit: 'kg', value: kg, record: sets.some((s) => s.record && s.weight_kg === kg) },
    sets,
  }
}

/** The number of a set the card counts. */
export function countedOf(card: Pick<ExerciseCard, 'count'>, set: ExerciseCard['sets'][number]): number | null {
  return set[FIELD[card.count]]
}

/**
 * The grey line of a head: how many sets, and then the total of what is counted beside a weight, or
 * what the exercise was done with; nothing more where a weight is missing or nothing was counted.
 */
export interface GreyLine {
  sets: number
  total: { unit: LiftUnit; value: number; limb: Limb | null } | null
  load: 'bodyweight' | 'band' | null
}

export function greyLine(card: ExerciseCard): GreyLine {
  const value = card.totals[FIELD[card.count]]
  return {
    sets: card.totals.sets,
    total: card.load === 'weight' && value !== null ? { unit: UNIT[card.count], value, limb: card.per_side ? card.limb : null } : null,
    load: card.load === 'weight' ? null : card.load,
  }
}

/** The section's own count: exercises and sets. */
export function countOf(cards: ReadonlyArray<ExerciseCard>): { exercises: number; sets: number } {
  return { exercises: cards.length, sets: cards.reduce((n, card) => n + card.totals.sets, 0) }
}

/**
 * Where each edited card stands after the save: its key in the editor => its key in the answer, so
 * that the cards that were open are open again. Two cards of one exercise come back as one.
 */
export function keysAfter(edited: ReadonlyArray<EditCard>, saved: ReadonlyArray<ExerciseCard>): Map<string, string> {
  const keys = new Map<string, string>()
  for (const card of edited) {
    const found = saved.find((c) => c.count === card.count && c.per_side === card.per_side && sameMovement(card.movement, c))
    if (found) keys.set(card.key, found.key)
  }
  return keys
}

/**
 * The place in the editor a refusal speaks of: "exercises.0.sets.2.weight_kg" is the weight of the
 * third set of the first card. `named`: it is about which exercise the card is, so choosing another
 * one answers it; "exercises.0.sets" (too many of them) is not.
 */
export function placeOf(path: string): { card: number; row: number | null; field: SetField; named: boolean } | null {
  const parts = /^exercises\.(\d+)(?:\.sets\.(\d+)(?:\.(\w+))?)?/.exec(path)
  if (!parts) return null
  const named = /^exercises\.\d+\.(name|exercise|user_exercise_id)$/.test(path)
  return { card: Number(parts[1]), row: parts[2] === undefined ? null : Number(parts[2]), field: parts[3] === 'weight_kg' ? 'weight' : 'count', named }
}
