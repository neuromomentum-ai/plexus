import { beforeEach, describe, expect, it, vi } from 'vitest'
import type { Graph } from './edit'
import { CLIP_KEY, clipFrom, clipOf, type Clip } from './clipboard'
import { edge, modelNode, nodeOfType, source } from './testing'

const graph = (): Graph => ({
  nodes: [modelNode('start', { trigger: true }), modelNode('check', { reads: ['input.text'], problems: ['wrong'] }), modelNode('decide', { ports: ['loop', 'out'] }), modelNode('route'), modelNode('outside')],
  edges: [edge('start', 'out', 'check'), edge('check', 'out', 'decide'), edge('decide', 'out', 'route'), edge('route', 'out', 'outside'), edge('decide', 'loop', 'decide')],
})

const places = { start: { x: 0, y: 0 }, check: { x: 300, y: 100 }, decide: { x: 600, y: 60 }, route: { x: 900, y: 200 }, outside: { x: 1200, y: 0 } }

// eslint-disable-next-line @typescript-eslint/no-explicit-any -- the refused cases break a clip in ways no type allows
type Stored = Record<string, any>

/** A clip that is valid, as the JSON of a storage gives it back. */
const stored = (): Stored => JSON.parse(JSON.stringify(clipOf(graph(), ['check', 'decide', 'route'], places, source)))

describe('clipOf', () => {
  // Fails without: the call of the stored version carried to the clip, so a pasted node says a version it was not made with.
  it("leaves a node's call behind", () => {
    const copied = clipOf({ nodes: [nodeOfType('note', 'subflow', { call: { node: 'note', flow: null, version: null, active: null, behind: false } })], edges: [] }, ['note'], {}, source)!

    expect('call' in copied.nodes[0]!).toBe(false)
  })

  it('holds the nodes asked for, in the order given, with the connections among them and none out of them', () => {
    // Fails without: the walk over `ids` and the `both ends copied` filter of the edges in clipOf().
    const clip = clipOf(graph(), ['route', 'check', 'decide'], places, source)!

    expect(clip.nodes.map((one) => one.id)).toEqual(['route', 'check', 'decide'])
    expect(clip.edges).toEqual([edge('check', 'out', 'decide'), edge('decide', 'out', 'route'), edge('decide', 'loop', 'decide')])
    expect(clip).toMatchObject({ plexus: 'nodes', v: 1, source })
  })

  it('puts each node at its place less the top-left corner of the copied places', () => {
    // Fails without: the subtraction of the corner in clipOf().
    const clip = clipOf(graph(), ['check', 'decide', 'route'], places, source)!

    expect(clip.nodes.map((one) => one.at)).toEqual([{ x: 0, y: 40 }, { x: 300, y: 0 }, { x: 600, y: 140 }])
  })

  it('gives a node with no place the origin, and keeps it out of the corner', () => {
    // Fails without: the origin for a node with no place in clipOf().
    const clip = clipOf(graph(), ['check', 'decide'], { decide: { x: 50, y: 70 } }, source)!

    expect(clip.nodes.map((one) => one.at)).toEqual([{ x: 0, y: 0 }, { x: 0, y: 0 }])
  })

  it('ignores an id the graph lacks and an id given twice', () => {
    // Fails without: the lookup of each id in the graph and the once-each check in clipOf().
    const clip = clipOf(graph(), ['nobody', 'check', 'check'], places, source)!

    expect(clip.nodes.map((one) => one.id)).toEqual(['check'])
  })

  it('is null when no id is found', () => {
    // Fails without: the null for no node in clipOf().
    expect(clipOf(graph(), ['nobody'], places, source)).toBeNull()
    expect(clipOf(graph(), [], places, source)).toBeNull()
  })

  it('keeps a trigger in the clip, with its connections to the others', () => {
    // Fails without: nothing, the trigger is only left out by the paste. A pin: clipOf() has no trigger branch.
    const clip = clipOf(graph(), ['start', 'check'], places, source)!

    expect(clip.nodes.map((one) => one.id)).toEqual(['start', 'check'])
    expect(clip.edges).toEqual([edge('start', 'out', 'check')])
  })

  it('leaves out what a check found, and holds copies of the settings, ports and reads', () => {
    // Fails without: the `problems` drop and the copies of config, ports and reads in clipOf().
    const original = graph()
    const clip = clipOf(original, ['check'], places, source)!
    const held = clip.nodes[0]!

    expect('problems' in held).toBe(false)
    expect(held.config).toEqual(original.nodes[1]!.config)
    expect(held.config).not.toBe(original.nodes[1]!.config)
    expect(held.ports).not.toBe(original.nodes[1]!.ports)
    expect(held.reads).not.toBe(original.nodes[1]!.reads)
  })

  it('holds a node named __proto__ at its own place', () => {
    // Fails without: the own-property read of the place in clipOf().
    const clip = clipOf({ nodes: [modelNode('__proto__'), modelNode('b')], edges: [] }, ['__proto__', 'b'], Object.fromEntries([['b', { x: 10, y: 10 }], ['__proto__', { x: 30, y: 50 }]]), source)!

    expect(clip.nodes.map((one) => one.at)).toEqual([{ x: 20, y: 40 }, { x: 0, y: 0 }])
  })
})

describe('clipFrom', () => {
  it('reads back what clipOf made, after a trip through JSON', () => {
    // Fails without: clipFrom() reading the fields of a clip.
    const clip = clipOf(graph(), ['start', 'check', 'decide'], places, source)!

    expect(clipFrom(JSON.parse(JSON.stringify(clip)))).toEqual(clip)
  })

  const refused: [string, (clip: Stored) => void][] = [
    ['a mark that is not nodes', (clip) => { clip.plexus = 'node' }],
    ['no mark', (clip) => { delete clip.plexus }],
    ['another version', (clip) => { clip.v = 2 }],
    ['a version that is a string', (clip) => { clip.v = '1' }],
    ['no source', (clip) => { delete clip.source }],
    ['a flow slug that is not a string', (clip) => { clip.source.flow.slug = 3 }],
    ['a flow name that is not a string', (clip) => { clip.source.flow.name = null }],
    ['a version id that is not whole', (clip) => { clip.source.version.id = 1.5 }],
    ['a version number that is a string', (clip) => { clip.source.version.number = '2' }],
    ['no nodes', (clip) => { clip.nodes = []; clip.edges = [] }],
    ['nodes that are not a list', (clip) => { clip.nodes = {} }],
    ['a node that is not an object', (clip) => { clip.nodes[0] = 'check' }],
    ['a node that is null', (clip) => { clip.nodes[0] = null }],
    // The connections are cleared where an id is spoiled, so that the id's own check is what refuses.
    ['an id the engine refuses', (clip) => { clip.nodes[0].id = 'a.b'; clip.edges = [] }],
    ['an id that is not a string', (clip) => { clip.nodes[0].id = 4; clip.edges = [] }],
    ['an empty id', (clip) => { clip.nodes[0].id = ''; clip.edges = [] }],
    ['two nodes of one id', (clip) => { clip.nodes[1].id = clip.nodes[0].id; clip.edges = [] }],
    ['a type that is not a string', (clip) => { clip.nodes[0].type = 1 }],
    ['a known that is not a boolean', (clip) => { clip.nodes[0].known = 'yes' }],
    ['a trigger that is a string', (clip) => { clip.nodes[0].trigger = 'no' }],
    ['no trigger', (clip) => { delete clip.nodes[0].trigger }],
    ['a calls_model that is a number', (clip) => { clip.nodes[0].calls_model = 0 }],
    ['ports that are not a list', (clip) => { clip.nodes[0].ports = 'out' }],
    ['a port that is not a string', (clip) => { clip.nodes[0].ports = ['out', 1] }],
    ['reads that are not a list', (clip) => { clip.nodes[0].reads = 'input.text' }],
    ['reads that are null', (clip) => { clip.nodes[0].reads = null }],
    ['a read that is not a string', (clip) => { clip.nodes[0].reads = [1] }],
    ['a config that is a list', (clip) => { clip.nodes[0].config = [] }],
    ['a config that is null', (clip) => { clip.nodes[0].config = null }],
    ['no config', (clip) => { delete clip.nodes[0].config }],
    ['no place', (clip) => { delete clip.nodes[0].at }],
    ['a place that is not a number', (clip) => { clip.nodes[0].at.x = '1' }],
    ['a place that is null', (clip) => { clip.nodes[0].at.y = null }],
    ['edges that are not a list', (clip) => { clip.edges = {} }],
    ['an edge that is not an object', (clip) => { clip.edges[0] = 'x' }],
    ['an edge with no port', (clip) => { delete clip.edges[0].port }],
    ['an edge whose from is not a string', (clip) => { clip.edges[0].from = 1 }],
    ['an edge from a node outside the copy', (clip) => { clip.edges[0].from = 'outside' }],
    ['an edge to a node outside the copy', (clip) => { clip.edges[0].to = 'outside' }],
  ]

  it.each(refused)('is null for %s', (_name, spoil) => {
    // Fails without: the check the case spoils, in clipFrom().
    const clip = stored()

    spoil(clip)

    expect(clipFrom(clip)).toBeNull()
  })

  it.each([[null], [undefined], ['text'], [3], [[]], [true]])('is null for %j, which is not an object', (value) => {
    // Fails without: the object check at the top of clipFrom().
    expect(clipFrom(value)).toBeNull()
  })

  it('accepts a trigger of null, a type that is not known, and no reads', () => {
    // Fails without: clipFrom() taking `null` for trigger and calls_model, and `reads` as optional.
    const clip = stored()

    Object.assign(clip.nodes[0], { known: false, trigger: null, calls_model: null })
    delete clip.nodes[0].reads

    expect(clipFrom(clip)!.nodes[0]).toMatchObject({ known: false, trigger: null, calls_model: null })
    expect('reads' in clipFrom(clip)!.nodes[0]!).toBe(false)
  })

  it('drops a key the clip and a node have beyond its own', () => {
    // Fails without: clipFrom() building its answer from the fields it read.
    const clip = stored()

    clip.extra = 1
    clip.source.extra = 1
    clip.nodes[0].extra = 1
    clip.nodes[0].problems = ['wrong']
    clip.edges[0].extra = 1

    const read = clipFrom(clip)!

    expect(read).toEqual(stored())
    expect('extra' in read).toBe(false)
    expect('problems' in read.nodes[0]!).toBe(false)
  })

  it('answers an object that is not the parsed one', () => {
    // Fails without: the copies of the nodes, the edges and the config in clipFrom().
    const clip = stored()
    const read = clipFrom(clip)!

    expect(read).not.toBe(clip)
    expect(read.nodes[0]).not.toBe(clip.nodes[0])
    expect(read.nodes[0]!.config).not.toBe(clip.nodes[0].config)
    expect(read.edges[0]).not.toBe(clip.edges[0])
  })

  it('reads a node named __proto__ whose settings hold a __proto__ key, and pollutes nothing', () => {
    // Fails without: nothing in particular. A pin: it holds the answer built by field, not by assignment on a plain object.
    const json = '{"plexus":"nodes","v":1,"source":{"flow":{"slug":"s","name":"n"},"version":{"id":1,"number":1}},"nodes":[{"id":"__proto__","type":"agent","known":true,"trigger":false,"calls_model":true,"ports":["out"],"config":{"__proto__":{"polluted":true},"model":"m"},"at":{"x":0,"y":0}}],"edges":[{"from":"__proto__","port":"out","to":"__proto__"}]}'
    const read = clipFrom(JSON.parse(json))!

    expect(read.nodes.map((one) => one.id)).toEqual(['__proto__'])
    expect(Object.hasOwn(read.nodes[0]!.config, '__proto__')).toBe(true)
    expect(read.nodes[0]!.config.model).toBe('m')
    expect(read.edges).toEqual([edge('__proto__', 'out', '__proto__')])
    expect(({} as Record<string, unknown>).polluted).toBeUndefined()
    expect(Object.getPrototypeOf(read.nodes[0]!.config)).toBe(Object.prototype)
  })
})

describe('useClipboard', () => {
  /** A storage held in an object, with each call that may fail made to. */
  function fake(held: Record<string, string> = {}, failing: { get?: boolean; set?: boolean; remove?: boolean } = {}): Storage {
    return {
      getItem: (key: string) => {
        if (failing.get === true) {
          throw new Error('blocked')
        }

        return held[key] ?? null
      },
      setItem: (key: string, value: string) => {
        if (failing.set === true) {
          throw new Error('full')
        }

        held[key] = value
      },
      removeItem: (key: string) => {
        if (failing.remove === true) {
          throw new Error('blocked')
        }

        delete held[key]
      },
    } as unknown as Storage
  }

  const clip = (): Clip => clipOf(graph(), ['check', 'decide'], places, source)!
  let use: typeof import('./clipboard').useClipboard

  beforeEach(async () => {
    // The module's memory lives as long as the module: each test gets its own.
    vi.resetModules()
    use = (await import('./clipboard')).useClipboard
  })

  it('reads at setup what the storage holds', () => {
    // Fails without: the read of the storage at setup in useClipboard().
    const held = { [CLIP_KEY]: JSON.stringify(clip()) }

    expect(use(() => fake(held)).clip.value).toEqual(clip())
  })

  it('is null at setup with nothing stored', () => {
    // A pin: the null of a clipboard nobody wrote to.
    expect(use(() => fake()).clip.value).toBeNull()
  })

  it('writes the clip as JSON under the one key when it is copied', () => {
    // Fails without: the setItem of copy() in useClipboard().
    const held: Record<string, string> = {}
    const board = use(() => fake(held))

    board.copy(clip())

    expect(board.clip.value).toEqual(clip())
    expect(Object.keys(held)).toEqual([CLIP_KEY])
    expect(JSON.parse(held[CLIP_KEY]!)).toEqual(JSON.parse(JSON.stringify(clip())))
  })

  it('keeps the clip in memory when the write throws, and says nothing', () => {
    // Fails without: the catch around setItem, and the memory kept by copy(), in useClipboard().
    const board = use(() => fake({}, { set: true }))

    expect(() => board.copy(clip())).not.toThrow()
    expect(board.clip.value).toEqual(clip())
    expect(use(() => fake({}, { get: true })).clip.value).toEqual(clip())
  })

  it('does not bring an older stored clip back at the next reading when the write was refused', () => {
    // Fails without: the removeItem of the stored key when setItem throws, in copy() of useClipboard().
    const older = clipOf(graph(), ['route'], places, source)!
    const held = { [CLIP_KEY]: JSON.stringify(older) }
    const storage = fake(held, { set: true })

    use(() => storage).copy(clip())

    expect(use(() => storage).clip.value).toEqual(clip())
  })

  it('swallows a removal that is refused too, and keeps the clip in memory', () => {
    // Fails without: the try around removeItem in copy() of useClipboard().
    const held = { [CLIP_KEY]: JSON.stringify(clipOf(graph(), ['route'], places, source)) }
    const board = use(() => fake(held, { set: true, remove: true }))

    expect(() => board.copy(clip())).not.toThrow()
    expect(board.clip.value).toEqual(clip())
  })

  it('falls back to memory when the storage cannot be read, and when what it holds is not a clip', () => {
    // Fails without: the catch around the read, and the fallback to the memory, in useClipboard().
    use(() => fake()).copy(clip())

    expect(use(() => fake({}, { get: true })).clip.value).toEqual(clip())
    expect(use(() => fake({ [CLIP_KEY]: 'not json {' })).clip.value).toEqual(clip())
    expect(use(() => fake({ [CLIP_KEY]: '{"plexus":"nodes"}' })).clip.value).toEqual(clip())
    expect(use(() => fake()).clip.value).toEqual(clip())
  })

  it('reads garbage as null when nothing was copied in this page', () => {
    // Fails without: clipFrom()'s refusal of a value that is not a clip, in the setup read.
    expect(use(() => fake({ [CLIP_KEY]: 'not json {' })).clip.value).toBeNull()
    expect(use(() => fake({ [CLIP_KEY]: '[]' })).clip.value).toBeNull()
  })

  it('reads the storage as a clip over the memory when it holds one', () => {
    // Fails without: the storage read before the memory in useClipboard().
    use(() => fake()).copy(clip())
    const other = clipOf(graph(), ['route'], places, source)!

    expect(use(() => fake({ [CLIP_KEY]: JSON.stringify(other) })).clip.value).toEqual(other)
  })

  it('is null when the accessor of the storage itself throws, with nothing copied', () => {
    // Fails without: the accessor being called inside the try in useClipboard().
    const blocked = (): Storage => {
      throw new Error('blocked')
    }
    const board = use(blocked)

    expect(board.clip.value).toBeNull()
    expect(() => board.copy(clip())).not.toThrow()
    expect(board.clip.value).toEqual(clip())
  })
})
