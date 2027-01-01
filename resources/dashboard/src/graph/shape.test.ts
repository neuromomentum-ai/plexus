import { describe, expect, it } from 'vitest'
import {
  addedCardSize, CARD_BASE, CARD_BORDER, CARD_LINE, CARD_PORT_ROW, CARD_PORTS_PADDING, CARD_WIDTH, cardSize, drawable, edgeKey, handleId, handleOf, portOf, portRowY, typeWords,
} from './shape'
import { node } from './testing'

describe('cardSize', () => {
  // Fails without: a card's height counted from its lines: 56, 24 a line, 24 a port.
  it('sizes a card by its lines and its ports', () => {
    const agent = { type: 'agent', known: true, calls_model: true, call: undefined }

    expect(cardSize({ ...agent, config: { instructions: 'Write.', tools: ['search'] }, ports: ['out'] }).height).toBe(56 + 3 * 24 + 24)
    expect(cardSize({ ...agent, config: {}, ports: ['out', 'error'] }).height).toBe(56 + 2 * 24 + 2 * 24)
    expect(cardSize({ type: 'output', known: true, calls_model: false, call: undefined, config: {}, ports: [] }).height).toBe(56 + 24)
    expect(addedCardSize('agent', {})).toEqual({ width: CARD_WIDTH, height: 56 + 2 * 24 + 24 })
  })

  // Fails without: the height of a port's row read from the one formula.
  it('says where a port row stands', () => {
    const node = { type: 'agent', known: true, calls_model: true, call: undefined, config: {}, ports: ['out', 'error'] }

    expect(portRowY(node, 1)).toBe(CARD_BASE - CARD_PORTS_PADDING + 2 * CARD_LINE + CARD_PORT_ROW + CARD_PORT_ROW / 2 - CARD_BORDER)
  })

  // Fails without: the card of a sub-flow left without its line until the check answers, so it jumps.
  it("counts a sub-flow's line and three ports, with or without a call", () => {
    const ports = ['out', 'failed', 'refused']

    expect(cardSize(node('a', ports, { type: 'subflow', config: {} })).height).toBe(152)
    const call = { node: 'a', flow: { slug: 'b', name: 'B' }, version: { number: 2, hash: 'abc' }, active: null, behind: false }

    expect(cardSize(node('a', ports, { type: 'subflow', config: { flow: 'b' }, call })).height).toBe(152)
  })

  it('is 240 wide, 56 high and 24 a port', () => {
    expect(cardSize(node('a', ['out']))).toEqual({ width: 240, height: 128 })
    expect(cardSize(node('a', ['declined', 'else', 'out']))).toEqual({ width: 240, height: 176 })
  })

  it('keeps one port row for a node with no port', () => {
    expect(cardSize(node('a', []))).toEqual({ width: 240, height: 128 })
  })

  it('gives a node of a type not registered here the one line', () => {
    expect(cardSize(node('a', ['out'], { known: false, trigger: null, calls_model: null })).height).toBe(104)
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
