import { describe, expect, it } from 'vitest'
import { route } from './route'

const nodes = [{ id: 'answered' }, { id: 'decide' }, { id: 'declined' }, { id: 'route' }, { id: 'start' }]
const edges = [
  { from: 'decide', port: 'out', to: 'route' },
  { from: 'route', port: 'declined', to: 'declined' },
  { from: 'route', port: 'else', to: 'answered' },
  { from: 'start', port: 'out', to: 'decide' },
]

describe('route', () => {
  it('lights the four nodes and three edges of a run of four steps', () => {
    const lit = route(
      [
        { node_id: 'start', port: 'out' },
        { node_id: 'decide', port: 'out' },
        { node_id: 'route', port: 'else' },
        { node_id: 'answered', port: null },
      ],
      edges,
      nodes,
    )

    expect([...lit.nodes].sort()).toEqual(['answered', 'decide', 'route', 'start'])
    expect([...lit.edges].sort()).toEqual(['decide\u0000out\u0000route', 'route\u0000else\u0000answered', 'start\u0000out\u0000decide'])
  })

  it('lights the node of a step by a port the graph has no edge for, and no edge', () => {
    const lit = route(
      [
        { node_id: 'route', port: 'nowhere' },
        { node_id: 'answered', port: null },
      ],
      edges,
      nodes,
    )

    expect([...lit.nodes].sort()).toEqual(['answered', 'route'])
    expect(lit.edges.size).toBe(0)
  })

  it('ignores a step naming a node the graph does not have', () => {
    const lit = route(
      [
        { node_id: 'start', port: 'out' },
        { node_id: 'ghost', port: 'out' },
        { node_id: 'route', port: null },
      ],
      [...edges, { from: 'ghost', port: 'out', to: 'route' }],
      nodes,
    )

    expect([...lit.nodes].sort()).toEqual(['route', 'start'])
    expect(lit.edges.size).toBe(0)
  })

  it('lights nothing for no steps', () => {
    const lit = route([], edges, nodes)

    expect(lit.nodes.size).toBe(0)
    expect(lit.edges.size).toBe(0)
  })
})
