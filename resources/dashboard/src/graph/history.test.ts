import { describe, expect, it } from 'vitest'
import { BOUND, EMPTY, changes, keysChanged, record, redo, samePlaces, seal, undo, type EditKind, type Entry, type History, type Snapshot } from './history'
import type { Positions } from './shape'

type Copy = { name: string }

function snap(copy: Copy | null, positions: Positions = {}, gone: Positions = {}, chosen: string[] = []): Snapshot<Copy> {
  return { copy, positions, gone, chosen }
}

function entry(kind: EditKind, before: Snapshot<Copy>, after: Snapshot<Copy>, joins: Entry<Copy>['joins'] = null): Omit<Entry<Copy>, 'sealed'> {
  return { kind, label: `${kind} label`, before, after, joins }
}

const base: History<Copy> = EMPTY

describe('record, undo and redo', () => {
  it('records two entries, undoes the second, redoes it, and answers null past either end', () => {
    const a = snap(null)
    const b = snap({ name: 'b' })
    const c = snap({ name: 'c' })
    let history = record(base, entry('add', a, b))

    history = record(history, entry('rename', b, c))

    expect(history.done).toHaveLength(2)

    const undone = undo(history)!

    // Fails without: the move of the top of `done` to `undone` in undo().
    expect(undone.entry.after).toBe(c)
    expect(undone.history.done).toHaveLength(1)
    expect(undone.history.undone).toHaveLength(1)

    const redone = redo(undone.history)!

    expect(redone.entry.after).toBe(c)
    expect(redone.history.done).toHaveLength(2)
    expect(redone.history.undone).toHaveLength(0)

    expect(redo(redone.history)).toBeNull()

    const first = undo(undo(redone.history)!.history)!

    expect(first.entry.before).toBe(a)
    expect(undo(first.history)).toBeNull()
  })

  it('empties the redo list when a new entry is recorded', () => {
    const a = snap(null)
    const b = snap({ name: 'b' })
    const c = snap({ name: 'c' })
    const undone = undo(record(base, entry('add', a, b)))!.history

    expect(undone.undone).toHaveLength(1)

    // Fails without: `undone: []` in record().
    expect(record(undone, entry('add', a, c)).undone).toEqual([])
  })
})

describe('changes', () => {
  it('records nothing when the same copy and equal places are given, however they are spelled', () => {
    const copy = { name: 'x' }
    const before = snap(copy, { a: { x: 1, y: 2 }, b: { x: 3, y: 4 } }, { g: { x: 5, y: 6 } })
    const after = snap(copy, { b: { x: 3, y: 4 }, a: { x: 1, y: 2 } }, { g: { x: 5, y: 6 } })

    // Fails without: `changes()` (its test of places by value).
    expect(changes(before, after)).toBe(false)
    expect(record(base, entry('move', before, after))).toBe(base)
  })

  it('records nothing for a choice alone', () => {
    const copy = { name: 'x' }

    // Fails without: `changes()` (a choice counts as a change).
    expect(record(base, entry('add', snap(copy, {}, {}, ['a']), snap(copy, {}, {}, ['b']))).done).toEqual([])
  })

  it('records another copy object with the same content', () => {
    // Fails without: the identity test of the copy in `changes()`.
    expect(record(base, entry('add', snap({ name: 'x' }), snap({ name: 'x' }))).done).toHaveLength(1)
  })

  it('sees a place moved, and a place gone that was not', () => {
    const copy = { name: 'x' }

    expect(changes(snap(copy, { a: { x: 1, y: 2 } }), snap(copy, { a: { x: 1, y: 3 } }))).toBe(true)
    expect(changes(snap(copy, { a: { x: 1, y: 2 } }), snap(copy, { a: { x: 1, y: 2 } }, { b: { x: 0, y: 0 } }))).toBe(true)
    expect(changes(snap(copy, { a: { x: 1, y: 2 } }), snap(copy, {}))).toBe(true)
  })

  it('compares places by ids and values in any order', () => {
    expect(samePlaces({ a: { x: 1, y: 2 }, b: { x: 3, y: 4 } }, { b: { x: 3, y: 4 }, a: { x: 1, y: 2 } })).toBe(true)
    expect(samePlaces({ a: { x: 1, y: 2 } }, { a: { x: 1, y: 2 }, b: { x: 3, y: 4 } })).toBe(false)
    expect(samePlaces({ a: { x: 1, y: 2 } }, { b: { x: 1, y: 2 } })).toBe(false)
    expect(samePlaces({ toString: { x: 1, y: 2 } }, { other: { x: 1, y: 2 } })).toBe(false)
    expect(samePlaces({ a: { x: 1, y: 2 } }, { a: { x: 1, y: 9 } })).toBe(false)
    expect(samePlaces({ a: { x: 1, y: 2 } }, { a: { x: 9, y: 2 } })).toBe(false)
  })
})

describe('redo with several entries waiting', () => {
  it('gives the newest undone back first, and a new record empties what waits', () => {
    const [s0, s1, s2, s3] = [snap(null), snap({ name: 's1' }), snap({ name: 's2' }), snap({ name: 's3' })]
    let history = record(base, entry('add', s0, s1))

    history = record(history, entry('rename', s1, s2))
    history = record(history, entry('add', s2, s3))

    const first = undo(history)!
    const second = undo(first.history)!
    const third = undo(second.history)!

    expect([first.entry.after, second.entry.after, third.entry.after]).toEqual([s3, s2, s1])
    expect(third.history.undone).toHaveLength(3)

    const back1 = redo(third.history)!
    const back2 = redo(back1.history)!

    // Fails without: redo taking the last of `undone` (first in, first out would give s3 first).
    expect(back1.entry.after).toBe(s1)
    expect(back2.entry.after).toBe(s2)
    expect(back2.history.done.map((one) => one.after)).toEqual([s1, s2])
    expect(back2.history.undone.map((one) => one.after)).toEqual([s3])

    const added = record(back2.history, entry('add', s2, snap({ name: 's9' })))

    expect(added.undone).toEqual([])
    expect(added.done).toHaveLength(3)
  })
})

describe('the bound, once passed', () => {
  it('says dropped until the history is reset, after an undo and another record too', () => {
    let history: History<Copy> = base

    for (let i = 0; i < BOUND + 1; i++) {
      history = record(history, entry('add', snap({ name: `n${i}` }), snap({ name: `n${i + 1}` })))
    }

    history = undo(history)!.history

    expect(history.dropped).toBe(true)

    history = record(history, entry('add', snap({ name: 'x' }), snap({ name: 'y' })))

    // Fails without: `history.dropped ||` in record() (a later record would say false).
    expect(history.dropped).toBe(true)
    expect(history.done).toHaveLength(100)
  })
})

describe('the bound', () => {
  it('keeps a hundred entries, drops the first, and says so', () => {
    let history: History<Copy> = base

    for (let i = 0; i < BOUND + 1; i++) {
      history = record(history, entry('add', snap({ name: `n${i}` }), snap({ name: `n${i + 1}` })))
    }

    // Fails without: the cut at BOUND in record().
    expect(history.done).toHaveLength(100)
    expect(history.done[0]!.before.copy).toEqual({ name: 'n1' })
    expect(history.dropped).toBe(true)
  })

  it('does not say dropped at exactly the bound', () => {
    let history: History<Copy> = base

    for (let i = 0; i < BOUND; i++) {
      history = record(history, entry('add', snap({ name: `n${i}` }), snap({ name: `n${i + 1}` })))
    }

    expect(history.done).toHaveLength(100)
    expect(history.dropped).toBe(false)
  })
})

describe('settings joined while typed', () => {
  const typed = (n: number, node = 'answer', keys: string[] = ['instructions']) => entry('settings', snap({ name: `s${n}` }), snap({ name: `s${n + 1}` }), { node, keys })

  it('joins three entries of one node and keys into one that keeps the first before and the last after', () => {
    let history = record(base, typed(0))

    history = record(history, typed(1))
    history = record(history, typed(2))

    // Fails without: the join in record() (the three entries stay three).
    expect(history.done).toHaveLength(1)
    expect(history.done[0]!.before.copy).toEqual({ name: 's0' })
    expect(history.done[0]!.after.copy).toEqual({ name: 's3' })
    expect(history.done[0]!.sealed).toBe(false)
  })

  it('takes the keys as sets', () => {
    let history = record(base, entry('settings', snap({ name: 'a' }), snap({ name: 'b' }), { node: 'answer', keys: ['a', 'b'] }))

    history = record(history, entry('settings', snap({ name: 'b' }), snap({ name: 'c' }), { node: 'answer', keys: ['b', 'a'] }))

    // Fails without: the comparison of keys as sets in the join.
    expect(history.done).toHaveLength(1)
  })

  it('does not join other keys', () => {
    let history = record(base, typed(0))

    history = record(history, typed(1, 'answer', ['prompt']))

    // Fails without: the keys condition of the join.
    expect(history.done).toHaveLength(2)
  })

  it('does not join another node', () => {
    let history = record(base, typed(0))

    history = record(history, typed(1, 'decide'))

    // Fails without: the node condition of the join.
    expect(history.done).toHaveLength(2)
  })

  it('does not join after seal', () => {
    let history = seal(record(base, typed(0)))

    expect(history.done[0]!.sealed).toBe(true)

    history = record(history, typed(1))

    // Fails without: the sealed condition of the join.
    expect(history.done).toHaveLength(2)
  })

  it('does not join across another kind of edit', () => {
    let history = record(base, typed(0))

    history = record(history, entry('rename', snap({ name: 's1' }), snap({ name: 'r' })))
    history = record(history, entry('settings', snap({ name: 'r' }), snap({ name: 's9' }), { node: 'answer', keys: ['instructions'] }))

    // Fails without: the seal on push (the settings entry on top of the rename would join the unsealed one under it).
    expect(history.done).toHaveLength(3)
    expect(history.done[1]!.sealed).toBe(true)
  })

  it('does not join to an unsealed top that is not a settings entry', () => {
    const joins = { node: 'answer', keys: ['instructions'] }
    let history = record(base, entry('rename', snap({ name: 'a' }), snap({ name: 'b' }), joins))

    history = record(history, entry('settings', snap({ name: 'b' }), snap({ name: 'c' }), joins))

    // Fails without: the kind condition of the join.
    expect(history.done).toHaveLength(2)
  })

  it('does not join an entry of another kind that carries the same joins to an unsealed settings top', () => {
    const joins = { node: 'answer', keys: ['instructions'] }
    let history = record(base, entry('settings', snap({ name: 'a' }), snap({ name: 'b' }), joins))

    history = record(history, entry('rename', snap({ name: 'b' }), snap({ name: 'c' }), joins))

    // Fails without: the kind condition of the entry (`entry.kind === 'settings'`).
    expect(history.done).toHaveLength(2)
  })

  it('does not join a settings entry to an unsealed settings top with no joins, nor one with no joins to a top that has them', () => {
    const joins = { node: 'answer', keys: ['instructions'] }
    let history = record(base, entry('settings', snap({ name: 'a' }), snap({ name: 'b' }), null))

    history = record(history, entry('settings', snap({ name: 'b' }), snap({ name: 'c' }), joins))

    // Fails without: `top.joins !== null` (the join would read the node of null).
    expect(history.done).toHaveLength(2)

    history = record(base, entry('settings', snap({ name: 'a' }), snap({ name: 'b' }), joins))
    history = record(history, entry('settings', snap({ name: 'b' }), snap({ name: 'c' }), null))

    // Fails without: `entry.joins !== null`.
    expect(history.done).toHaveLength(2)
  })

  it('drops the entry when typed back to its first before', () => {
    const first = { name: 's0' }
    let history = record(base, entry('settings', snap(first), snap({ name: 's1' }), { node: 'answer', keys: ['instructions'] }))

    history = record(history, entry('settings', snap({ name: 's1' }), snap(first), { node: 'answer', keys: ['instructions'] }))

    // Fails without: the drop of a joined entry whose after no longer changes from its before.
    expect(history.done).toEqual([])
  })

  it('drops a joined entry whose after is another copy with the content of its before, when the caller says so', () => {
    const joins = { node: 'answer', keys: ['instructions'] }
    const sameContent = (a: Copy | null, b: Copy | null): boolean => a === b || a?.name.slice(0, 1) === b?.name.slice(0, 1)
    let history = record(base, entry('settings', snap({ name: 'x-1' }), snap({ name: 'x-2' }), joins), sameContent)

    history = record(history, entry('settings', snap({ name: 'x-2' }), snap({ name: 'x-3' }), joins), sameContent)

    // Fails without: the caller's comparison in the drop of a joined entry (the copies are two objects).
    expect(history.done).toEqual([])
  })

  it('keeps a joined entry that the caller says is another content', () => {
    const joins = { node: 'answer', keys: ['instructions'] }
    const different = (a: Copy | null, b: Copy | null): boolean => a === b
    let history = record(base, entry('settings', snap({ name: 'x-1' }), snap({ name: 'x-2' }), joins), different)

    history = record(history, entry('settings', snap({ name: 'x-2' }), snap({ name: 'x-3' }), joins), different)

    expect(history.done).toHaveLength(1)
  })

  it('seals the top when another entry is pushed', () => {
    let history = record(base, typed(0))

    history = record(history, entry('add', snap({ name: 'x' }), snap({ name: 'y' })))

    expect(history.done[0]!.sealed).toBe(true)
    expect(history.done[1]!.sealed).toBe(false)
  })

  it('seals what undo hands back', () => {
    const undone = undo(record(base, typed(0)))!

    expect(undone.entry.sealed).toBe(true)
    expect(undone.history.undone[0]!.sealed).toBe(true)
  })

  it('seals an empty history to itself', () => {
    expect(seal(base)).toBe(base)
  })
})

describe('keysChanged', () => {
  it('looks at its own keys only, not at what an object inherits', () => {
    // Fails without: Object.hasOwn in keysChanged() (`in` finds the inherited toString of {}).
    expect(keysChanged({ toString: Object.prototype.toString }, {})).toEqual(['toString'])
    expect(keysChanged({}, { toString: Object.prototype.toString })).toEqual(['toString'])
  })

  it('names the keys added, taken out and changed, sorted', () => {
    // Fails without: any of the three branches of keysChanged().
    expect(keysChanged({ z: 1, b: 2, c: 3 }, { c: 4, b: 2, a: 5 })).toEqual(['a', 'c', 'z'])
  })

  it('counts a key that is there as undefined against one that is not there', () => {
    // Fails without: the `in` tests of keysChanged().
    expect(keysChanged({}, { a: undefined })).toEqual(['a'])
    expect(keysChanged({ a: undefined }, {})).toEqual(['a'])
  })

  it('says nothing for an empty list against an empty object, or the same keys in another order', () => {
    expect(keysChanged({ a: [] }, { a: {} })).toEqual([])
    expect(keysChanged({ a: 1, b: { c: 2 } }, { b: { c: 2 }, a: 1 })).toEqual([])
  })
})
