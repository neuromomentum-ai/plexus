import { shallowRef, watch } from 'vue'
import { describe, expect, it } from 'vitest'
import type { Field, GraphNode } from '../types'
import { fieldWas, graphToSend, otherSettings, sameConfig, useEditedGraph, withSetting, withoutAt, type Graph } from './edit'

const noForm = (): Field[] => []

function node(id: string, config: Record<string, unknown> = {}, type = 'agent'): GraphNode {
  return { id, type, known: true, trigger: false, calls_model: true, ports: ['out'], config, problems: ['not for the server'] }
}

const text = (key: string): Field => ({ key, label: key, kind: 'text' })

describe('withSetting', () => {
  it('sets a key that was absent, after the keys that were there', () => {
    expect(Object.keys(withSetting({ a: 1, b: 2 }, 'c', 3))).toEqual(['a', 'b', 'c'])
    expect(withSetting({ a: 1 }, 'c', 3)).toEqual({ a: 1, c: 3 })
  })

  it('changes a key in place, keeping the order of the keys', () => {
    expect(Object.keys(withSetting({ a: 1, b: 2, c: 3 }, 'b', 9))).toEqual(['a', 'b', 'c'])
    expect(withSetting({ a: 1, b: 2 }, 'a', 9)).toEqual({ a: 9, b: 2 })
  })

  it('never changes the config it was given', () => {
    const config = { a: 1 }

    withSetting(config, 'a', 2)
    withSetting(config, 'b', 2)
    withSetting(config, 'a', '')

    expect(config).toEqual({ a: 1 })
  })

  it.each([['an empty string', ''], ['null', null], ['undefined', undefined], ['an empty list', []], ['an empty object', {}]])(
    'takes the key out for %s',
    (_name, value) => {
      const result = withSetting({ a: 1, b: 2 }, 'a', value)

      expect(result).toEqual({ b: 2 })
      expect('a' in result).toBe(false)
    },
  )

  it('returns an equal object when the key it removes was absent', () => {
    expect(withSetting({ a: 1 }, 'b', '')).toEqual({ a: 1 })
  })

  it.each([['nought', 0], ['false', false], ['a space', ' '], ['a list with something in it', ['x']], ['an object with something in it', { a: 1 }]])(
    'keeps %s as a value',
    (_name, value) => {
      expect(withSetting({}, 'a', value)).toEqual({ a: value })
    },
  )
})

describe('a key named __proto__', () => {
  const config = JSON.parse('{"__proto__": 1, "a": 2}') as Record<string, unknown>

  it('is kept as an own property by withSetting, and the prototype stays Object.prototype', () => {
    const result = withSetting(config, 'a', 3)

    expect(Object.prototype.hasOwnProperty.call(result, '__proto__')).toBe(true)
    expect(Object.getPrototypeOf(result)).toBe(Object.prototype)
    expect(Object.keys(result)).toEqual(['__proto__', 'a'])
  })

  it('is kept as an own property by otherSettings, and the prototype stays Object.prototype', () => {
    const result = otherSettings(config, [text('a')])

    expect(Object.prototype.hasOwnProperty.call(result, '__proto__')).toBe(true)
    expect(Object.getPrototypeOf(result)).toBe(Object.prototype)
    expect(Object.keys(result)).toEqual(['__proto__'])
  })
})

describe('otherSettings', () => {
  it('gives the entries no field of the form names, in the config order', () => {
    const config = { zeta: 1, model: 'm', alpha: 2, instructions: 'i' }

    const others = otherSettings(config, [text('model'), text('instructions')])

    expect(others).toEqual({ zeta: 1, alpha: 2 })
    expect(Object.keys(others)).toEqual(['zeta', 'alpha'])
  })

  it('gives the whole config for a form of no fields', () => {
    expect(otherSettings({ a: 1, b: 2 }, [])).toEqual({ a: 1, b: 2 })
  })

  it('gives nothing when the form covers every key', () => {
    expect(otherSettings({ a: 1 }, [text('a'), text('b')])).toEqual({})
  })

  it('does not change the config', () => {
    const config = { a: 1, b: 2 }

    otherSettings(config, [text('a')])

    expect(config).toEqual({ a: 1, b: 2 })
  })
})

describe('sameConfig', () => {
  it('ignores the order of an object keys, at any depth', () => {
    expect(sameConfig({ a: 1, b: { c: 1, d: 2 } }, { b: { d: 2, c: 1 }, a: 1 })).toBe(true)
  })

  it('regards the order of a list items', () => {
    expect(sameConfig({ a: [1, 2] }, { a: [2, 1] })).toBe(false)
    expect(sameConfig({ a: [{ x: 1, y: 2 }] }, { a: [{ y: 2, x: 1 }] })).toBe(true)
  })

  it('takes an empty list and an empty object as one thing, at any depth', () => {
    expect(sameConfig([], {})).toBe(true)
    expect(sameConfig({ output: {} }, { output: [] })).toBe(true)
    expect(sameConfig({ a: { b: [] } }, { a: { b: {} } })).toBe(true)
  })

  it('tells a list with something in it from an object', () => {
    expect(sameConfig({ a: [1] }, { a: { 0: 1 } })).toBe(false)
  })

  it('tells a missing key from a key that is empty', () => {
    expect(sameConfig({ a: '' }, {})).toBe(false)
    expect(sameConfig({ a: null }, {})).toBe(false)
  })

  it('tells values of different types apart', () => {
    expect(sameConfig({ a: 0 }, { a: false })).toBe(false)
    expect(sameConfig({ a: '1' }, { a: 1 })).toBe(false)
    expect(sameConfig({ a: null }, { a: 0 })).toBe(false)
  })

  it('tells different values apart', () => {
    expect(sameConfig({ a: 1 }, { a: 2 })).toBe(false)
    expect(sameConfig({ a: 1 }, { a: 1, b: 1 })).toBe(false)
    expect(sameConfig({ a: 1, b: 1 }, { a: 1 })).toBe(false)
  })

  it('takes equal scalars as the same', () => {
    expect(sameConfig({ a: 'x', b: 1, c: true, d: null }, { a: 'x', b: 1, c: true, d: null })).toBe(true)
  })
})

describe('fieldWas', () => {
  const stored = { nodes: [node('a', { x: 1, empty: '', none: null, zero: 0 })], edges: [] }

  it('says a key is set, with its value', () => {
    expect(fieldWas(stored, 'a', 'x')).toEqual({ set: true, value: 1 })
  })

  it('counts a key that holds an empty value, or nought, as set', () => {
    expect(fieldWas(stored, 'a', 'empty')).toEqual({ set: true, value: '' })
    expect(fieldWas(stored, 'a', 'none')).toEqual({ set: true, value: null })
    expect(fieldWas(stored, 'a', 'zero')).toEqual({ set: true, value: 0 })
  })

  it('says a key is not set when the config has not got it', () => {
    expect(fieldWas(stored, 'a', 'y')).toEqual({ set: false, value: undefined })
  })

  it('says a key is not set when a node is not there', () => {
    expect(fieldWas(stored, 'nowhere', 'x')).toEqual({ set: false, value: undefined })
  })

  it('does not take a key of the prototype for a setting', () => {
    expect(fieldWas(stored, 'a', 'toString')).toEqual({ set: false, value: undefined })
    expect(fieldWas(stored, 'a', 'constructor')).toEqual({ set: false, value: undefined })
  })
})

describe('graphToSend', () => {
  const graph = {
    nodes: [node('a', { x: 1 }, 'agent'), node('b', {}, 'output')],
    edges: [{ from: 'a', port: 'out', to: 'b' }],
  }

  it('sends only a node id, type, config and position', () => {
    const sent = graphToSend(graph, { a: { x: 10, y: 20 } })

    expect(sent).toEqual({
      schema: 1,
      nodes: [
        { id: 'a', type: 'agent', config: { x: 1 }, position: { x: 10, y: 20 } },
        { id: 'b', type: 'output', config: {} },
      ],
      edges: [{ from: 'a', port: 'out', to: 'b' }],
    })
    expect(Object.keys(sent.nodes[0]!)).toEqual(['id', 'type', 'config', 'position'])
  })

  it('rounds a position to whole numbers', () => {
    expect(graphToSend(graph, { a: { x: 10.4, y: -20.6 } }).nodes[0]!.position).toEqual({ x: 10, y: -21 })
  })

  it('rounds half up and not down: 10.6 is 11 and 10.5 is 11', () => {
    expect(graphToSend(graph, { a: { x: 10.6, y: 10.5 } }).nodes[0]!.position).toEqual({ x: 11, y: 11 })
  })

  it('leaves out the position of a node nobody placed', () => {
    expect('position' in graphToSend(graph, {}).nodes[0]!).toBe(false)
  })

  it.each([[NaN, 1], [1, Infinity], [-Infinity, 0]])('leaves out a position that is not finite: %s, %s', (x, y) => {
    expect('position' in graphToSend(graph, { a: { x, y } }).nodes[0]!).toBe(false)
  })

  it('sends an edge as from, port and to only', () => {
    const edge = { from: 'a', port: 'out', to: 'b', extra: 1 }

    expect(graphToSend({ nodes: graph.nodes, edges: [edge] }, {}).edges).toEqual([{ from: 'a', port: 'out', to: 'b' }])
  })

  it('does not change the graph it was given', () => {
    const before = JSON.stringify(graph)

    graphToSend(graph, { a: { x: 1.5, y: 2 } })

    expect(JSON.stringify(graph)).toBe(before)
  })
})

describe('useEditedGraph', () => {
  const stored = (): Graph => ({
    nodes: [node('a', { model: 'm', x: 1 }), node('b', { y: 2 })],
    edges: [{ from: 'a', port: 'out', to: 'b' }],
  })

  function setUp(first: Graph | null = stored()) {
    const read = shallowRef<Graph | null>(first)

    return { read, edit: useEditedGraph(() => read.value, noForm) }
  }

  it('is the stored graph itself until something is changed', () => {
    const { read, edit } = setUp()

    expect(edit.graph.value).toBe(read.value)
  })

  it('is nothing while there is no stored graph', () => {
    const { edit } = setUp(null)

    expect(edit.graph.value).toBeNull()
  })

  it('changes the config of one node and leaves the others, the edges and the stored graph as they were', () => {
    const { read, edit } = setUp()
    const before = JSON.stringify(read.value)
    const other = read.value!.nodes[1]

    edit.setConfig('a', { model: 'n' })

    expect(edit.graph.value!.nodes[0]!.config).toEqual({ model: 'n' })
    expect(edit.graph.value!.nodes[0]!.id).toBe('a')
    expect(edit.graph.value!.nodes[1]).toBe(other)
    expect(edit.graph.value!.edges).toBe(read.value!.edges)
    expect(JSON.stringify(read.value)).toBe(before)
  })

  it('keeps every other field of the node it changes', () => {
    const { edit } = setUp()

    edit.setConfig('a', { model: 'n' })

    expect(edit.graph.value!.nodes[0]).toEqual({ ...node('a'), config: { model: 'n' } })
  })

  it('is not edited when a config is changed back to what it was, and is then the stored graph itself', () => {
    const { read, edit } = setUp()

    edit.setConfig('a', { model: 'n' })
    edit.setConfig('a', { x: 1, model: 'm' })

    expect(edit.graph.value).toBe(read.value)
  })


  it('ignores a node the stored graph does not have', () => {
    const { read, edit } = setUp()

    edit.setConfig('zzz', { x: 1 })

    expect(edit.graph.value).toBe(read.value)
  })

  it('goes back to the stored graph on reset', () => {
    const { read, edit } = setUp()

    edit.setConfig('a', { model: 'n' })
    edit.reset()

    expect(edit.graph.value).toBe(read.value)
  })

  it('drops its edits when the stored graph is another one, and edits that one from then on', () => {
    const { read, edit } = setUp()

    edit.setConfig('a', { model: 'n' })
    const next = stored()
    read.value = next

    expect(edit.graph.value).toBe(next)

    edit.setConfig('b', { y: 9 })

    expect(edit.graph.value!.nodes[0]!.config).toEqual({ model: 'm', x: 1 })
    expect(edit.graph.value!.nodes[1]!.config).toEqual({ y: 9 })
  })

  it('keeps a config with a key named __proto__ as an own property', () => {
    const { edit } = setUp()

    edit.setConfig('a', JSON.parse('{"__proto__": 1}') as Record<string, unknown>)

    expect(Object.prototype.hasOwnProperty.call(edit.graph.value!.nodes[0]!.config, '__proto__')).toBe(true)
  })
})

describe('useEditedGraph, the shape of the graph', () => {
  const stored = (): Graph => ({
    nodes: [node('a', { model: 'm' }, 'trigger.chat'), node('b', { y: 2 }), node('c', {}, 'output')],
    edges: [
      { from: 'a', port: 'out', to: 'b' },
      { from: 'b', port: 'out', to: 'c' },
    ],
  })

  function setUp(first: Graph | null = stored()) {
    const read = shallowRef<Graph | null>(first)

    return { read, edit: useEditedGraph(() => read.value, noForm) }
  }

  const ids = (graph: Graph | null) => graph!.nodes.map((one) => one.id)

  it('adds a node of a type, answers its id and is edited', () => {
    const { read, edit } = setUp()

    const id = edit.add('agent')

    expect(id).toBe('agent')
    expect(ids(edit.graph.value)).toEqual(['a', 'b', 'c', 'agent'])
    expect(edit.isEdited.value).toBe(true)
    expect(edit.origin('agent')).toBeNull()
    expect(ids(read.value)).toEqual(['a', 'b', 'c'])
  })

  it('adds a node with no settings, or with the starting settings it is given', () => {
    const { edit } = setUp()

    const plain = edit.add('agent')
    // Fails without: `config` passed on to withNode() by add().
    const started = edit.add('agent', { model: 'm' })
    const configOf = (id: string) => edit.graph.value!.nodes.find((node) => node.id === id)!.config

    expect(configOf(plain)).toEqual({})
    expect(configOf(started)).toEqual({ model: 'm' })
  })

  it('gives the next free id to a second node of the type', () => {
    const { edit } = setUp()

    expect(edit.add('agent')).toBe('agent')
    expect(edit.add('agent')).toBe('agent-2')
  })

  it('does nothing and answers an empty id while nothing is stored', () => {
    const { edit } = setUp(null)

    expect(edit.add('agent')).toBe('')
    expect(edit.graph.value).toBeNull()
    expect(edit.isEdited.value).toBe(false)
  })

  it('is the same object between edits and another for each edit', () => {
    const { edit } = setUp()

    edit.add('agent')
    const first = edit.graph.value

    expect(edit.graph.value).toBe(first)

    edit.add('agent')

    expect(edit.graph.value).not.toBe(first)
  })

  it('sets the settings of an added node, and does nothing for an id nobody has', () => {
    const { edit } = setUp()
    const id = edit.add('agent')

    edit.setConfig(id, { model: 'm' })
    edit.setConfig('zzz', { model: 'm' })

    expect(edit.graph.value!.nodes[3]!.config).toEqual({ model: 'm' })
    expect(edit.graph.value!.nodes).toHaveLength(4)
  })

  it('deletes a node with its connections', () => {
    const { edit } = setUp()

    edit.remove('b')

    expect(ids(edit.graph.value)).toEqual(['a', 'c'])
    expect(edit.graph.value!.edges).toEqual([])
  })

  it('does nothing when it deletes a node nobody has', () => {
    const { read, edit } = setUp()

    edit.remove('zzz')

    expect(edit.graph.value).toBe(read.value)
  })

  it('renames a node, moving its connections, and answers null', () => {
    const { edit } = setUp()

    expect(edit.rename('b', 'x')).toBeNull()

    expect(ids(edit.graph.value)).toEqual(['a', 'x', 'c'])
    expect(edit.graph.value!.edges).toEqual([
      { from: 'a', port: 'out', to: 'x' },
      { from: 'x', port: 'out', to: 'c' },
    ])
  })

  it('refuses a rename to another node id, to one with a space and to an empty one, with the sentence, and changes nothing', () => {
    const { read, edit } = setUp()

    expect(edit.rename('b', 'c')).toBe('Another node is named c.')
    expect(edit.rename('b', 'a b')).toBe('An id may hold only letters, digits, - and _.')
    expect(edit.rename('b', '')).toBe('An id may hold only letters, digits, - and _.')
    expect(edit.graph.value).toBe(read.value)
    expect(edit.origin('b')).toBe('b')
  })

  it('answers null and changes nothing for a rename to its own id', () => {
    const { read, edit } = setUp()

    expect(edit.rename('b', 'b')).toBeNull()
    expect(edit.graph.value).toBe(read.value)
  })

  it('holds how many settings the last rename rewrote, and none after a rename refused', () => {
    // Fails without: the count of renamed() kept by rename().
    const { edit } = setUp({ nodes: [node('b'), node('c', { text: '{{ nodes.b.text }}', note: '{{ nodes.b.structured.note }}' }, 'output')], edges: [] })

    expect(edit.rename('b', 'x')).toBeNull()
    expect(edit.renameChanged()).toBe(2)
    expect(edit.graph.value!.nodes[1]!.config).toEqual({ text: '{{ nodes.x.text }}', note: '{{ nodes.x.structured.note }}' })
    expect(edit.rename('x', 'c')).toBe('Another node is named c.')
    expect(edit.renameChanged()).toBe(0)
  })

  it('connects a port, replacing where it led, and disconnects it', () => {
    const { edit } = setUp()

    edit.connect('a', 'out', 'c')
    expect(edit.graph.value!.edges).toEqual([
      { from: 'a', port: 'out', to: 'c' },
      { from: 'b', port: 'out', to: 'c' },
    ])

    edit.disconnect('b', 'out')
    expect(edit.graph.value!.edges).toEqual([{ from: 'a', port: 'out', to: 'c' }])
  })

  it('is the stored graph itself when a node added is deleted', () => {
    const { read, edit } = setUp()

    edit.remove(edit.add('agent'))

    expect(edit.graph.value).toBe(read.value)
    expect(edit.isEdited.value).toBe(false)
  })

  it('is the stored graph itself when a port is connected and set back', () => {
    const { read, edit } = setUp()

    edit.connect('a', 'out', 'c')
    edit.connect('a', 'out', 'b')

    expect(edit.graph.value).toBe(read.value)
  })

  it('is the stored graph itself when a port is disconnected and connected back', () => {
    const { read, edit } = setUp()

    edit.disconnect('a', 'out')
    expect(edit.isEdited.value).toBe(true)
    edit.connect('a', 'out', 'b')

    expect(edit.graph.value).toBe(read.value)
    expect(edit.isEdited.value).toBe(false)
  })

  it('is the stored graph itself when a node is renamed and renamed back', () => {
    const { read, edit } = setUp()

    edit.rename('b', 'x')
    edit.rename('x', 'b')

    expect(edit.graph.value).toBe(read.value)
    expect(edit.origin('b')).toBe('b')
  })

  it('is the stored graph itself when a setting is changed and changed back', () => {
    const { read, edit } = setUp()

    edit.setConfig('b', { y: 3 })
    edit.setConfig('b', { y: 2 })

    expect(edit.graph.value).toBe(read.value)
  })

  it('is the stored graph itself when a stored node is deleted and a node of the same id and kind added', () => {
    const { read, edit } = setUp()

    edit.remove('c')
    edit.add('output')
    edit.rename('output', 'c')
    edit.connect('b', 'out', 'c')

    expect(edit.graph.value).toBe(read.value)
    expect(edit.origin('c')).toBe('c')
  })

  it('takes a node deleted and added again for a new node', () => {
    const { edit } = setUp()
    const id = edit.add('agent')

    edit.remove(id)
    const again = edit.add('agent')

    expect(again).toBe('agent')
    expect(edit.origin('agent')).toBeNull()
  })

  it('takes a stored node deleted and a node of its id added for an added node', () => {
    const { edit } = setUp()

    edit.remove('b')
    edit.add('agent')
    edit.rename('agent', 'b')

    expect(edit.origin('b')).toBeNull()
  })

  it('tells the stored id of a node through a rename and through two', () => {
    const { edit } = setUp()

    expect(edit.origin('b')).toBe('b')

    edit.rename('b', 'x')
    expect(edit.origin('x')).toBe('b')
    expect(edit.origin('b')).toBeNull()

    edit.rename('x', 'y')
    expect(edit.origin('y')).toBe('b')
    expect(edit.origin('x')).toBeNull()
  })

  it('tells nothing of an id the copy lacks, and of any id while nothing is stored', () => {
    const { edit } = setUp()
    const none = setUp(null)

    expect(edit.origin('zzz')).toBeNull()
    expect(none.edit.origin('a')).toBeNull()
  })




  it('drops every shape edit when the stored graph is another one', () => {
    const { read, edit } = setUp()

    edit.add('agent')
    edit.rename('b', 'x')
    const next = stored()
    read.value = next

    expect(edit.graph.value).toBe(next)
    expect(edit.isEdited.value).toBe(false)
    expect(edit.origin('x')).toBeNull()
    expect(edit.origin('b')).toBe('b')

    edit.add('agent')

    expect(ids(edit.graph.value)).toEqual(['a', 'b', 'c', 'agent'])
  })

  it('goes back to the stored graph on reset, whatever was edited', () => {
    const { read, edit } = setUp()

    edit.add('agent')
    edit.rename('b', 'x')
    edit.reset()

    expect(edit.graph.value).toBe(read.value)
    expect(edit.origin('b')).toBe('b')
  })

  it('never changes the stored graph', () => {
    const { read, edit } = setUp()
    const before = JSON.stringify(read.value)

    edit.add('agent')
    edit.rename('b', 'x')
    edit.connect('a', 'out', 'c')
    edit.remove('c')
    edit.setConfig('a', { q: 1 })

    expect(JSON.stringify(read.value)).toBe(before)
  })
})

describe('useEditedGraph, insert and disconnectAll', () => {
  const stored = (): Graph => ({
    nodes: [node('a', { model: 'm' }, 'trigger.chat'), node('b', { y: 2 }), node('c', {}, 'output')],
    edges: [
      { from: 'a', port: 'out', to: 'b' },
      { from: 'b', port: 'out', to: 'c' },
    ],
  })

  function setUp() {
    const read = shallowRef<Graph | null>(stored())

    return { read, edit: useEditedGraph(() => read.value, noForm) }
  }

  it('inserts nodes and edges last, each new node an added one', () => {
    // Fails without: the origins.set(…, null) of insert().
    const { edit } = setUp()

    edit.insert([node('b-2', { y: 2 })], [{ from: 'b-2', port: 'out', to: 'b-2' }])

    expect(edit.graph.value!.nodes.map((one) => one.id)).toEqual(['a', 'b', 'c', 'b-2'])
    expect(edit.graph.value!.edges).toHaveLength(3)
    expect(edit.isEdited.value).toBe(true)
    expect(edit.origin('b-2')).toBeNull()
    expect(edit.origin('b')).toBe('b')
  })

  it('does nothing for nothing to insert, and with nothing stored', () => {
    // Pin: without the empty list's guard of insert(), keep()'s sameGraph already drops an insert that adds nothing.
    const { edit, read } = setUp()

    edit.insert([], [])
    expect(edit.isEdited.value).toBe(false)

    read.value = null
    edit.insert([node('z')], [])
    expect(edit.graph.value).toBeNull()
  })

  it('takes every connection of a node away, and no node', () => {
    // Fails without: the keep() of disconnectAll().
    const { edit } = setUp()

    edit.disconnectAll(['b'])

    expect(edit.graph.value!.edges).toEqual([])
    expect(edit.graph.value!.nodes).toHaveLength(3)
    expect(edit.isEdited.value).toBe(true)
  })

  it('takes every connection of several nodes away in one edit: the copy is made once', () => {
    // Fails without: the one keep() of disconnectAll() (tried by hand with a keep() for each id: the copy is made twice). Each
    // keep() compares the whole graph with the stored one (sameGraph), so on a graph of 200 nodes one per id took 3.9 s.
    const read = shallowRef<Graph | null>({
      nodes: [...stored().nodes, node('d'), node('e')],
      edges: [...stored().edges, { from: 'd', port: 'out', to: 'e' }],
    })
    const several = useEditedGraph(() => read.value, noForm)
    const made: (Graph | null)[] = []
    watch(several.graph, (now) => made.push(now), { flush: 'sync' })

    several.disconnectAll(['a', 'd'])

    expect(several.graph.value!.edges).toEqual([{ from: 'b', port: 'out', to: 'c' }])
    expect(several.graph.value!.nodes).toHaveLength(5)
    expect(made).toHaveLength(1)
    expect(several.isEdited.value).toBe(true)
  })

  it('is no edit for several nodes with no connection: the graph is still the stored graph itself', () => {
    // Pin: without the identity check of disconnectAll(), keep()'s sameGraph already drops a graph that did not change.
    const { edit, read } = setUp()

    read.value = { nodes: [...stored().nodes, node('d'), node('e')], edges: stored().edges }
    edit.disconnectAll(['d', 'e'])

    expect(edit.isEdited.value).toBe(false)
    expect(edit.graph.value).toBe(read.value)
  })

  it('is no edit for a node with no connection', () => {
    // Pin: without the identity check of disconnectAll(), keep()'s sameGraph already drops a graph that did not change.
    const { edit, read } = setUp()

    read.value = { nodes: [...stored().nodes, node('d')], edges: stored().edges }
    edit.disconnectAll(['d'])

    expect(edit.isEdited.value).toBe(false)
    expect(edit.graph.value).toBe(read.value)
  })

  it('removes several nodes at once, each one gone from the origins', () => {
    // Fails without: the keep() and the origins.delete of removeMany().
    const { edit } = setUp()

    edit.removeMany(['a', 'c'])

    expect(edit.graph.value!.nodes.map((one) => one.id)).toEqual(['b'])
    expect(edit.graph.value!.edges).toEqual([])
    expect(edit.origin('a')).toBeNull()
    expect(edit.origin('b')).toBe('b')
    expect(edit.isEdited.value).toBe(true)
  })

  it('removes nothing for ids the graph lacks', () => {
    // Pin: without the identity check of removeMany(), keep()'s sameGraph already drops a graph that did not change.
    const { edit, read } = setUp()

    edit.removeMany(['zzz'])

    expect(edit.graph.value).toBe(read.value)
  })

  it('leaves the stored graph itself when an inserted node is removed again', () => {
    // Fails without: sameGraph through keep() once the inserted node is gone.
    const { edit, read } = setUp()

    edit.insert([node('b-2', { y: 2 })], [])
    edit.remove('b-2')

    expect(edit.graph.value).toBe(read.value)
    expect(edit.isEdited.value).toBe(false)
  })
})

describe('useEditedGraph, swaps and awkward ids', () => {
  const stored = (): Graph => ({
    nodes: [node('a', { p: 1 }), node('b', { q: 2 })],
    edges: [{ from: 'a', port: 'out', to: 'b' }],
  })

  function setUp(first: Graph = stored()) {
    const read = shallowRef<Graph | null>(first)

    return { read, edit: useEditedGraph(() => read.value, noForm) }
  }

  it('swaps two ids through a third name: each node keeps its origin, both are named, and swapping back is the stored graph itself', () => {
    const { read, edit } = setUp()

    expect(edit.rename('a', 'x')).toBeNull()
    expect(edit.rename('b', 'a')).toBeNull()
    expect(edit.rename('x', 'b')).toBeNull()

    expect(edit.origin('a')).toBe('b')
    expect(edit.origin('b')).toBe('a')
    expect(edit.isEdited.value).toBe(true)

    expect(edit.rename('a', 'x')).toBeNull()
    expect(edit.rename('b', 'a')).toBeNull()
    expect(edit.rename('x', 'b')).toBeNull()

    expect(edit.graph.value).toBe(read.value)
    expect(edit.origin('a')).toBe('a')
  })

  it('treats the ids __proto__, constructor and toString as any other', () => {
    const odd = {
      nodes: [node('__proto__', { p: 1 }), node('constructor')],
      edges: [{ from: '__proto__', port: 'out', to: 'constructor' }],
    }
    const { read, edit } = setUp(odd)

    expect(edit.origin('__proto__')).toBe('__proto__')
    expect(edit.origin('toString')).toBeNull()

    expect(edit.add('toString')).toBe('toString')
    expect(edit.origin('toString')).toBeNull()

    expect(edit.rename('toString', 'hasOwnProperty')).toBeNull()
    expect(edit.rename('constructor', 'toString')).toBeNull()
    expect(edit.origin('toString')).toBe('constructor')
    expect(edit.origin('constructor')).toBeNull()
    expect(edit.graph.value!.edges).toEqual([{ from: '__proto__', port: 'out', to: 'toString' }])

    edit.remove('hasOwnProperty')
    edit.rename('toString', 'constructor')

    expect(edit.graph.value).toBe(read.value)
    expect(Object.getPrototypeOf(edit.graph.value!.nodes[0]!)).toBe(Object.prototype)
  })
})

describe('snapshot and restore', () => {
  const stored = (): Graph => ({
    nodes: [node('a', { model: 'm' }), node('b', { y: 2 })],
    edges: [{ from: 'a', port: 'out', to: 'b' }],
  })

  function setUp() {
    const read = shallowRef<Graph | null>(stored())

    return { read, edit: useEditedGraph(() => read.value, noForm) }
  }

  it('is null while nothing is edited', () => {
    const { edit } = setUp()

    expect(edit.snapshot()).toBeNull()
  })

  it('is a copy whose graph is the edited graph after an edit', () => {
    const { edit } = setUp()

    edit.setConfig('a', { model: 'n' })

    // Fails without: snapshot() reading the held copy through copy().
    expect(edit.snapshot()).not.toBeNull()
    expect(edit.snapshot()!.graph).toBe(edit.graph.value)
  })

  it('puts the stored graph itself back with null', () => {
    const { read, edit } = setUp()

    edit.setConfig('a', { model: 'n' })
    edit.restore(null)

    // Fails without: restore() writing `held`.
    expect(edit.graph.value).toBe(read.value)
    expect(edit.isEdited.value).toBe(false)
  })

  it('puts back the very graph it handed out', () => {
    const { edit } = setUp()

    edit.setConfig('a', { model: 'n' })

    const copy = edit.snapshot()
    const graph = edit.graph.value

    edit.restore(null)

    expect(edit.graph.value).not.toBe(graph)

    edit.restore(copy)

    // Fails without: restore() writing `held`.
    expect(edit.graph.value).toBe(graph)
    expect(edit.isEdited.value).toBe(true)
  })

  it('is no copy once the stored graph is another one', () => {
    const { read, edit } = setUp()

    edit.setConfig('a', { model: 'n' })

    const copy = edit.snapshot()

    read.value = stored()
    edit.restore(copy)

    // Fails without: snapshot() and graph reading the copy through copy() (the stored graph it was made from).
    expect(edit.graph.value).toBe(read.value)
    expect(edit.snapshot()).toBeNull()
  })
})

describe('withoutAt', () => {
  it('takes the key at the path out, with each parent it empties, and answers the same object when nothing is there', () => {
    // Fails without: withoutAt() in edit.ts.
    const config = { a: 1, options: { output_config: { effort: 'high' } } }
    expect(withoutAt(config, ['options', 'output_config', 'effort'])).toEqual({ a: 1 })
    expect(withoutAt(config, ['options', 'reasoning', 'effort'])).toBe(config)
    expect(withoutAt({ options: { output_config: { effort: 'x', b: 2 } } }, ['options', 'output_config', 'effort'])).toEqual({ options: { output_config: { b: 2 } } })
  })
})
