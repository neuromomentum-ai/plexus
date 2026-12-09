import { describe, expect, it } from 'vitest'
import type { GraphEdge, GraphNode } from '../types'
import { dropOn, leadsAlready } from './connectTarget'

function node(id: string): GraphNode {
  return { id, type: 'agent', known: true, trigger: false, calls_model: false, ports: ['yes', 'no'], config: {} }
}

/** `route` and the nodes its ports may lead to, with the connections given. */
const graphOf = (edges: GraphEdge[]) => ({ nodes: ['route', 'answered', 'declined'].map(node), edges })

describe('leadsAlready', () => {
  it('holds a port whose one connection leads to the node', () => {
    // Fails without: the return of leadsAlready() (watched failing as `false`); either of its two readings alone holds this.
    expect(leadsAlready(graphOf([{ from: 'route', port: 'yes', to: 'answered' }]), 'route', 'yes', 'answered')).toBe(true)
  })

  it('does not hold a port that leads elsewhere, or nowhere, or that another port of the node leads there', () => {
    // A pin: a graph that `connected()` changes is never "already".
    expect(leadsAlready(graphOf([{ from: 'route', port: 'yes', to: 'declined' }]), 'route', 'yes', 'answered')).toBe(false)
    expect(leadsAlready(graphOf([]), 'route', 'yes', 'answered')).toBe(false)
    expect(leadsAlready(graphOf([{ from: 'route', port: 'no', to: 'answered' }]), 'route', 'yes', 'answered')).toBe(false)
  })

  it('does not hold a port with several connections, one of them to the node: letting go there drops the others', () => {
    // A pin: the rule is `connected()`'s own, which keeps one connection of the port.
    const edges = [
      { from: 'route', port: 'yes', to: 'answered' },
      { from: 'route', port: 'yes', to: 'declined' },
    ]

    expect(leadsAlready(graphOf(edges), 'route', 'yes', 'answered')).toBe(false)
  })

  it('holds a port with the same connection stored twice: letting go there leaves the same graph', () => {
    // Fails without: `sameGraph()` of the graph and the one `connected()` makes, in leadsAlready() (tried by hand).
    const edges = [
      { from: 'route', port: 'yes', to: 'answered' },
      { from: 'route', port: 'yes', to: 'answered' },
    ]

    expect(leadsAlready(graphOf(edges), 'route', 'yes', 'answered')).toBe(true)
  })
})

describe('dropOn', () => {
  it('takes another node', () => {
    // Fails without: the final `valid` of dropOn().
    expect(dropOn('route', { id: 'declined', trigger: false })).toBe('valid')
  })

  it('refuses a trigger', () => {
    // Fails without: the trigger branch of dropOn().
    expect(dropOn('route', { id: 'start', trigger: true })).toBe('trigger')
  })

  it("refuses the port's own node", () => {
    // Fails without: the own branch of dropOn().
    expect(dropOn('route', { id: 'route', trigger: false })).toBe('own')
  })

  it('calls a trigger dragged onto itself its own node, not a trigger', () => {
    // Fails without: the own branch ahead of the trigger branch in dropOn().
    expect(dropOn('start', { id: 'start', trigger: true })).toBe('own')
  })

  it('takes a node whose type is not known here, as any other', () => {
    // A pin: only `trigger === true` refuses, so null and false are both valid.
    expect(dropOn('route', { id: 'mystery', trigger: null })).toBe('valid')
    expect(dropOn('route', { id: 'plain', trigger: false })).toBe('valid')
  })
})
