import { effectScope, ref, shallowRef } from 'vue'
import { afterEach, describe, expect, it, vi } from 'vitest'
import type { GraphNode } from '../types'
import { useCanvasEdits } from './canvasEdits'
import type { Graph } from './edit'
import type { Pasted } from './paste'
import { shown } from './place'
import type { Positions } from './shape'

function node(id: string, type: string, ports: string[], config: Record<string, unknown> = {}): GraphNode {
  return { id, type, known: true, trigger: type === 'start' ? true : false, calls_model: false, ports, config }
}

/** Five nodes: a trigger `start`, `answer` that `route` and `answered` read, `route` with two ports, `answered`, `declined`. */
const stored = (): Graph => ({
  nodes: [
    node('start', 'start', ['out']),
    node('answer', 'agent', ['out'], { instructions: 'x', model: 'm' }),
    node('route', 'route', ['yes', 'no']),
    node('answered', 'agent', ['out']),
    node('declined', 'agent', ['out']),
  ],
  edges: [
    { from: 'start', port: 'out', to: 'answer' },
    { from: 'answer', port: 'out', to: 'route' },
    { from: 'route', port: 'yes', to: 'answered' },
    { from: 'route', port: 'no', to: 'declined' },
  ],
})

const places = (): Positions => ({
  start: { x: 0, y: 0 },
  answer: { x: 300, y: 0 },
  route: { x: 600, y: 0 },
  answered: { x: 900, y: -100 },
  declined: { x: 900, y: 100 },
})

const scopes: ReturnType<typeof effectScope>[] = []

afterEach(() => {
  scopes.splice(0).forEach((scope) => scope.stop())
})

function setUp(may: { edit?: boolean; arrange?: boolean; mac?: boolean } = {}) {
  const scope = effectScope()
  const read = shallowRef<Graph | null>(stored())
  const mayEdit = ref(may.edit ?? true)
  const mayArrange = ref(may.arrange ?? true)
  const layout = { save: vi.fn<(positions: Positions) => void>() }
  const edits = scope.run(() => useCanvasEdits({ stored: () => read.value, mayEdit: () => mayEdit.value, mayArrange: () => mayArrange.value, layout, mac: may.mac ?? false, formOf: () => [] }))!

  scopes.push(scope)
  edits.arrive(places(), 'start')

  return { scope, read, mayEdit, mayArrange, layout, edits }
}

type Edits = ReturnType<typeof setUp>['edits']

/** Everything an undo must bring back: the copy's graph, the places, `gone` and the choice. */
const state = (edits: Edits): string => JSON.stringify({ graph: edits.graph.value, positions: edits.positions.value, gone: edits.gone.value, chosen: edits.chosen.value })

/** The places of the stored cards with `id` moved. */
const moveOf = (edits: Edits, id: string, x: number): Positions => ({ ...edits.positions.value, [id]: { x, y: 5 } })

describe('useCanvasEdits, each command and its undo and redo', () => {
  it('adds a node placed where it is told and chosen, and undoes and redoes it', () => {
    const { read, edits } = setUp()

    edits.choose(['route'])

    expect(edits.add('agent', { x: 12, y: 34 })).toBe('agent')
    expect(edits.graph.value!.nodes.map((one) => one.id)).toContain('agent')
    expect(edits.positions.value.agent).toEqual({ x: 12, y: 34 })
    expect(edits.chosen.value).toEqual(['agent'])

    edits.undo()

    // Fails without: restore of the copy (undo), of the places and of the choice.
    expect(edits.graph.value).toBe(read.value)
    expect(edits.positions.value).toEqual(places())
    expect(edits.chosen.value).toEqual(['route'])
    expect(edits.said.value).toBe('Undone: add node agent.')

    edits.redo()

    expect(edits.graph.value!.nodes.map((one) => one.id)).toContain('agent')
    expect(edits.positions.value.agent).toEqual({ x: 12, y: 34 })
    expect(edits.chosen.value).toEqual(['agent'])
    expect(edits.said.value).toBe('Redone: add node agent.')
  })

  it('adds a node with the starting settings it is given, and redone it has them again', () => {
    const { edits } = setUp()

    // Fails without: `config` passed on to the copy's add() by add().
    edits.add('agent', { x: 12, y: 34 }, { model: 'm' })
    const added = () => edits.graph.value!.nodes.find((one) => one.id === 'agent')

    expect(added()!.config).toEqual({ model: 'm' })

    edits.undo()

    expect(added()).toBeUndefined()

    edits.redo()

    expect(added()!.config).toEqual({ model: 'm' })
  })

  it('deletes a node and keeps its place by its stored id, chooses nothing, and undoes and redoes it', () => {
    const { read, edits } = setUp()

    edits.choose(['answered'])

    expect(edits.remove(['answered'], [])).toBe(true)
    expect(edits.graph.value!.nodes.map((one) => one.id)).not.toContain('answered')
    expect(edits.graph.value!.edges).toHaveLength(3)
    expect(edits.positions.value.answered).toBeUndefined()
    expect(edits.gone.value).toEqual({ answered: { x: 900, y: -100 } })
    expect(edits.chosen.value).toEqual([])

    edits.undo()

    // Fails without: restore of `gone` and of the choice.
    expect(edits.graph.value).toBe(read.value)
    expect(edits.graph.value!.edges).toHaveLength(4)
    expect(edits.gone.value).toEqual({})
    expect(edits.positions.value).toEqual(places())
    expect(edits.chosen.value).toEqual(['answered'])
    expect(edits.said.value).toBe('Undone: delete node answered.')

    edits.redo()

    expect(edits.gone.value).toEqual({ answered: { x: 900, y: -100 } })
    expect(edits.chosen.value).toEqual([])
    expect(edits.said.value).toBe('Redone: delete node answered.')
  })

  it('holds no choice of a node deleted, so a node renamed to its id is not chosen', () => {
    const { edits } = setUp()

    edits.choose(['declined'])
    edits.remove(['declined'], [])
    edits.rename('answered', 'declined')

    // Fails without: the choice emptied by remove().
    expect(edits.chosen.value).toEqual([])
  })

  it('drops the place of a deleted added node and keeps nothing of it in gone', () => {
    const { edits } = setUp()
    const id = edits.add('agent', { x: 1, y: 2 })

    edits.remove([id], [])

    expect(edits.gone.value).toEqual({})
    expect(edits.positions.value[id]).toBeUndefined()
  })

  it('renames a node with its place and its choice, and undoes and redoes it', () => {
    const { read, edits } = setUp()

    edits.choose(['answer'])

    expect(edits.rename('answer', 'writer')).toBeNull()
    expect(edits.positions.value.writer).toEqual({ x: 300, y: 0 })
    expect(edits.positions.value.answer).toBeUndefined()
    expect(edits.chosen.value).toEqual(['writer'])
    expect(edits.origin('writer')).toBe('answer')

    edits.undo()

    // Fails without: restore of the places and of the choice.
    expect(edits.graph.value).toBe(read.value)
    expect(edits.origin('answer')).toBe('answer')
    expect(edits.positions.value.answer).toEqual({ x: 300, y: 0 })
    expect(edits.positions.value.writer).toBeUndefined()
    expect(edits.chosen.value).toEqual(['answer'])
    expect(edits.said.value).toBe('Undone: rename answer to writer.')

    edits.redo()

    expect(edits.origin('writer')).toBe('answer')
    expect(edits.chosen.value).toEqual(['writer'])
    expect(edits.said.value).toBe('Redone: rename answer to writer.')
  })

  it('rewrites the readers with the node as one edit, holds their count, and one Undo takes back every reading', () => {
    // Fails without: the count of the last rename held by rename().
    const { read, edits } = setUp()
    read.value = { ...stored(), nodes: stored().nodes.map((one) => (one.id === 'answered' ? { ...one, config: { text: '{{ nodes.answer.text }}' } } : one)) }

    expect(edits.rename('answer', 'writer')).toBeNull()
    expect(edits.renameChanged()).toBe(1)
    expect(edits.graph.value!.nodes.find((one) => one.id === 'answered')!.config).toEqual({ text: '{{ nodes.writer.text }}' })

    edits.undo()

    expect(edits.graph.value).toBe(read.value)
  })

  // Fails without: the words given to rename() put on the status line with the count, in the place of the choice's sentence.
  it('says on the status line what the words given make of the count of settings the rename rewrote', () => {
    const { read, edits } = setUp()
    read.value = { ...stored(), nodes: stored().nodes.map((one) => (one.id === 'answered' ? { ...one, config: { text: '{{ nodes.answer.text }}' } } : one)) }

    expect(edits.rename('answer', 'writer', (changed) => `Renamed, ${changed} read it.`)).toBeNull()
    expect(edits.said.value).toBe('Renamed, 1 read it.')
  })

  // Fails without: restate() putting its words only where the line still says the earlier ones, with no saying counted.
  it('restates the line only where it still says what it said', () => {
    const { edits } = setUp()
    edits.rename('answer', 'writer', () => 'Renamed from answer.')
    const times = edits.saidTimes.value

    edits.restate('Renamed from answer.', 'Renamed from answer. 1 case names answer; it is not changed.')

    expect(edits.said.value).toBe('Renamed from answer. 1 case names answer; it is not changed.')
    expect(edits.saidTimes.value).toBe(times)

    edits.choose(['route'])
    const chose = edits.said.value
    edits.restate('Renamed from answer. 1 case names answer; it is not changed.', 'Renamed from answer.')

    expect(edits.said.value).toBe(chose)
  })

  it('answers the sentence of a refused id and changes nothing', () => {
    const { read, edits } = setUp()

    expect(edits.rename('answer', 'route')).toEqual(expect.any(String))
    expect(edits.graph.value).toBe(read.value)
    expect(edits.canUndo.value).toBe(false)
  })

  it.each([
    ['connect', (edits: Edits) => edits.connect('route', 'yes', 'declined'), 'connect yes to declined'],
    ['disconnect', (edits: Edits) => edits.disconnect('answer', 'out'), 'disconnect out'],
    ['setConfig', (edits: Edits) => edits.setConfig('answer', { instructions: 'y', model: 'm' }), 'change the settings of answer'],
    ['moved', (edits: Edits) => edits.moved(moveOf(edits, 'answer', 350)), 'move answer'],
    ['tidy', (edits: Edits) => edits.tidy({ start: { x: 1, y: 1 }, answer: { x: 2, y: 2 }, route: { x: 3, y: 3 }, answered: { x: 4, y: 4 }, declined: { x: 5, y: 5 } }), 'tidy up'],
  ])('%s: undone puts everything back and redone does it again', (_name, run, words) => {
    const { read, edits } = setUp()
    const first = state(edits)

    run(edits)

    const second = state(edits)

    expect(second).not.toBe(first)

    edits.undo()

    // Fails without: restore of the copy (connect, disconnect, setConfig) and of the places (moved, tidy).
    expect(state(edits)).toBe(first)
    expect(edits.graph.value).toBe(read.value)
    expect(edits.said.value).toBe(`Undone: ${words}.`)

    edits.redo()

    expect(state(edits)).toBe(second)
    expect(edits.said.value).toBe(`Redone: ${words}.`)
  })

  it('says there is nothing to undo or to redo', () => {
    const { edits } = setUp()

    expect(edits.undo()).toBeNull()
    expect(edits.said.value).toBe('Nothing to undo.')
    expect(edits.redo()).toBeNull()
    expect(edits.said.value).toBe('Nothing to redo.')
  })

  it('counts every sentence said, so that the same words said again are told again', () => {
    // Fails without: `times.value++` in tell().
    const { edits } = setUp()

    edits.say('route copied.')

    const first = edits.saidTimes.value

    edits.say('route copied.')

    expect(edits.said.value).toBe('route copied.')
    expect(edits.saidTimes.value).toBe(first + 1)
  })

  it('counts no saying when a setting, a move or a tidy only puts the choice back', () => {
    const { edits } = setUp()

    edits.choose(['answer'])

    const choice = edits.said.value
    const first = edits.saidTimes.value

    // Fails without: `settle(choiceWords(chosen.value))` in setConfig().
    edits.setConfig('answer', { instructions: 'y', model: 'm' })
    edits.setConfig('answer', { instructions: 'yz', model: 'm' })

    expect(edits.said.value).toBe(choice)
    expect(edits.saidTimes.value).toBe(first)

    edits.moved(moveOf(edits, 'answer', 350))

    expect(edits.said.value).toBe(choice)
    expect(edits.saidTimes.value).toBe(first)

    edits.tidy({ start: { x: 1, y: 1 }, answer: { x: 2, y: 2 }, route: { x: 3, y: 3 }, answered: { x: 4, y: 4 }, declined: { x: 5, y: 5 } })

    expect(edits.said.value).toBe(choice)
    expect(edits.saidTimes.value).toBe(first)
  })

  it('after every edit is undone the copy is the stored graph itself', () => {
    const { read, edits } = setUp()

    edits.setConfig('answer', { instructions: 'y', model: 'm' })
    edits.rename('answer', 'writer')
    edits.connect('route', 'yes', 'declined')
    edits.disconnect('start', 'out')
    edits.add('agent', { x: 7, y: 7 })
    edits.remove(['answered'], [])
    edits.moved(moveOf(edits, 'writer', 410))
    edits.tidy({ start: { x: 1, y: 1 }, writer: { x: 2, y: 2 }, route: { x: 3, y: 3 }, declined: { x: 5, y: 5 }, agent: { x: 6, y: 6 } })

    let undone = 0

    while (edits.undo() !== null) {
      undone++
    }

    // Fails without: the first entry's `before` taken by `snapshot()` (null) and put back by `restore(null)`.
    expect(undone).toBe(8)
    expect(edits.graph.value).toBe(read.value)
    expect(edits.isEdited.value).toBe(false)
    expect(edits.positions.value).toEqual(places())
    expect(edits.gone.value).toEqual({})
  })
})

describe('useCanvasEdits, Duplicate and Disconnect all', () => {
  it('duplicates a node as one entry, places and chooses the copy, and undoes and redoes it with no layout', () => {
    const { read, layout, edits } = setUp()

    edits.choose(['answer'])

    // Fails without: the whole of duplicate().
    expect(edits.duplicate(['answer'], { x: 40, y: 50 })).toEqual(['answer-2'])
    expect(edits.graph.value!.nodes.map((one) => one.id)).toEqual(['start', 'answer', 'route', 'answered', 'declined', 'answer-2'])
    expect(edits.graph.value!.nodes[5]).toMatchObject({ type: 'agent', config: { instructions: 'x', model: 'm' }, ports: ['out'] })
    expect(edits.graph.value!.edges).toHaveLength(4)
    expect(edits.positions.value['answer-2']).toEqual({ x: 40, y: 50 })
    expect(edits.chosen.value).toEqual(['answer-2'])
    expect(edits.said.value).toBe('Duplicated answer as answer-2.')
    expect(edits.canUndo.value).toBe(true)
    expect(edits.undoTip.value.what).toBe('Undo: duplicate answer')
    expect(layout.save).not.toHaveBeenCalled()

    const done = state(edits)

    edits.undo()

    // Fails without: the snapshot of the copy, the places and the choice around duplicate().
    expect(edits.graph.value).toBe(read.value)
    expect(edits.positions.value).toEqual(places())
    expect(edits.positions.value['answer-2']).toBeUndefined()
    expect(edits.chosen.value).toEqual(['answer'])
    expect(edits.said.value).toBe('Undone: duplicate answer.')
    expect(layout.save).not.toHaveBeenCalled()

    edits.redo()

    expect(state(edits)).toBe(done)
    expect(edits.chosen.value).toEqual(['answer-2'])
    expect(layout.save).not.toHaveBeenCalled()
  })

  it('copies the connections a node has to itself', () => {
    const { read, edits } = setUp()

    read.value = { nodes: stored().nodes, edges: [...stored().edges, { from: 'route', port: 'no', to: 'route' }] }
    edits.arrive(places(), 'start')

    // Fails without: the edges handed to `insert` by duplicate().
    expect(edits.duplicate(['route'], { x: 1, y: 1 })).toEqual(['route-2'])
    expect(edits.graph.value!.edges.filter((edge) => edge.from === 'route-2' || edge.to === 'route-2')).toEqual([{ from: 'route-2', port: 'no', to: 'route-2' }])
  })

  it('refuses a trigger, a node that is gone and one who may not edit, recording nothing', () => {
    const { read, mayEdit, edits } = setUp()

    // Fails without: the trigger check of duplicate() (the sentence is said, nothing recorded).
    expect(edits.duplicate(['start'], { x: 1, y: 1 })).toBeNull()
    expect(edits.said.value).toBe('start was not duplicated: a graph has one trigger.')
    expect(edits.canUndo.value).toBe(false)
    expect(edits.graph.value).toBe(read.value)

    expect(edits.duplicate(['nobody'], { x: 1, y: 1 })).toBeNull()
    expect(edits.canUndo.value).toBe(false)

    mayEdit.value = false

    // Fails without: the guard `mayEdit` of duplicate().
    expect(edits.duplicate(['answer'], { x: 1, y: 1 })).toBeNull()
    expect(edits.canUndo.value).toBe(false)
    expect(edits.graph.value).toBe(read.value)
  })

  it('takes every connection of a node away, says how many, and undoes it with the three back in order', () => {
    const { read, edits } = setUp()

    // Fails without: the whole of disconnectAll().
    expect(edits.disconnectAll(['route'])).toBe(3)
    expect(edits.graph.value!.edges).toEqual([{ from: 'start', port: 'out', to: 'answer' }])
    expect(edits.said.value).toBe('Disconnected route: 3 connections.')
    expect(edits.undoTip.value.what).toBe('Undo: disconnect all of route')
    expect(edits.graph.value!.nodes).toHaveLength(5)

    edits.undo()

    // Fails without: the snapshot of the copy around disconnectAll().
    expect(edits.graph.value).toBe(read.value)
    expect(edits.graph.value!.edges.map((edge) => `${edge.from}.${edge.port}>${edge.to}`)).toEqual(['start.out>answer', 'answer.out>route', 'route.yes>answered', 'route.no>declined'])

    edits.redo()

    expect(edits.graph.value!.edges).toHaveLength(1)
  })

  it('says a node has no connections and records nothing when there are none', () => {
    const { edits } = setUp()

    edits.add('agent', { x: 1, y: 1 })

    // Fails without: the early return of disconnectAll() for no connection.
    expect(edits.disconnectAll(['agent'])).toBe(0)
    expect(edits.said.value).toBe('agent has no connections.')
    expect(edits.undoTip.value.what).toBe('Undo: add node agent')
  })

  it('does nothing for one who may not edit', () => {
    const { read, mayEdit, edits } = setUp()

    mayEdit.value = false

    // Fails without: the guard `mayEdit` of disconnectAll().
    expect(edits.disconnectAll(['route'])).toBe(0)
    expect(edits.graph.value).toBe(read.value)
    expect(edits.canUndo.value).toBe(false)
  })
})

describe('useCanvasEdits, several chosen', () => {
  const group = ['answer', 'route', 'declined']

  it('deletes three as one entry, keeps each stored place in gone, chooses nothing, and undoes it whole', () => {
    const { read, layout, edits } = setUp()

    edits.choose(group)

    const before = state(edits)

    // Fails without: the whole of remove() for several ids, and its one entry.
    expect(edits.remove(group, ['answered'])).toBe(true)
    expect(edits.graph.value!.nodes.map((one) => one.id)).toEqual(['start', 'answered'])
    expect(edits.graph.value!.edges).toEqual([])
    expect(edits.gone.value).toEqual({ answer: { x: 300, y: 0 }, route: { x: 600, y: 0 }, declined: { x: 900, y: 100 } })
    expect(edits.positions.value).toEqual({ start: { x: 0, y: 0 }, answered: { x: 900, y: -100 } })
    expect(edits.chosen.value).toEqual([])
    expect(edits.said.value).toBe('Deleted 3 nodes and their 4 connections. The node answered reads them. Ctrl+Z brings them back.')
    expect(edits.undoTip.value).toEqual({ what: 'Undo: delete 3 nodes', reach: '1 edit can be undone, back to the last save.' })
    expect(layout.save).not.toHaveBeenCalled()

    edits.undo()

    // Fails without: the snapshot of the copy, the places, `gone` and the choice around remove().
    expect(edits.graph.value).toBe(read.value)
    expect(state(edits)).toBe(before)
    expect(edits.canUndo.value).toBe(false)
    expect(edits.said.value).toBe('Undone: delete 3 nodes.')

    edits.redo()

    expect(edits.gone.value).toEqual({ answer: { x: 300, y: 0 }, route: { x: 600, y: 0 }, declined: { x: 900, y: 100 } })
    expect(edits.chosen.value).toEqual([])
  })

  it('says one id as slice 2 does, and a delete with no connection and no reader as plain', () => {
    const { edits } = setUp()

    edits.add('agent', { x: 1, y: 1 })
    edits.add('agent', { x: 2, y: 2 })

    // Fails without: `deletedManyWords` for several and `deletedWords` for one.
    expect(edits.remove(['agent-2'], [])).toBe(true)
    expect(edits.said.value).toBe('Deleted agent-2. Nothing chosen.')
    expect(edits.remove(['agent', 'nobody'], [])).toBe(true)
    expect(edits.said.value).toBe('Deleted agent. Nothing chosen.')

    edits.add('agent', { x: 3, y: 3 })
    edits.add('agent', { x: 4, y: 4 })

    expect(edits.remove(['agent', 'agent-2'], [])).toBe(true)
    expect(edits.said.value).toBe('Deleted 2 nodes. Nothing chosen.')
    expect(edits.undoTip.value.what).toBe('Undo: delete 2 nodes')
  })

  it('deletes stored and added nodes together: the stored places are kept, the added one is dropped', () => {
    const { edits } = setUp()
    const added = edits.add('agent', { x: 5, y: 6 })

    // Fails without: the per-node branch for an added node (no origin) in remove().
    expect(edits.remove(['answer', added], [])).toBe(true)
    expect(edits.gone.value).toEqual({ answer: { x: 300, y: 0 } })
    expect(edits.positions.value[added]).toBeUndefined()
    expect(edits.positions.value.answer).toBeUndefined()
  })

  it('refuses a delete of ids the graph lacks', () => {
    const { read, edits } = setUp()

    // Fails without: the `no id of the graph` guard of remove().
    expect(edits.remove(['nobody', 'ghost'], [])).toBe(false)
    expect(edits.graph.value).toBe(read.value)
    expect(edits.canUndo.value).toBe(false)
  })

  it('duplicates three as one entry with their shape, the group top-left at the point, and chooses the copies', () => {
    const { read, layout, edits } = setUp()

    edits.choose(group)

    const before = state(edits)

    // Fails without: the whole of duplicate() for several ids.
    expect(edits.duplicate(group, { x: 100, y: 200 })).toEqual(['answer-2', 'route-2', 'declined-2'])
    expect(edits.graph.value!.nodes.map((one) => one.id)).toEqual(['start', 'answer', 'route', 'answered', 'declined', 'answer-2', 'route-2', 'declined-2'])
    // The group's top-left is (300, 0): each copy keeps its offset from it.
    expect(edits.positions.value['answer-2']).toEqual({ x: 100, y: 200 })
    expect(edits.positions.value['route-2']).toEqual({ x: 400, y: 200 })
    expect(edits.positions.value['declined-2']).toEqual({ x: 700, y: 300 })
    expect(edits.graph.value!.edges.slice(4)).toEqual([
      { from: 'answer-2', port: 'out', to: 'route-2' },
      { from: 'route-2', port: 'no', to: 'declined-2' },
    ])
    expect(edits.chosen.value).toEqual(['answer-2', 'route-2', 'declined-2'])
    expect(edits.said.value).toBe('Duplicated 3 nodes as answer-2, route-2 and declined-2.')
    expect(edits.undoTip.value.what).toBe('Undo: duplicate 3 nodes')
    expect(layout.save).not.toHaveBeenCalled()

    const done = state(edits)

    edits.undo()

    // Fails without: the snapshot of the copy, the places and the choice around duplicate().
    expect(edits.graph.value).toBe(read.value)
    expect(state(edits)).toBe(before)

    edits.redo()

    expect(state(edits)).toBe(done)
  })

  it('copies in the order of the group, not of the graph', () => {
    const { edits } = setUp()

    // Fails without: the walk over `ids` in duplicate().
    expect(edits.duplicate(['route', 'answer'], { x: 0, y: 0 })).toEqual(['route-2', 'answer-2'])
    expect(edits.chosen.value).toEqual(['route-2', 'answer-2'])
  })

  it('puts a copy whose original has no place at the point', () => {
    const { edits } = setUp()

    edits.place({ start: { x: 0, y: 0 }, answer: { x: 300, y: 0 } })

    // Fails without: the fallback to `at` of a copy whose original has no place.
    expect(edits.duplicate(['answer', 'route'], { x: 10, y: 20 })).toEqual(['answer-2', 'route-2'])
    expect(edits.positions.value['answer-2']).toEqual({ x: 10, y: 20 })
    expect(edits.positions.value['route-2']).toEqual({ x: 10, y: 20 })
  })

  it('leaves a trigger out and says so, copying the rest', () => {
    const { edits } = setUp()

    // Fails without: the `triggers` handed to duplicatedWords() and the trigger left out of the copies.
    expect(edits.duplicate(['start', 'answer', 'route'], { x: 0, y: 0 })).toEqual(['answer-2', 'route-2'])
    expect(edits.said.value).toBe('Duplicated 2 nodes as answer-2 and route-2. start was not duplicated: a graph has one trigger.')
    expect(edits.undoTip.value.what).toBe('Undo: duplicate 2 nodes')
    expect(edits.graph.value!.edges.some((edge) => edge.from === 'start-2' || edge.to === 'start-2')).toBe(false)
    // The shape is that of the nodes copied: answer is the group's top-left.
    expect(edits.positions.value['answer-2']).toEqual({ x: 0, y: 0 })
    expect(edits.positions.value['route-2']).toEqual({ x: 300, y: 0 })
  })

  it('records nothing for a group of triggers alone, and says why', () => {
    const { read, edits } = setUp()

    // Fails without: the early return for no node to copy.
    expect(edits.duplicate(['start'], { x: 0, y: 0 })).toBeNull()
    expect(edits.said.value).toBe('start was not duplicated: a graph has one trigger.')
    expect(edits.canUndo.value).toBe(false)
    expect(edits.graph.value).toBe(read.value)
  })

  it('takes every connection of three nodes away as one entry, says how many, and undoes it in order', () => {
    const { read, edits } = setUp()

    // Fails without: the whole of disconnectAll() for several ids.
    expect(edits.disconnectAll(['answer', 'route'])).toBe(4)
    expect(edits.graph.value!.edges).toEqual([])
    expect(edits.graph.value!.nodes).toHaveLength(5)
    expect(edits.said.value).toBe('Disconnected 2 nodes: 4 connections.')
    expect(edits.undoTip.value.what).toBe('Undo: disconnect all of 2 nodes')

    edits.undo()

    // Fails without: the snapshot of the copy around disconnectAll().
    expect(edits.graph.value).toBe(read.value)
    expect(edits.canUndo.value).toBe(false)
  })

  it('counts a connection between two chosen nodes once, and one to a node outside as well', () => {
    const { edits } = setUp()

    // Fails without: the count of the edges touching the group (an edge among the group twice).
    expect(edits.disconnectAll(['route', 'declined'])).toBe(3)
    expect(edits.said.value).toBe('Disconnected 2 nodes: 3 connections.')
    expect(edits.graph.value!.edges).toEqual([{ from: 'start', port: 'out', to: 'answer' }])
  })

  it('says the nodes have no connections and records nothing when there are none', () => {
    const { edits } = setUp()

    edits.add('agent', { x: 1, y: 1 })
    edits.add('agent', { x: 2, y: 2 })

    // Fails without: the early return of disconnectAll() for no connection among several.
    expect(edits.disconnectAll(['agent', 'agent-2'])).toBe(0)
    expect(edits.said.value).toBe('The 2 nodes have no connections.')
    expect(edits.undoTip.value.what).toBe('Undo: add node agent-2')
  })

  it('does none of the three for one who may only arrange', () => {
    const { read, mayEdit, edits } = setUp()

    mayEdit.value = false

    // Fails without: the guard `mayEdit` of remove(), duplicate() and disconnectAll() for several.
    expect(edits.remove(group, [])).toBe(false)
    expect(edits.duplicate(group, { x: 1, y: 1 })).toBeNull()
    expect(edits.disconnectAll(group)).toBe(0)
    expect(edits.graph.value).toBe(read.value)
    expect(edits.canUndo.value).toBe(false)
  })
})

describe('useCanvasEdits, refused when the reader may not', () => {
  it('does nothing and records nothing when the reader may not edit', () => {
    const { read, mayEdit, edits } = setUp()

    mayEdit.value = false

    // Fails without: the guard `mayEdit` of each shape command.
    expect(edits.add('agent', { x: 1, y: 1 })).toBe('')
    expect(edits.remove(['answer'], [])).toBe(false)
    expect(edits.rename('answer', 'writer')).toBeNull()
    edits.connect('route', 'yes', 'declined')
    edits.disconnect('answer', 'out')
    edits.setConfig('answer', { instructions: 'y' })

    expect(edits.graph.value).toBe(read.value)
    expect(edits.positions.value).toEqual(places())
    expect(edits.canUndo.value).toBe(false)
  })

  it('does nothing and records nothing when the reader may not arrange', () => {
    const { mayArrange, layout, edits } = setUp()

    mayArrange.value = false

    // Fails without: the guard `mayArrange` of `moved` and of `tidy`.
    edits.moved(moveOf(edits, 'answer', 350))
    edits.tidy({ start: { x: 1, y: 1 } })

    expect(edits.positions.value).toEqual(places())
    expect(edits.canUndo.value).toBe(false)
    expect(layout.save).not.toHaveBeenCalled()
  })

  it('records moves and tidying of one who may arrange and not edit, and counts moves', () => {
    const { mayEdit, edits } = setUp()

    mayEdit.value = false
    edits.moved(moveOf(edits, 'answer', 350))

    expect(edits.canUndo.value).toBe(true)
    expect(edits.undoTip.value.reach).toBe('1 move can be undone.')

    edits.tidy({ ...places(), start: { x: 9, y: 9 } })

    expect(edits.undoTip.value.reach).toBe('2 moves can be undone.')
  })
})

describe('useCanvasEdits, the layout is saved by one rule', () => {
  it.each([
    ['a stored card moved', (edits: Edits) => edits.moved(moveOf(edits, 'answer', 350))],
    ['a tidy', (edits: Edits) => edits.tidy({ ...places(), start: { x: 9, y: 9 } })],
  ])('asks one save after %s, and after its undo and its redo', (_name, run) => {
    const { layout, edits } = setUp()

    run(edits)

    // Fails without: the comparison of `layoutToSave` before and after (a layout is asked when the places differ).
    expect(layout.save).toHaveBeenCalledTimes(1)
    expect(layout.save).toHaveBeenLastCalledWith(edits.toStore())

    const moved = edits.toStore()

    edits.undo()

    expect(layout.save).toHaveBeenCalledTimes(2)
    expect(layout.save).toHaveBeenLastCalledWith(places())
    expect(edits.toStore()).toEqual(places())

    edits.redo()

    expect(layout.save).toHaveBeenCalledTimes(3)
    expect(layout.save).toHaveBeenLastCalledWith(moved)
  })

  it('asks none after the move of an added card, nor after its undo and redo', () => {
    const { layout, edits } = setUp()
    const id = edits.add('agent', { x: 1, y: 1 })

    edits.moved(moveOf(edits, id, 500))
    edits.undo()
    edits.redo()

    // Fails without: `layoutToSave` dropping the node the stored version lacks.
    expect(layout.save).not.toHaveBeenCalled()
  })

  // A pin: the rule for one card holds for a group.
  it('asks one save naming stored ids alone for a group of an added and a stored card moved, as one entry', () => {
    const { layout, edits } = setUp()
    const id = edits.add('agent', { x: 1, y: 1 })

    edits.choose([id, 'answer'])
    edits.moved({ ...edits.positions.value, [id]: { x: 41, y: 41 }, answer: { x: 340, y: 40 } })

    expect(edits.undoTip.value).toEqual({ what: 'Undo: move 2 nodes', reach: '2 edits can be undone, back to the last save.' })
    // Fails without (tried): `layoutToSave` dropping the node the stored version lacks (the add itself would ask a save).
    expect(layout.save).toHaveBeenCalledTimes(1)

    const saved = layout.save.mock.calls[0]![0]

    expect(Object.keys(saved).sort()).toEqual(Object.keys(places()).sort())
    expect(saved.answer).toEqual({ x: 340, y: 40 })

    edits.undo()

    expect(layout.save).toHaveBeenCalledTimes(2)
    expect(layout.save).toHaveBeenLastCalledWith(places())
    expect(edits.positions.value[id]).toEqual({ x: 1, y: 1 })
  })

  // A pin: the rule for one card holds for a group of added cards alone.
  it('asks none after a group of added cards alone is moved, which is one entry', () => {
    const { layout, edits } = setUp()
    const first = edits.add('agent', { x: 1, y: 1 })
    const second = edits.add('agent', { x: 1, y: 300 })

    edits.choose([first, second])
    edits.moved({ ...edits.positions.value, [first]: { x: 51, y: 51 }, [second]: { x: 51, y: 350 } })

    expect(edits.undoTip.value.what).toBe('Undo: move 2 nodes')
    expect(edits.undoTip.value.reach).toBe('3 edits can be undone, back to the last save.')
    // Fails without (tried): the comparison of `layoutToSave` before and after (an unconditional save asks one).
    expect(layout.save).not.toHaveBeenCalled()

    edits.undo()

    expect(edits.positions.value[first]).toEqual({ x: 1, y: 1 })
    expect(edits.positions.value[second]).toEqual({ x: 1, y: 300 })
    expect(layout.save).not.toHaveBeenCalled()
  })

  it('asks none after add, delete, rename, connect, disconnect and setConfig, nor after their undo and redo', () => {
    const { layout, edits } = setUp()
    const commands: (() => void)[] = [
      () => edits.add('agent', { x: 1, y: 1 }),
      () => edits.remove(['answered'], []),
      () => edits.rename('answer', 'writer'),
      () => edits.connect('route', 'yes', 'declined'),
      () => edits.disconnect('start', 'out'),
      () => edits.setConfig('route', { a: 1 }),
    ]

    for (const run of commands) {
      run()
      edits.seal()
      edits.undo()
      edits.redo()
    }

    // Fails without: the comparison (an unconditional save asks one), and each snapshot's own origins (the rename).
    expect(layout.save).not.toHaveBeenCalled()
  })

  it('asks only stored ids, a deleted stored node among them, and a renamed one by its stored id', () => {
    const { layout, edits } = setUp()
    const stored = Object.keys(places())

    edits.add('agent', { x: 1, y: 1 })
    edits.remove(['answered'], [])
    edits.rename('answer', 'writer')
    edits.moved({ ...edits.positions.value, writer: { x: 351, y: 3 } })

    expect(layout.save).toHaveBeenCalledTimes(1)

    const saved = layout.save.mock.calls[0]![0]

    // Fails without: `layoutToSave` with the origins and `gone`.
    expect(Object.keys(saved).sort()).toEqual([...stored].sort())
    expect(saved.answer).toEqual({ x: 351, y: 3 })
    expect(saved.answered).toEqual({ x: 900, y: -100 })
  })

  it('asks none of one who may not arrange, an undo of an earlier move too', () => {
    const { mayArrange, layout, edits } = setUp()

    edits.moved(moveOf(edits, 'answer', 350))
    layout.save.mockClear()
    mayArrange.value = false
    edits.undo()
    edits.redo()
    edits.add('agent', { x: 1, y: 1 })

    // Fails without: the guard `mayArrange` of the rule.
    expect(layout.save).not.toHaveBeenCalled()
  })
})

describe('useCanvasEdits, settings joined and sealed', () => {
  const typed = (edits: Edits, value: string) => edits.setConfig('answer', { instructions: value, model: 'm' })

  it('joins three settings of a word typed in one entry', () => {
    const { read, edits } = setUp()

    typed(edits, 'a')
    typed(edits, 'ab')
    typed(edits, 'abc')

    // Fails without: the call of `record`'s join with `keysChanged`.
    expect(edits.undoTip.value.reach).toBe('1 edit can be undone, back to the last save.')

    edits.undo()

    expect(edits.canUndo.value).toBe(false)
    expect(edits.graph.value).toBe(read.value)
  })

  it('drops a setting typed back to what it was before the joined entry, whatever other edits came first', () => {
    const { edits } = setUp()

    edits.setConfig('route', { a: 1 })
    typed(edits, 'a')
    typed(edits, 'ab')
    typed(edits, 'x')

    // Fails without: the content comparison of the typed-back drop (the copy after the first edit is not the stored graph).
    expect(edits.undoTip.value.reach).toBe('1 edit can be undone, back to the last save.')
    expect(edits.undoTip.value.what).toBe('Undo: change the settings of route')
  })

  it('does not join across a command that changes nothing', () => {
    const { edits } = setUp()

    typed(edits, 'a')
    typed(edits, 'ab')
    edits.connect('route', 'yes', 'answered')
    typed(edits, 'abc')

    // Fails without: the seal of every command but a setting (the same field would join its entry).
    expect(edits.undoTip.value.reach).toBe('2 edits can be undone, back to the last save.')
  })

  it('starts another entry after the seal', () => {
    const { edits } = setUp()

    typed(edits, 'a')
    typed(edits, 'ab')
    edits.seal()
    typed(edits, 'abc')
    edits.undo()

    // Fails without: `seal()` sealing the top of the history.
    expect(edits.graph.value!.nodes.find((one) => one.id === 'answer')!.config.instructions).toBe('ab')
    expect(edits.canUndo.value).toBe(true)
  })

  it('does not join to what was redone, and an undo seals what it finds', () => {
    const { edits } = setUp()

    typed(edits, 'a')
    edits.undo()
    edits.redo()
    typed(edits, 'ab')
    edits.undo()

    // Fails without: the seal of `undo()` and `redo()`.
    expect(edits.graph.value!.nodes.find((one) => one.id === 'answer')!.config.instructions).toBe('a')
  })

  it('does not join a setting of another node or of other keys', () => {
    const { edits } = setUp()

    typed(edits, 'a')
    edits.setConfig('route', { a: 1 })
    edits.setConfig('answer', { instructions: 'a', model: 'n' })

    expect(edits.undoTip.value.reach).toBe('3 edits can be undone, back to the last save.')
  })
})

describe('useCanvasEdits, a label renamed', () => {
  const leaving = (edits: Edits): string[] => edits.graph.value!.edges.filter((edge) => edge.from === 'route').map((edge) => `${edge.port}>${edge.to}`)

  // Fails without: setConfig handing the ports to setConfigWithPorts, the edge moved with the config.
  it('a label renamed carries its edge and one Undo takes both back', () => {
    const { read, edits } = setUp()

    edits.setConfig('route', { classes: { answer: { labels: { sure: 'Sure.', no: 'No.' } } } }, [{ from: 'yes', to: 'sure' }])

    expect(leaving(edits)).toEqual(['sure>answered', 'no>declined'])
    expect(edits.graph.value!.nodes.find((one) => one.id === 'route')!.config).toEqual({ classes: { answer: { labels: { sure: 'Sure.', no: 'No.' } } } })

    edits.undo()

    expect(edits.graph.value).toBe(read.value)
  })

  // Fails without: setConfig moving or removing no edge when no port is given.
  it('a label removed leaves its edge', () => {
    const { edits } = setUp()

    edits.setConfig('route', { classes: { answer: { labels: { no: 'No.', maybe: 'Maybe.' } } } })

    expect(leaving(edits)).toEqual(['yes>answered', 'no>declined'])
  })

  // Fails without: the moves applied as one mapping, read before any is written.
  it("applies a swap's two moves as one mapping, and one Undo takes them back", () => {
    const { read, edits } = setUp()

    edits.setConfig('route', { a: 1 }, [{ from: 'yes', to: 'no' }, { from: 'no', to: 'yes' }])

    expect(leaving(edits)).toEqual(['no>answered', 'yes>declined'])
    expect(edits.undoTip.value.reach).toBe('1 edit can be undone, back to the last save.')

    edits.undo()

    expect(edits.graph.value).toBe(read.value)
  })

  // Fails without: the edges leaving the node compared where a setting typed back drops its joined entry.
  it('keeps the entry of a setting typed back while an edge it moved stays moved', () => {
    const { edits } = setUp()

    edits.setConfig('route', { a: 1 }, [{ from: 'yes', to: 'sure' }])
    edits.setConfig('route', {})

    expect(leaving(edits)).toEqual(['sure>answered', 'no>declined'])
    expect(edits.canUndo.value).toBe(true)
  })
})

describe('useCanvasEdits, snapshots are never mutated', () => {
  const freeze = (map: Positions): Positions => Object.freeze(Object.fromEntries(Object.entries(map).map(([id, at]) => [id, Object.freeze({ ...at })]))) as Positions

  it('replaces the place maps and the copy of each command, so a held snapshot stays as it was', () => {
    const { edits } = setUp()
    const before = JSON.stringify({ graph: edits.graph.value, positions: edits.positions.value, gone: edits.gone.value })
    const held = { graph: edits.graph.value, positions: edits.positions.value, gone: edits.gone.value }

    edits.arrive(freeze(places()), 'start')

    const frozen = { graph: edits.graph.value, positions: edits.positions.value, gone: edits.gone.value }

    // Fails without: any command writing into a place map or a copy instead of replacing it (a frozen map throws).
    edits.moved(freeze(moveOf(edits, 'answer', 350)))
    edits.setConfig('answer', { instructions: 'y', model: 'm' })
    edits.rename('route', 'sorter')
    edits.remove(['answered'], [])
    edits.place({ ...edits.positions.value })
    edits.tidy(freeze({ start: { x: 1, y: 1 } }))
    edits.undo()
    edits.redo()
    edits.discard()

    expect(JSON.stringify(held)).toBe(before)
    expect(JSON.stringify(frozen)).toBe(JSON.stringify({ graph: stored(), positions: places(), gone: {} }))
  })
})

describe('useCanvasEdits, whether a lost id is a rename', () => {
  it('is so while a rename is the last edit done or the next to redo, and no other time', () => {
    const { edits } = setUp()

    expect(edits.renaming.value).toBe(false)

    edits.add('agent', { x: 0, y: 0 })
    edits.remove(['declined'], [])

    // Fails without: `renaming` looking at the kind of the entries (a node gained and one lost is not a rename by itself).
    expect(edits.renaming.value).toBe(false)

    edits.rename('answer', 'writer')

    expect(edits.renaming.value).toBe(true)

    edits.undo()

    expect(edits.renaming.value).toBe(true)

    edits.redo()
    edits.undo()
    edits.undo()

    expect(edits.renaming.value).toBe(false)

    edits.redo()
    edits.redo()
    edits.discard()

    expect(edits.renaming.value).toBe(false)
  })
})

describe('useCanvasEdits, emptied', () => {
  function edited() {
    const set = setUp()

    set.edits.setConfig('answer', { instructions: 'y', model: 'm' })
    set.edits.moved(moveOf(set.edits, 'answer', 350))
    set.edits.remove(['answered'], [])
    set.edits.undo()

    expect(set.edits.canUndo.value).toBe(true)
    expect(set.edits.canRedo.value).toBe(true)

    return set
  }

  it('is emptied, and the copy gone, when the stored graph is another object', () => {
    const { read, edits } = edited()

    read.value = stored()

    // Fails without: the watch on the stored graph (`flush: 'sync'`).
    expect(edits.canUndo.value).toBe(false)
    expect(edits.canRedo.value).toBe(false)
    expect(edits.graph.value).toBe(read.value)
    expect(edits.isEdited.value).toBe(false)
  })

  it('is emptied by discard, which puts the stored places back and leaves nothing gone', () => {
    const { read, edits } = edited()

    edits.rename('answer', 'writer')
    edits.remove(['declined'], [])
    edits.discard()

    // Fails without: the history reset and `restorePlaces()`'s work in discard().
    expect(edits.canUndo.value).toBe(false)
    expect(edits.canRedo.value).toBe(false)
    expect(edits.graph.value).toBe(read.value)
    expect(edits.isEdited.value).toBe(false)
    expect(edits.positions.value).toEqual({ ...places(), answer: { x: 350, y: 5 } })
    expect(edits.gone.value).toEqual({})
    // Fails without: the status line said again in discard() (it would still say the last delete and Ctrl+Z).
    expect(edits.said.value).toBe('Nothing chosen.')
    expect(edits.undoTip.value).toEqual({ what: 'Nothing to undo.', reach: null })
    expect(edits.redoTip.value).toEqual({ what: 'Nothing to redo.', reach: null })
  })

  it('is emptied by arrive', () => {
    const { edits } = edited()

    edits.arrive(places(), 'route')

    // Fails without: the history reset in arrive().
    expect(edits.canUndo.value).toBe(false)
    expect(edits.canRedo.value).toBe(false)
    expect(edits.positions.value).toEqual(places())
    expect(edits.gone.value).toEqual({})
    expect(edits.chosen.value).toEqual(['route'])
    expect(edits.said.value).toBe('route chosen')
  })

  it('is emptied when the scope stops', () => {
    const { scope, edits } = edited()

    scope.stop()

    // Fails without: the history reset on scope disposal.
    expect(edits.canUndo.value).toBe(false)
    expect(edits.canRedo.value).toBe(false)
  })

  describe('the bound forgotten', () => {
    function overflowed() {
      const set = setUp()

      for (let at = 1; at <= 101; at++) {
        set.edits.moved(moveOf(set.edits, 'answer', 300 + at))
      }

      expect(set.edits.undoTip.value.reach).toBe('100 edits can be undone; older ones are not kept.')

      return set
    }

    // Fails without: the reset to EMPTY, since the history itself never clears `dropped`.
    const afterwards = (edits: Edits): string | null => {
      edits.moved(moveOf(edits, 'answer', 999))

      return edits.undoTip.value.reach
    }

    it('by Discard edits', () => {
      const { edits } = overflowed()

      edits.discard()

      expect(afterwards(edits)).toBe('1 edit can be undone, back to the last save.')
    })

    it('by the opening of another version', () => {
      const { edits } = overflowed()

      edits.arrive(places(), 'start')

      expect(afterwards(edits)).toBe('1 edit can be undone, back to the last save.')
    })

    it('by a save that moves to the new version', () => {
      const { read, edits } = overflowed()

      read.value = stored()

      expect(afterwards(edits)).toBe('1 edit can be undone, back to the last save.')
    })
  })
})

describe('useCanvasEdits, the choice and the status line', () => {
  it('records nothing for a choice, says it, and drops an id the graph lacks', () => {
    const { edits } = setUp()

    edits.choose(['route'])

    // Fails without: `choose` writing nothing to the history.
    expect(edits.canUndo.value).toBe(false)
    expect(edits.said.value).toBe('route chosen')

    edits.choose(['route', 'ghost'])

    expect(edits.chosen.value).toEqual(['route'])
  })

  it('says what a delete took with it and who reads the node', () => {
    const { edits } = setUp()

    edits.remove(['answer'], ['answered', 'route'])

    // Fails without: `deletedWords`.
    expect(edits.said.value).toBe('Deleted answer and its 2 connections. The nodes answered and route read it. Ctrl+Z brings it back.')
  })

  it('says only that nothing is chosen after a delete with no connection and no reader', () => {
    const { edits } = setUp()

    edits.disconnect('route', 'no')
    edits.remove(['declined'], [])

    // Fails without: `deletedWords`.
    expect(edits.said.value).toBe('Deleted declined. Nothing chosen.')
  })

  it('draws the key of a Mac in what a delete says', () => {
    const { edits } = setUp({ mac: true })

    edits.remove(['answered'], [])

    expect(edits.said.value).toBe('Deleted answered and its connection. ⌘Z brings it back.')
  })

  it('says the tips of Undo and Redo', () => {
    const { edits } = setUp()

    expect(edits.undoTip.value).toEqual({ what: 'Nothing to undo.', reach: null })
    expect(edits.redoTip.value).toEqual({ what: 'Nothing to redo.', reach: null })

    edits.remove(['answered'], [])
    edits.undo()

    expect(edits.undoTip.value.what).toBe('Nothing to undo.')
    expect(edits.redoTip.value).toEqual({ what: 'Redo: delete node answered', reach: '1 edit can be redone.' })
  })

  it('keeps the places of a node placed without an edit, and records nothing', () => {
    const { edits } = setUp()

    edits.place({ ...places(), extra: { x: 1, y: 1 } })

    expect(edits.positions.value.extra).toEqual({ x: 1, y: 1 })
    expect(edits.canUndo.value).toBe(false)
  })
})

/** What a paste of two nodes that were renamed makes, with a connection between them; the second sits 150 right and 40 below the first. */
const pasted = (): Pasted => ({
  nodes: [node('lang-2', 'agent', ['out']), node('other_language-2', 'agent', ['out'])],
  edges: [{ from: 'lang-2', port: 'out', to: 'other_language-2' }],
  pairs: [
    ['lang', 'lang-2'],
    ['other_language', 'other_language-2'],
  ],
  triggers: [],
  places: { 'lang-2': { x: 0, y: 0 }, 'other_language-2': { x: 150, y: 40 } },
  size: { width: 400, height: 150 },
})

describe('useCanvasEdits, Paste', () => {
  it('pastes two nodes and their connection as one entry, placed from the point and chosen, and says so', () => {
    const { edits } = setUp()

    edits.choose(['route'])

    // Fails without: the whole of paste().
    expect(edits.paste(pasted(), { x: 100, y: 200 }, 'version 1')).toEqual(['lang-2', 'other_language-2'])
    expect(edits.graph.value!.nodes.map((one) => one.id)).toEqual(['start', 'answer', 'route', 'answered', 'declined', 'lang-2', 'other_language-2'])
    expect(edits.graph.value!.edges).toContainEqual({ from: 'lang-2', port: 'out', to: 'other_language-2' })
    expect(edits.graph.value!.edges).toHaveLength(5)
    // Fails without: the offsets of `places` added to the point.
    expect(edits.positions.value['lang-2']).toEqual({ x: 100, y: 200 })
    expect(edits.positions.value['other_language-2']).toEqual({ x: 250, y: 240 })
    // Fails without: the choice set to the pasted.
    expect(edits.chosen.value).toEqual(['lang-2', 'other_language-2'])
    // Fails without: the sentence said by paste().
    expect(edits.said.value).toBe('Pasted 2 nodes from version 1 as lang-2 and other_language-2.')
    // Fails without: the kind and the label of the entry.
    expect(edits.undoTip.value).toEqual({ what: 'Undo: paste 2 nodes', reach: '1 edit can be undone, back to the last save.' })
  })

  it('undoes to what was chosen before and redoes with the pasted chosen, and asks no layout in either', () => {
    const { read, layout, edits } = setUp()

    edits.choose(['route'])
    edits.paste(pasted(), { x: 100, y: 200 }, null)

    const done = state(edits)

    edits.undo()

    // Fails without: the snapshot of the copy, the places and the choice around paste().
    expect(edits.graph.value).toBe(read.value)
    expect(edits.positions.value).toEqual(places())
    expect(edits.chosen.value).toEqual(['route'])
    expect(edits.said.value).toBe('Undone: paste 2 nodes.')

    edits.redo()

    expect(state(edits)).toBe(done)
    expect(edits.chosen.value).toEqual(['lang-2', 'other_language-2'])
    expect(edits.said.value).toBe('Redone: paste 2 nodes.')
    // A pin: the layout's rule asks for stored ids alone, and a pasted node has none.
    expect(layout.save).not.toHaveBeenCalled()
  })

  it('asks no layout for a move of a pasted card', () => {
    const { layout, edits } = setUp()

    edits.paste(pasted(), { x: 100, y: 200 }, null)
    edits.moved(moveOf(edits, 'lang-2', 7))

    // A pin: the layout's rule asks for stored ids alone, and a pasted node has none.
    expect(edits.positions.value['lang-2']).toEqual({ x: 7, y: 5 })
    expect(layout.save).not.toHaveBeenCalled()
  })

  it('names one pasted node by its id', () => {
    const { edits } = setUp()
    const one: Pasted = { ...pasted(), nodes: [node('lang-2', 'agent', ['out'])], edges: [], pairs: [['lang', 'lang-2']], places: { 'lang-2': { x: 0, y: 0 } } }

    // Fails without: label.paste in paste().
    expect(edits.paste(one, { x: 1, y: 2 }, null)).toEqual(['lang-2'])
    expect(edits.undoTip.value.what).toBe('Undo: paste lang-2')
    expect(edits.said.value).toBe('Pasted lang as lang-2.')
  })

  it('records nothing for a trigger alone and says its sentence', () => {
    const { read, edits } = setUp()
    const none: Pasted = { ...pasted(), nodes: [], edges: [], pairs: [], triggers: ['start'], places: {} }

    // Fails without: the `made.nodes` check of paste() (the sentence is said, nothing recorded).
    expect(edits.paste(none, { x: 1, y: 1 }, null)).toBeNull()
    expect(edits.said.value).toBe('start was not pasted: a graph has one trigger.')
    expect(edits.canUndo.value).toBe(false)
    expect(edits.graph.value).toBe(read.value)
  })

  it('pastes nothing for one who may only arrange, and says nothing', () => {
    const { read, mayEdit, edits } = setUp()

    mayEdit.value = false

    const said = edits.said.value

    // Fails without: the guard `mayEdit` of paste().
    expect(edits.paste(pasted(), { x: 1, y: 1 }, null)).toBeNull()
    expect(edits.canUndo.value).toBe(false)
    expect(edits.graph.value).toBe(read.value)
    expect(edits.said.value).toBe(said)
  })

  it('refuses a paste made for another graph: an id it gives is a node of this one by now', () => {
    const { edits } = setUp()
    const made = pasted()

    // The graph gains a node of an id the paste was given, after the paste was made.
    expect(edits.rename('answered', 'lang-2')).toBeNull()
    const graph = edits.graph.value
    const positions = edits.positions.value
    const said = edits.said.value

    // Fails without: the refusal of paste() when an id of `made.nodes` is already a node of the graph.
    expect(edits.paste(made, { x: 1, y: 1 }, null)).toBeNull()
    expect(edits.graph.value).toBe(graph)
    expect(edits.positions.value).toBe(positions)
    expect(edits.said.value).toBe(said)
    expect(edits.undoTip.value).toEqual({ what: 'Undo: rename answered to lang-2', reach: '1 edit can be undone, back to the last save.' })
  })

  it('pastes nothing when no graph is stored', () => {
    const { read, edits } = setUp()

    read.value = null

    // Fails without: the null check of the graph in paste().
    expect(edits.paste(pasted(), { x: 1, y: 1 }, null)).toBeNull()
    expect(edits.canUndo.value).toBe(false)
  })

  it('empties the redo list, as any command', () => {
    const { edits } = setUp()

    edits.add('agent', { x: 1, y: 1 })
    edits.undo()

    expect(edits.canRedo.value).toBe(true)

    edits.paste(pasted(), { x: 1, y: 1 }, null)

    // Fails without: the recording of the paste through `run` (record empties the redo list).
    expect(edits.canRedo.value).toBe(false)
  })
})

describe('useCanvasEdits, what a connection says', () => {
  it('says where a port that led nowhere now leads', () => {
    const { edits } = setUp()

    edits.disconnect('route', 'yes')
    edits.connect('route', 'yes', 'declined')

    // Fails without: connectedWords(port, to, was) said by connect().
    expect(edits.said.value).toBe('yes now leads to declined.')
  })

  it('says where a port that led elsewhere led before', () => {
    const { edits } = setUp()

    edits.connect('route', 'yes', 'declined')

    // Fails without: the node the port led to read before the change and given as `was`.
    expect(edits.said.value).toBe('yes now leads to declined, not answered.')
    expect(edits.undoTip.value.what).toBe('Undo: connect yes to declined')
  })

  it('says a port already leads there and records nothing', () => {
    const { edits } = setUp()

    edits.connect('route', 'yes', 'answered')

    // Fails without: alreadyWords(port, to) said when the graph did not change.
    expect(edits.said.value).toBe('yes already leads to answered.')
    expect(edits.canUndo.value).toBe(false)
  })

  it('leaves the history as it was when the port already leads there', () => {
    const { edits } = setUp()

    edits.connect('route', 'yes', 'declined')
    edits.connect('route', 'yes', 'declined')

    // Fails without: the comparison of the graph before and after, which keeps an unchanged connection out of the history.
    expect(edits.said.value).toBe('yes already leads to declined.')
    expect(edits.undoTip.value.what).toBe('Undo: connect yes to declined')

    edits.undo()

    expect(edits.canUndo.value).toBe(false)
  })

  it('says a port with several connections, one of them to the node, now leads there alone, and records it', () => {
    // A pin: the judgement shared with the pointer's words (leadsAlready) is the change of `connected()` itself.
    const { read, edits } = setUp()

    read.value = { ...stored(), edges: [...stored().edges, { from: 'route', port: 'yes', to: 'declined' }] }
    edits.connect('route', 'yes', 'answered')

    expect(edits.said.value).toBe('yes now leads to answered, not declined.')
    expect(edits.graph.value!.edges.filter((edge) => edge.from === 'route' && edge.port === 'yes')).toEqual([{ from: 'route', port: 'yes', to: 'answered' }])
    expect(edits.undoTip.value.what).toBe('Undo: connect yes to answered')
  })

  it('says a port whose connection is held twice in an edited copy already leads there, and records nothing', () => {
    // Fails without: `leadsAlready()` deciding in connect() of canvasEdits.ts (watched failing before it was written: the
    // copy changed, though the graph says the same, and "yes now leads to answered." was said and recorded).
    const { read, edits } = setUp()

    read.value = { ...stored(), edges: [...stored().edges, { from: 'route', port: 'yes', to: 'answered' }] }
    edits.connect('route', 'no', 'answered')
    edits.connect('route', 'yes', 'answered')

    expect(edits.said.value).toBe('yes already leads to answered.')
    expect(edits.undoTip.value.what).toBe('Undo: connect no to answered')
  })

  it('says nothing for one who may not edit', () => {
    const { edits } = setUp({ edit: false })
    const said = edits.said.value

    edits.connect('route', 'yes', 'declined')

    // A pin: the guard `mayEdit` of connect().
    expect(edits.said.value).toBe(said)
    expect(edits.canUndo.value).toBe(false)
  })
})

describe('useCanvasEdits, the places a drop stores', () => {
  /** `route` stored on `answer`, so that it is shown pushed down. */
  function pushed() {
    const set = setUp()

    set.edits.arrive({ ...places(), route: { x: 300, y: 20 } }, 'start')

    return set
  }

  // Fails without: a move that holds some cards laid over the stored places of the others.
  it('keeps the stored place of a card that was not dragged', () => {
    const { edits, layout } = pushed()

    edits.moved({ answer: { x: 40, y: 8 } })

    expect(edits.toStore()).toEqual({ ...places(), route: { x: 300, y: 20 }, answer: { x: 40, y: 8 } })
    expect(layout.save).toHaveBeenLastCalledWith(edits.toStore())
  })

  // Fails without: a save and a first layout that send the page's state and never a shown place.
  it('stores what was stored while a card is shown pushed', () => {
    const { edits } = pushed()

    expect(shown(edits.graph.value!.nodes, edits.toStore()).route!.y).toBeGreaterThan(20)
    expect(edits.toStore().route).toEqual({ x: 300, y: 20 })
    // What a save of the version sends.
    expect(edits.positions.value.route).toEqual({ x: 300, y: 20 })
  })
})
