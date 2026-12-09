import { describe, expect, it } from 'vitest'
import type { GraphEdge, GraphNode } from '../types'
import { alongRoute } from './order'

const node = (id: string, ports: string[] = ['out'], trigger: boolean | null = false): GraphNode => ({
  id,
  type: trigger ? 'trigger' : 'step',
  known: trigger !== null,
  trigger,
  calls_model: false,
  ports,
  config: {},
})

const edge = (from: string, port: string, to: string): GraphEdge => ({ from, port, to })

const ids = (graph: { nodes: GraphNode[]; edges: GraphEdge[] }) => alongRoute(graph).map((one) => one.id)

describe('alongRoute', () => {
  it('lists a chain from its trigger, whatever the stored order', () => {
    const graph = {
      nodes: [node('c'), node('a'), node('start', ['out'], true), node('b')],
      edges: [edge('b', 'out', 'c'), edge('start', 'out', 'a'), edge('a', 'out', 'b')],
    }

    expect(ids(graph)).toEqual(['start', 'a', 'b', 'c'])
  })

  it('takes a branch in the order of its node\'s ports, breadth first', () => {
    const graph = {
      nodes: [
        node('start', ['out'], true),
        node('route', ['declined', 'else']),
        node('answered', []),
        node('declined', ['out']),
        node('apology', []),
        node('decide'),
      ],
      edges: [
        edge('start', 'out', 'decide'),
        edge('decide', 'out', 'route'),
        edge('route', 'else', 'answered'),
        edge('route', 'declined', 'declined'),
        edge('declined', 'out', 'apology'),
      ],
    }

    expect(ids(graph)).toEqual(['start', 'decide', 'route', 'declined', 'answered', 'apology'])
  })

  it('takes the targets of one port by id', () => {
    const graph = {
      nodes: [node('start', ['out'], true), node('z'), node('m'), node('b')],
      edges: [edge('start', 'out', 'z'), edge('start', 'out', 'b'), edge('start', 'out', 'm')],
    }

    expect(ids(graph)).toEqual(['start', 'b', 'm', 'z'])
  })

  it('lists each node of a cycle once', () => {
    const graph = {
      nodes: [node('start', ['out'], true), node('ask', ['again', 'done']), node('check', ['out']), node('end', [])],
      edges: [edge('start', 'out', 'ask'), edge('ask', 'again', 'check'), edge('check', 'out', 'ask'), edge('ask', 'done', 'end'), edge('end', 'out', 'end')],
    }

    expect(ids(graph)).toEqual(['start', 'ask', 'check', 'end'])
  })

  it('puts the nodes no connection reaches last, by id', () => {
    const graph = {
      nodes: [node('start', ['out'], true), node('zeta'), node('next'), node('alpha'), node('orphan-to', [])],
      edges: [edge('start', 'out', 'next'), edge('zeta', 'out', 'orphan-to')],
    }

    expect(ids(graph)).toEqual(['start', 'next', 'alpha', 'orphan-to', 'zeta'])
  })

  it('lists every node by id when there is no trigger', () => {
    const graph = {
      nodes: [node('c'), node('a', ['out'], null), node('b')],
      edges: [edge('a', 'out', 'b'), edge('b', 'out', 'c')],
    }

    expect(ids(graph)).toEqual(['a', 'b', 'c'])
  })

  it('starts from every trigger, by id, when there are several', () => {
    const graph = {
      nodes: [node('web', ['out'], true), node('after-web'), node('chat', ['out'], true), node('after-chat'), node('shared', [])],
      edges: [edge('web', 'out', 'after-web'), edge('chat', 'out', 'after-chat'), edge('after-web', 'out', 'shared'), edge('after-chat', 'out', 'shared')],
    }

    expect(ids(graph)).toEqual(['chat', 'web', 'after-chat', 'after-web', 'shared'])
  })

  it('follows a port its node does not list, after the listed ones, and ignores a connection to a node that is not there', () => {
    const graph = {
      nodes: [node('start', ['out'], true), node('a', ['yes']), node('b', []), node('c', [])],
      edges: [edge('start', 'out', 'a'), edge('a', 'zzz', 'c'), edge('a', 'yes', 'b'), edge('a', 'yes', 'gone'), edge('gone', 'out', 'c')],
    }

    expect(ids(graph)).toEqual(['start', 'a', 'b', 'c'])
  })

  it('keeps every node it was given, the same id twice included, and never throws on an empty graph', () => {
    const twice = { nodes: [node('start', ['out'], true), node('a'), node('a', [])], edges: [edge('start', 'out', 'a')] }

    expect(alongRoute(twice)).toHaveLength(3)
    expect(ids(twice)).toEqual(['start', 'a', 'a'])
    expect(alongRoute({ nodes: [], edges: [] })).toEqual([])
  })

  it('returns the nodes themselves', () => {
    const start = node('start', ['out'], true)

    expect(alongRoute({ nodes: [start], edges: [] })[0]).toBe(start)
  })
})
