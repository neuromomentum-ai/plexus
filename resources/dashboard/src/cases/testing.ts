import type { Graph } from '../graph/edit'
import type { CaseData, GraphNode } from '../types'

export const caseOf = (turns: unknown[]): CaseData => ({ id: 'a', group: 'g', turns, checks: [], good: [], bad: [] })

export const node = (id: string, ports: string[]): GraphNode => ({ id, type: 'ask', known: true, trigger: null, calls_model: null, ports, config: {} }) as GraphNode

export const graph = { nodes: [node('ask', ['yes', 'no']), node('plain', [])], edges: [] } as unknown as Graph

export const THREW = "The check sent_nothing_earlier could not be asked: it failed on the application's side."
