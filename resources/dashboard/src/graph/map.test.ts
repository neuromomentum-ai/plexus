import { describe, expect, it } from 'vitest'
import { firstStepOf, graphButton, graphFor, visitedSentence } from './map'

const step = (sequence: number, node_id: string) => ({ sequence, node_id })

describe('firstStepOf', () => {
  it('gives the lowest sequence of the steps that visited the node', () => {
    const steps = [step(3, 'b'), step(1, 'a'), step(2, 'b'), step(5, 'b')]

    expect(firstStepOf(steps, 'b')).toBe(2)
    expect(firstStepOf(steps, 'a')).toBe(1)
  })

  it('gives null for a node no step visited, and for no steps', () => {
    expect(firstStepOf([step(1, 'a')], 'z')).toBeNull()
    expect(firstStepOf([], 'a')).toBeNull()
  })

  it('does not take an inherited name for a node', () => {
    expect(firstStepOf([step(1, 'a')], 'constructor')).toBeNull()
  })
})

describe('visitedSentence', () => {
  const nodes = (...ids: string[]) => ids.map((id) => ({ id }))

  it('counts the distinct nodes of the steps that the graph has', () => {
    expect(visitedSentence([step(1, 'a'), step(2, 'b'), step(3, 'a')], nodes('a', 'b', 'c'))).toBe('2 of 3 nodes were visited.')
  })

  it('ignores a step naming a node the graph lacks', () => {
    expect(visitedSentence([step(1, 'a'), step(2, 'gone')], nodes('a', 'b'))).toBe('1 of 2 nodes were visited.')
  })

  it('says node and was for a graph of one', () => {
    expect(visitedSentence([step(1, 'a')], nodes('a'))).toBe('1 of 1 node was visited.')
  })

  it('says none for a run with no steps', () => {
    expect(visitedSentence([], nodes('a', 'b', 'c'))).toBe('0 of 3 nodes were visited.')
  })
})

describe('graphButton', () => {
  it('names the action the button does', () => {
    expect(graphButton(false)).toBe('Show its graph')
    expect(graphButton(true)).toBe('Hide its graph')
  })
})

describe('graphFor', () => {
  const graph = { nodes: [], edges: [] }

  it('gives the held graph only for the version it was read for', () => {
    expect(graphFor({ versionId: 1, graph }, 1)).toBe(graph)
    expect(graphFor({ versionId: 1, graph }, 2)).toBeNull()
  })

  it('gives null when nothing is held, or the held read failed', () => {
    expect(graphFor(null, 1)).toBeNull()
    expect(graphFor({ versionId: 1, graph: null }, 1)).toBeNull()
  })
})
