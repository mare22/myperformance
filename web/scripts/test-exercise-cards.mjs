// Unit tests of the exercise editor's arithmetic (src/lib/exerciseCards.ts), node's own test runner:
//   node --test scripts/test-exercise-cards.mjs      (from web/; Node 22.18+ strips the types itself)
// Cards to edits and back to the body of the PUT, what typing makes of a text, switching what is
// counted and back, a set removed and brought back, what counts as a change, the grey line and the
// headline of an edited card, and where the cards stand after a save. All data is invented.
import { test } from 'node:test'
import assert from 'node:assert/strict'
import {
  addSet, cardOf, changeCard, changeMovement, countOf, countedOf, editCards, exercisesBody, firstEmpty, greyLine, isChanged, keysAfter,
  leaveField, moveCard, newCard, onLines, placeOf, removeCard, removeSet, restore, sameExercises, setCount, setSide, typeInto, typedDecimal, typedTime, typedWhole,
} from '../src/lib/exerciseCards.ts'

const set = (extra = {}) => ({ reps: null, weight_kg: null, seconds: null, distance_m: null, kind: 'normal', rpe: null, record: false, ...extra })
const card = (id, extra = {}) => ({
  key: `ue:${id}:${extra.count ?? 'reps'}`,
  line_ids: [id * 10],
  ref: `ue:${id}`,
  user_exercise_id: id,
  exercise_id: `Exercise_${id}`,
  name: `Exercise ${id}`,
  name_sr: null,
  muscle: 'chest',
  limb: null,
  count: 'reps',
  per_side: false,
  added_load: false,
  load: 'weight',
  totals: { sets: 0, reps: null, seconds: null, distance_m: null },
  headline: { unit: 'kg', value: null, record: false },
  sets: [],
  ...extra,
})

const bench = card(1, {
  line_ids: [6, 7],
  sets: [
    set({ reps: 5, weight_kg: 50, kind: 'warmup' }),
    set({ reps: 5, weight_kg: 62.5 }),
    set({ reps: 3, weight_kg: 65, rpe: 9, record: true }),
  ],
})
const plank = card(2, { count: 'time', added_load: true, load: 'bodyweight', limb: 'side', muscle: 'abdominals', sets: [set({ seconds: 60 }), set({ seconds: 75, record: true })] })
const squat = card(3, { limb: 'leg', per_side: true, muscle: 'quadriceps', key: 'ue:3:reps:side', sets: [set({ reps: 10, weight_kg: 24 }), set({ reps: 10, weight_kg: 24 })] })
const option = (extra = {}) => ({ user_exercise_id: 9, exercise_id: 'Farmers_Walk', name: "Farmer's Walk", name_sr: 'farmerski hod', muscle: 'forearms', limb: 'arm', count: 'distance', per_side: false, added_load: false, load: null, last_date: null, ...extra })

const only = (cards) => cards[0]
const values = (c) => c.sets.map((s) => s.counted[c.count])

test('cards go back to the server as they came: the first line, the kind, the RPE, and a second number of a set', () => {
  const both = card(4, { count: 'time', sets: [set({ seconds: 40, reps: 8 })] })
  assert.deepEqual(exercisesBody(editCards([bench, both])), [
    {
      user_exercise_id: 1,
      line_ids: [6],
      count: 'reps',
      per_side: false,
      sets: [
        { reps: 5, weight_kg: 50, seconds: null, distance_m: null, kind: 'warmup', rpe: null },
        { reps: 5, weight_kg: 62.5, seconds: null, distance_m: null, kind: 'normal', rpe: null },
        { reps: 3, weight_kg: 65, seconds: null, distance_m: null, kind: 'normal', rpe: 9 },
      ],
    },
    { user_exercise_id: 4, line_ids: [40], count: 'time', per_side: false, sets: [{ reps: 8, weight_kg: null, seconds: 40, distance_m: null, kind: 'normal', rpe: null }] },
  ])
})

test('an exercise is named by the book, else by the catalogue, else by its name; a new one names no line', () => {
  const [unresolved] = editCards([card(5, { user_exercise_id: null, exercise_id: null, ref: null, name: 'Odd Thing', sets: [set({ reps: 12 })] })])
  const bodies = exercisesBody([unresolved, newCard(option({ user_exercise_id: null })), newCard(option()), newCard('Sandbag carry')])
  assert.deepEqual(bodies.map(({ sets: _sets, count: _count, per_side: _side, ...ref }) => ref), [
    { name: 'Odd Thing', line_ids: [50] },
    { exercise: 'Farmers_Walk' },
    { user_exercise_id: 9 },
    { name: 'Sandbag carry' },
  ])
})

test('a new card starts as the exercise was done the last time, with one empty set', () => {
  const walk = newCard(option({ per_side: true }))
  assert.deepEqual([walk.count, walk.per_side, walk.sets.length, walk.line_id], ['distance', true, 1, null])
  assert.deepEqual(cardOf(walk).headline, { unit: 'm', value: null, record: false }) // a dash, not 0
  assert.deepEqual([newCard('Sandbag carry').count, newCard('Sandbag carry').movement.limb], ['reps', 'side'])
  assert.notEqual(newCard(option()).key, newCard(option()).key)
})

test('a time fills from the right and is written the usual way once the field is left', () => {
  for (const [text, shown, seconds] of [
    ['', '', null],
    ['0', '', null],
    ['5', '0:05', 5],
    ['45', '0:45', 45],
    ['0:450', '4:50', 290],
    ['130', '1:30', 90],
    ['90', '0:90', 90],
    ['7500', '75:00', 4500],
    ['12345', '1:23:45', 5025],
    ['0:4', '0:04', 4], // the last digit deleted from 0:45
    ['0:0', '', null], // and then the next one
    ['a1b', '0:01', 1],
    ['12345678', '12:34:56', 45296],
  ]) {
    assert.deepEqual(typedTime(text), { text: shown, value: seconds }, text)
  }
  const typed = typeInto(only(editCards([plank])), 0, 'count', '90')
  assert.equal(typed.sets[0].typed.count, '0:90')
  const left = leaveField(typed, 0, 'count')
  assert.equal(left.sets[0].typed.count, null)
  assert.equal(left.sets[0].counted.time, 90)
})

test('a comma and a point both part the decimals; nothing and 0 are no weight', () => {
  for (const [text, shown, value] of [
    ['82,5', '82,5', 82.5],
    ['82.5', '82.5', 82.5],
    ['82,', '82,', 82],
    [',5', ',5', 0.5],
    ['0,5', '0,5', 0.5],
    ['005', '5', 5],
    ['1,255', '1,25', 1.25],
    ['1.2.3', '1.2', 1.2],
    ['80 kg', '80', 80],
    ['-7', '7', 7],
    ['0', '0', null],
    ['', '', null],
    [',', ',', null],
  ]) {
    assert.deepEqual(typedDecimal(text), { text: shown, value }, text)
  }
})

test('repetitions are whole; 0 is a number there, nothing typed is not', () => {
  assert.deepEqual(typedWhole('12'), { text: '12', value: 12 })
  assert.deepEqual(typedWhole('1,5x'), { text: '15', value: 15 })
  assert.deepEqual(typedWhole('0'), { text: '0', value: 0 })
  assert.deepEqual(typedWhole('08'), { text: '8', value: 8 })
  assert.deepEqual(typedWhole(''), { text: '', value: null })
})

test('switching what is counted keeps the number and changes its unit; going back brings the old ones', () => {
  const reps = only(editCards([bench]))
  const time = setCount(reps, 'time')
  assert.deepEqual(values(time), [5, 5, 3])
  assert.deepEqual(exercisesBody([time])[0].sets[0], { reps: null, weight_kg: 50, seconds: 5, distance_m: null, kind: 'warmup', rpe: null })
  assert.deepEqual(time.sets.map((s) => s.weight_kg), [50, 62.5, 65])
  const back = setCount(time, 'reps')
  assert.equal(isChanged([back], [reps]), false)

  // typed under the other count: both keep their own from then on
  const typed = setCount(typeInto(time, 0, 'count', '45'), 'reps')
  assert.deepEqual(values(typed), [5, 5, 3])
  assert.deepEqual(values(setCount(typed, 'time')), [45, 5, 3])
  // a number that was only carried over follows the one it stands for
  assert.deepEqual(values(setCount(typeInto(back, 1, 'count', '8'), 'time')), [5, 8, 3])
  assert.equal(setCount(reps, 'reps'), reps)
})

test('a switch rounds what cannot be parted, keeps a gap a gap, and shows a second number of the set as it is', () => {
  const walk = only(editCards([card(4, { count: 'distance', sets: [set({ distance_m: 12.5 }), set({ weight_kg: 20 })] })]))
  assert.deepEqual(values(setCount(walk, 'reps')), [13, null])
  const both = only(editCards([card(4, { count: 'time', sets: [set({ seconds: 40, reps: 8 })] })]))
  const reps = setCount(both, 'reps')
  assert.deepEqual(values(reps), [8])
  assert.deepEqual([exercisesBody([reps])[0].sets[0].reps, exercisesBody([reps])[0].sets[0].seconds], [8, 40])
  // the shown number deleted: the hidden one does not stay behind unseen
  assert.equal(exercisesBody([typeInto(both, 0, 'count', '')])[0].sets[0].reps, null)
})

test('per side is offered by the exercise: another one without it takes the mark away', () => {
  const [edit] = editCards([squat])
  assert.equal(exercisesBody([setSide(edit, false)])[0].per_side, false)
  assert.equal(setSide(only(editCards([bench])), true).per_side, false)
  assert.equal(changeMovement(edit, option()).per_side, true)
  const barbell = changeMovement(edit, option({ limb: null }))
  assert.equal(barbell.per_side, false)
  assert.deepEqual([barbell.line_id, barbell.sets, barbell.count], [edit.line_id, edit.sets, 'reps']) // the sets stay
  assert.deepEqual(exercisesBody([changeMovement(edit, 'Sandbag squat')])[0].name, 'Sandbag squat')
})

test('a new set is the last one again: an ordinary set without its RPE or its medal', () => {
  const more = addSet(only(editCards([bench])))
  assert.deepEqual(exercisesBody([more])[0].sets.at(-1), { reps: 3, weight_kg: 65, seconds: null, distance_m: null, kind: 'normal', rpe: null })
  assert.equal(more.sets.at(-1).record, false)
  assert.equal(new Set(more.sets.map((s) => s.key)).size, 4)
})

test('a set removed: the rest close up, and undo puts it back in its place as it was', () => {
  const before = editCards([bench, plank])
  const { cards, removed } = removeSet(before, bench.key, 1)
  assert.deepEqual(cards[0].sets.map((s) => s.weight_kg), [50, 65])
  // what was typed after it stays after the undo
  const typed = changeCard(cards, bench.key, (c) => typeInto(c, 1, 'weight', '70'))
  assert.deepEqual(restore(typed, removed)[0].sets.map((s) => s.weight_kg), [50, 62.5, 70])
  assert.equal(isChanged(restore(cards, removed), before), false)
})

test('the last set takes its exercise with it, and undo brings both', () => {
  const before = editCards([bench, card(4, { sets: [set({ reps: 20 })] }), plank])
  const { cards, removed } = removeSet(before, 'ue:4:reps', 0)
  assert.deepEqual(cards.map((c) => c.key), [bench.key, plank.key])
  assert.deepEqual(restore(cards, removed), before)
  assert.deepEqual(restore(removeCard(before, plank.key).cards, removeCard(before, plank.key).removed), before)
  assert.deepEqual(removeCard(before, 'nobody'), { cards: before, removed: null })
  assert.deepEqual(removeSet(before, bench.key, 9), { cards: before, removed: null })
})

test('an exercise moves one place, and the ends hold it', () => {
  const cards = editCards([bench, plank, squat])
  const keys = (list) => list.map((c) => c.movement.user_exercise_id)
  assert.deepEqual(keys(moveCard(cards, plank.key, -1)), [2, 1, 3])
  assert.deepEqual(keys(moveCard(cards, plank.key, 1)), [1, 3, 2])
  assert.equal(moveCard(cards, bench.key, -1), cards)
  assert.equal(moveCard(cards, squat.key, 1), cards)
})

test('a change is what saving would write: the same number typed again is none', () => {
  const before = editCards([bench, plank])
  const same = changeCard(before, bench.key, (c) => typeInto(typeInto(c, 0, 'weight', '5'), 0, 'weight', '50,0'))
  assert.equal(isChanged(same, before), false)
  assert.equal(isChanged(changeCard(before, bench.key, (c) => typeInto(c, 0, 'weight', '')), before), true)
  assert.equal(isChanged(moveCard(before, bench.key, 1), before), true)
  assert.equal(isChanged(changeCard(before, plank.key, (c) => setSide(c, true)), before), true)
  assert.equal(isChanged([], []), false)
})

test('a set with no number at all cannot be saved; a weight alone can', () => {
  assert.equal(firstEmpty(editCards([bench, plank])), null)
  assert.equal(firstEmpty(editCards([card(4, { sets: [set({ weight_kg: 80 })] })])), null)
  const cards = [...editCards([bench]), changeCard(editCards([plank]), plank.key, (c) => typeInto(c, 1, 'count', ''))[0]]
  assert.deepEqual(firstEmpty(cards), { key: plank.key, row: 1 })
})

test('the headline of an edited card is the heaviest working set, else the total of what is counted', () => {
  const [edit] = editCards([bench])
  assert.deepEqual(cardOf(edit).headline, { unit: 'kg', value: 65, record: true })
  assert.deepEqual(cardOf(edit).totals, { sets: 3, reps: 13, seconds: null, distance_m: null })
  assert.deepEqual(cardOf(typeInto(edit, 1, 'weight', '67,5')).headline, { unit: 'kg', value: 67.5, record: false })
  assert.deepEqual(cardOf(typeInto(edit, 0, 'weight', '100')).headline, { unit: 'kg', value: 65, record: true }) // a warm-up is no headline
  // the medal is for the number it was given to: it goes with a change and comes back with the number
  const changed = typeInto(edit, 2, 'count', '4')
  assert.deepEqual([cardOf(changed).headline.record, cardOf(changed).sets[2].record], [false, false])
  assert.equal(cardOf(typeInto(changed, 2, 'count', '3')).sets[2].record, true)
  assert.equal(cardOf(setCount(edit, 'time')).sets[2].record, false)
  assert.deepEqual(cardOf(only(editCards([plank]))).headline, { unit: 's', value: 135, record: false })
})

test('the grey line: a total beside a weight, what it was done with otherwise, nothing for a gap', () => {
  const line = (c) => greyLine(cardOf(c))
  assert.deepEqual(line(only(editCards([bench]))), { sets: 3, total: { unit: 'reps', value: 13, limb: null }, load: null })
  assert.deepEqual(line(only(editCards([squat]))), { sets: 2, total: { unit: 'reps', value: 20, limb: 'leg' }, load: null })
  assert.deepEqual(line(only(editCards([plank]))), { sets: 2, total: null, load: 'bodyweight' })
  const [barbell] = editCards([card(4, { sets: [set({ reps: 8, weight_kg: 60 })] })])
  assert.deepEqual(line(typeInto(barbell, 0, 'weight', '')), { sets: 1, total: null, load: null })
  // a pull-up without its added kilograms is body weight again
  const [pullup] = editCards([card(5, { added_load: true, sets: [set({ reps: 5, weight_kg: 15 })] })])
  assert.deepEqual(line(typeInto(pullup, 0, 'weight', '')), { sets: 1, total: null, load: 'bodyweight' })
  assert.deepEqual(line(typeInto(pullup, 0, 'count', '')), { sets: 1, total: null, load: null })
  assert.deepEqual(countOf(editCards([bench, plank]).map(cardOf)), { exercises: 2, sets: 5 })
  assert.equal(countedOf(plank, plank.sets[1]), 75)
})

test('after the save the cards that were open are found again under their new keys', () => {
  const edited = [setCount(only(editCards([bench])), 'time'), ...editCards([squat]), newCard('Sandbag carry'), newCard('Never saved')]
  const saved = [card(1, { count: 'time' }), squat, card(8, { name: 'Sandbag Carry', exercise_id: null })]
  assert.deepEqual([...keysAfter(edited, saved)], [[bench.key, 'ue:1:time'], [squat.key, squat.key], [edited[2].key, 'ue:8:reps']])
})

test('over a session that changed meanwhile a line that is gone is no longer named', () => {
  const cards = onLines(editCards([bench, plank]), new Set([20]))
  assert.deepEqual(exercisesBody(cards).map((e) => e.line_ids), [undefined, [20]])
})

test('a card made in another page load never shares a key with one made in this', async () => {
  const again = await import('../src/lib/exerciseCards.ts?another-load')
  const here = [newCard('Pushups'), newCard('Plank')]
  const there = [again.newCard('Back Squat'), again.newCard('Dips')]
  const keys = [...here, ...there].flatMap((c) => [c.key, ...c.sets.map((row) => row.key)])
  assert.equal(new Set(keys).size, keys.length)
  // an edit kept from before keeps its keys, and typing in a new card leaves it alone
  const kept = editCards([cardOf(there[0])])
  const list = changeCard([...kept, newCard('Plank')], kept[0].key, (c) => typeInto(c, 0, 'count', '8'))
  assert.deepEqual(list.map((c) => cardOf(c).sets[0].reps), [8, null])
})

test('two sessions say the same whatever their lines are, and not when an exercise, a set or their order differs', () => {
  const a = card(1, { sets: [set({ reps: 5, weight_kg: 60 })] })
  const b = card(2, { count: 'time', sets: [set({ seconds: 45 })] })
  const same = (one, other) => sameExercises(editCards(one), editCards(other))
  assert.equal(same([a, b], [{ ...a, line_ids: [99], key: 'other' }, b]), true)
  // written by hand offline: the book's number is known only after the server has it
  assert.equal(same([{ ...a, user_exercise_id: null, exercise_id: null, name: 'exercise 1' }], [a]), true)
  assert.equal(same([a, b], [b, a]), false)
  assert.equal(same([a, b], [a]), false)
  assert.equal(same([a], [{ ...a, sets: [set({ reps: 5, weight_kg: 62.5 })] }]), false)
  assert.equal(same([a], [{ ...a, sets: [...a.sets, set({ reps: 5 })] }]), false)
  assert.equal(same([a], [{ ...a, per_side: true }]), false)
  assert.equal(same([a], [card(3, { sets: a.sets })]), false)
  assert.equal(same([], []), true)
})

test('another exercise under the same sets leaves the medal behind', () => {
  const [bench] = editCards([card(1, { sets: [set({ reps: 1, weight_kg: 180, record: true })] })])
  assert.equal(cardOf(changeMovement(bench, 'Deadlift')).headline.record, false)
  assert.deepEqual(cardOf(changeMovement(bench, 'Deadlift')).sets.map((row) => [row.weight_kg, row.record]), [[180, false]])
})

test('a refusal is read back to its field', () => {
  assert.deepEqual(placeOf('exercises.0.sets.2.weight_kg'), { card: 0, row: 2, field: 'weight', named: false })
  assert.deepEqual(placeOf('exercises.3.sets.0.seconds'), { card: 3, row: 0, field: 'count', named: false })
  assert.deepEqual(placeOf('exercises.0.sets.2'), { card: 0, row: 2, field: 'count', named: false })
  assert.deepEqual(placeOf('exercises.1.name'), { card: 1, row: null, field: 'count', named: true })
  // too many sets, an unknown line: nothing another exercise would answer
  assert.deepEqual(placeOf('exercises.1.sets'), { card: 1, row: null, field: 'count', named: false })
  assert.deepEqual(placeOf('exercises.1.line_ids.0'), { card: 1, row: null, field: 'count', named: false })
  assert.equal(placeOf('version'), null)
})
