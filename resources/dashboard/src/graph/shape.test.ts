import { describe, expect, it } from 'vitest'
import { cardLine, cardSize, drawable, edgeKey, handleId, handleOf, portOf, typeWords } from './shape'
import { node } from './testing'

describe('cardSize', () => {
  // Fails without: the card of a sub-flow left without its line until the check answers, so it jumps.
  it("counts a sub-flow's line and three ports, with or without a call", () => {
    const ports = ['out', 'failed', 'refused']

    expect(cardSize(node('a', ports, { type: 'subflow', config: {} })).height).toBe(152)
    const call = { node: 'a', flow: { slug: 'b', name: 'B' }, version: { number: 2, hash: 'abc' }, active: null, behind: false }

    expect(cardSize(node('a', ports, { type: 'subflow', config: { flow: 'b' }, call })).height).toBe(152)
  })

  it('is 240 wide, 56 high and 24 a port', () => {
    expect(cardSize(node('a', ['out']))).toEqual({ width: 240, height: 80 })
    expect(cardSize(node('a', ['declined', 'else', 'out']))).toEqual({ width: 240, height: 128 })
  })

  it('keeps one port row for a node with no port', () => {
    expect(cardSize(node('a', []))).toEqual({ width: 240, height: 80 })
  })

  it('adds the model line for a node that calls a model named in its config', () => {
    expect(cardSize(node('a', ['out'], { calls_model: true, config: { model: 'claude-haiku-5-5' } }))).toEqual({ width: 240, height: 104 })
  })

  it('adds the same line for a node of a type not registered here', () => {
    expect(cardSize(node('a', ['out'], { known: false, trigger: null, calls_model: null })).height).toBe(104)
  })

  it('adds no model line when the model is not a string, or the node calls none', () => {
    expect(cardSize(node('a', ['out'], { calls_model: true, config: { model: ['x'] } })).height).toBe(80)
    expect(cardSize(node('a', ['out'], { calls_model: true })).height).toBe(80)
    expect(cardSize(node('a', ['out'], { calls_model: false, config: { model: 'm' } })).height).toBe(80)
    expect(cardSize(node('a', ['out'], { calls_model: null, config: { model: 'm' } })).height).toBe(80)
  })
})

describe('cardLine', () => {
  const trigger = (type: string, config: Record<string, unknown>) => node('t', ['out'], { type, trigger: true, config })

  // Fails without: a mail trigger's card says nothing of the mailbox, or no `Not set` where none is chosen.
  it("names the mailbox on a mail trigger's card", () => {
    expect(cardLine(trigger('trigger.mail', { mailbox: 'support', when: [] }))).toBe('support')
    expect(cardLine(trigger('trigger.mail', { mailbox: '' }))).toBe('Not set')
  })

  // Fails without: a record trigger's card says nothing of the record and the events it listens to.
  it('says the record and its events on a record trigger, and the record alone when no event is ticked', () => {
    expect(cardLine(trigger('trigger.record', { record: 'orders', on: ['created', 'updated'] }))).toBe('orders: created, updated')
    expect(cardLine(trigger('trigger.record', { record: 'orders', on: [] }))).toBe('orders')
    expect(cardLine(trigger('trigger.record', { record: 'orders' }))).toBe('orders')
  })

  // Fails without: a trigger with nothing chosen draws no line, so its card does not say it is not set.
  it('says Not set for a record or an event trigger that names nothing', () => {
    expect(cardLine(trigger('trigger.record', { on: ['created'] }))).toBe('Not set')
    expect(cardLine(trigger('trigger.record', { record: '' }))).toBe('Not set')
    expect(cardLine(trigger('trigger.event', {}))).toBe('Not set')
    expect(cardLine(trigger('trigger.event', { event: 4 }))).toBe('Not set')
  })

  // Fails without: a Transform's card naming its values in order, and no line where none has a name or can be read.
  it("names a Transform's values on its card", () => {
    const transform = (values: unknown) => node('t', ['out'], { type: 'transform', config: { values } })
    const named = ['titles', 'count', '', 'headline', 'language'].map((name) => ({ name, from: '' }))

    expect(cardLine(transform(named))).toBe('titles, count, headline, language')
    const silent = [[], undefined, { titles: 'x' }].map((values) => cardLine(transform(values)))

    expect(silent).toEqual([null, null, null])
  })

  // Fails without: a loop's card saying the list it repeats for, and no line where none is chosen.
  it("says the list on a loop's card", () => {
    const loop = (config: Record<string, unknown>) => cardLine(node('t', ['each', 'done'], { type: 'foreach', config }))

    expect(loop({ list: 'nodes.pick_news.structured.stories' })).toBe('pick_news › structured › stories')
    expect([loop({}), loop({ list: '' }), loop({ list: ['a'] })]).toEqual([null, null, null])
  })

  // Fails without: an event trigger's card does not name its event.
  it("says an event trigger's event", () => {
    expect(cardLine(trigger('trigger.event', { event: 'order-paid' }))).toBe('order-paid')
  })

  // Fails without: listensTo() reading a flow trigger's flow and endings, in the order a version stores them, and "Not set" with no flow.
  it("says a flow trigger's flow and its endings in the one order, and Not set with no flow", () => {
    expect(cardLine(trigger('trigger.flow', { flow: 'order-follow-up', on: ['failed', 'done'] }))).toBe('order-follow-up: done, failed')
    expect(cardLine(trigger('trigger.flow', { on: ['done'] }))).toBe('Not set')
  })

  // Fails without: a type not registered here loses its line to the trigger's, or another type gains one.
  it('keeps "not registered here" first and the other types as they were', () => {
    expect(cardLine(node('t', ['out'], { type: 'trigger.record', known: false, trigger: null, calls_model: null, config: { record: 'orders' } }))).toBe('not registered here')
    expect(cardLine(trigger('trigger.webhook', { record: 'orders' }))).toBeNull()
    expect(cardLine(node('a', ['out'], { calls_model: true, config: { model: 'm' } }))).toBe('m')
  })

  // Fails without: a trigger's line is drawn but its card is not made taller, so the ports run into the card's edge.
  it('makes the card of a trigger with a line one line taller', () => {
    expect(cardSize(trigger('trigger.record', { record: 'orders', on: ['created'] })).height).toBe(104)
    expect(cardSize(trigger('trigger.event', {})).height).toBe(104)
  })
})

describe('drawable', () => {
  it('drops an edge whose end is not a node', () => {
    const drawn = drawable({
      nodes: [node('a'), node('b')],
      edges: [
        { from: 'a', port: 'out', to: 'b' },
        { from: 'a', port: 'out', to: 'gone' },
        { from: 'gone', port: 'out', to: 'b' },
      ],
    })

    expect(drawn.edges).toEqual([{ from: 'a', port: 'out', to: 'b' }])
    expect(drawn.nodes.map((n) => n.id)).toEqual(['a', 'b'])
  })

  it('adds a port the node does not list, after the listed ones and sorted', () => {
    const drawn = drawable({
      nodes: [node('a', ['out', 'else']), node('b')],
      edges: [
        { from: 'a', port: 'zeta', to: 'b' },
        { from: 'a', port: 'beta', to: 'b' },
        { from: 'a', port: 'out', to: 'b' },
      ],
    })

    expect(drawn.nodes[0]?.ports).toEqual(['out', 'else', 'beta', 'zeta'])
    expect(drawn.edges).toHaveLength(3)
  })

  it('draws both edges that leave one port, and one of two that are the same', () => {
    const drawn = drawable({
      nodes: [node('a'), node('b'), node('c')],
      edges: [
        { from: 'a', port: 'out', to: 'b' },
        { from: 'a', port: 'out', to: 'c' },
        { from: 'a', port: 'out', to: 'b' },
      ],
    })

    expect(drawn.edges).toEqual([
      { from: 'a', port: 'out', to: 'b' },
      { from: 'a', port: 'out', to: 'c' },
    ])
  })

  it('gives the same graph when applied twice', () => {
    const once = drawable({
      nodes: [node('a', ['out']), node('b', [])],
      edges: [
        { from: 'a', port: 'late', to: 'b' },
        { from: 'a', port: 'out', to: 'b' },
        { from: 'a', port: 'out', to: 'gone' },
        { from: 'a', port: 'out', to: 'b' },
      ],
    })

    expect(drawable(once)).toEqual(once)
  })

  it('leaves the given graph as it was', () => {
    const a = node('a', [])
    drawable({ nodes: [a, node('b')], edges: [{ from: 'a', port: 'out', to: 'b' }] })

    expect(a.ports).toEqual([])
  })
})

describe('handleOf', () => {
  it('names a port by its place among the drawn node\'s ports, never by its stored name', () => {
    const drawn = node('a', ['not hidden', 'say "hi"', '</script>', 'out'])

    expect(handleOf(drawn, 'not hidden')).toBe('p0')
    expect(handleOf(drawn, 'say "hi"')).toBe('p1')
    expect(handleOf(drawn, '</script>')).toBe('p2')
    expect(handleOf(drawn, 'out')).toBe('p3')
  })

  it('names a port that drawable added after the listed ones', () => {
    const drawn = drawable({ nodes: [node('a', ['out']), node('b')], edges: [{ from: 'a', port: 'late one', to: 'b' }] }).nodes[0]!

    expect(handleOf(drawn, 'late one')).toBe('p1')
  })

  it('is null for a port the node does not have, so no edge leaves from a handle that is not drawn', () => {
    expect(handleOf(node('a', ['out']), 'gone')).toBeNull()
    expect(handleOf(node('a', []), 'out')).toBeNull()
    expect(handleOf(node('a', ['out']), 'constructor')).toBeNull()
  })

  it('is the id the card gives the port\'s row', () => {
    expect(handleId(0)).toBe('p0')
    expect(handleId(12)).toBe('p12')
  })
})

describe('portOf', () => {
  it('turns a handle\'s id back into the port of the row it names', () => {
    const drawn = node('a', ['not hidden', 'say "hi"', 'out'])

    expect(portOf(drawn, 'p0')).toBe('not hidden')
    expect(portOf(drawn, 'p1')).toBe('say "hi"')
    expect(portOf(drawn, 'p2')).toBe('out')
  })

  it('is the inverse of handleOf for every port, a port added by drawable included', () => {
    const drawn = drawable({ nodes: [node('a', ['out']), node('b')], edges: [{ from: 'a', port: 'late one', to: 'b' }] }).nodes[0]!

    for (const port of drawn.ports) {
      expect(portOf(drawn, handleOf(drawn, port)!)).toBe(port)
    }
  })

  it('names the eleventh row p10 and not p1, and two ports of one name each by their own row', () => {
    const many = node('a', Array.from({ length: 11 }, (_, i) => `port ${i}`))

    expect(portOf(many, 'p1')).toBe('port 1')
    expect(portOf(many, 'p10')).toBe('port 10')
    expect(portOf(many, 'p11')).toBeNull()

    const twin = node('a', ['out', 'out'])

    expect(portOf(twin, 'p0')).toBe('out')
    expect(portOf(twin, 'p1')).toBe('out')
    expect(portOf(twin, 'p2')).toBeNull()
  })

  it('is null for an id of another shape, for a row the node does not have, and for no id', () => {
    const drawn = node('a', ['out', 'else'])

    for (const id of ['p2', 'p99', 'p-1', 'p01', 'p1.5', 'p', '1', 'P0', ' p0', 'p0 ', 'constructor', '__proto__', '', 'target']) {
      expect(portOf(drawn, id), id).toBeNull()
    }

    expect(portOf(drawn, null)).toBeNull()
    expect(portOf(drawn, undefined)).toBeNull()
    expect(portOf(node('a', []), 'p0')).toBeNull()
  })
})

describe('edgeKey', () => {
  it('joins the three parts with NUL, so no id or port can stand for another', () => {
    expect(edgeKey({ from: 'a', port: 'out', to: 'b' })).toBe('a\u0000out\u0000b')
    expect(edgeKey({ from: 'a b', port: 'c', to: 'd' })).not.toBe(edgeKey({ from: 'a', port: 'b c', to: 'd' }))
  })
})

describe('typeWords', () => {
  it('words the built-in types', () => {
    expect(typeWords('trigger.chat')).toBe('Chat trigger')
    expect(typeWords('trigger.manual')).toBe('Manual trigger')
    expect(typeWords('trigger.schedule')).toBe('Schedule trigger')
    expect(typeWords('trigger.webhook')).toBe('Webhook trigger')
    expect(typeWords('agent')).toBe('Agent')
    expect(typeWords('classify')).toBe('Classify')
    expect(typeWords('condition')).toBe('Condition')
    expect(typeWords('guard')).toBe('Guard')
    expect(typeWords('judge')).toBe('Judge')
    expect(typeWords('tool')).toBe('Tool')
    expect(typeWords('output')).toBe('Output')
  })

  it('shows any other type as stored', () => {
    expect(typeWords('acme.state')).toBe('acme.state')
    expect(typeWords('Agent')).toBe('Agent')
    expect(typeWords('constructor')).toBe('constructor')
    expect(typeWords('')).toBe('')
  })
})
