import type { Graph } from '../graph/edit'
import type { CaseData, CheckDetail, GraphNode } from '../types'
import type { CaseNodes } from './form'

export const caseOf = (turns: unknown[]): CaseData => ({ id: 'a', group: 'g', turns, checks: [], good: [], bad: [] })

export const node = (id: string, ports: string[]): GraphNode => ({ id, type: 'ask', known: true, trigger: null, calls_model: null, ports, config: {} }) as GraphNode

export const graph = { nodes: [node('ask', ['yes', 'no']), node('plain', [])], edges: [] } as unknown as Graph

/** A check that asks for a node and for the port it left by. */
export const LEFT_BY: CheckDetail = {
  name: 'left_by',
  requires: ['node', 'port'],
  validates: true,
  fields: [
    { key: 'node', label: 'Node', kind: 'node' },
    { key: 'port', label: 'Port', kind: 'port', of: 'node' },
  ],
}

/** A check whose option of the name `port` is a number: chosen before left_by, it leaves a port that is shown as stored. */
export const PORT_NUMBER: CheckDetail = { name: 'port_number', requires: ['port'], validates: true, fields: [{ key: 'port', label: 'Number', kind: 'number' }] }

export const THREW = "The check sent_nothing_earlier could not be asked: it failed on the application's side."

/** The nodes a case is asked at: approvals of the flow's own, and sub-flows by the name of the flow each calls. */
export const askedAt = (approvals: string[], subflows: Record<string, string> = {}): CaseNodes => ({
  approvals: approvals.map((id) => ({ id, flow: null })),
  subflows: Object.entries(subflows).map(([id, name]) => ({ id, name })),
})
