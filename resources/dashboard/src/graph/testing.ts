import type { Field, Given, GraphEdge, GraphNode } from '../types'
import type { ClipSource } from './clipboard'

export function node(id: string, ports: string[] = ['out'], more: Partial<GraphNode> = {}): GraphNode {
  return { id, type: 'agent', known: true, trigger: false, calls_model: false, ports, config: {}, ...more }
}

export const nodeWith = (id: string, more: Partial<GraphNode> = {}): GraphNode => node(id, ['out'], more)

export function modelNode(id: string, extra: Partial<GraphNode> = {}): GraphNode {
  return { id, type: 'agent', known: true, trigger: false, calls_model: true, ports: ['out'], config: { model: 'm' }, ...extra }
}

export const nodeOfType = (id: string, type: string, more: Partial<GraphNode> = {}): GraphNode => ({ id, type, known: true, trigger: false, calls_model: false, ports: ['out'], config: {}, ...more })

export const portedNode = (id: string, type: string, ports: string[] = ['out'], config: Record<string, unknown> = {}): GraphNode => ({ id, type, known: true, trigger: false, calls_model: false, ports, config })

export const triggerNode = (type: string, config: Record<string, unknown>): GraphNode => ({ id: 'start', type, known: true, trigger: true, calls_model: false, ports: ['out'], config })

export const edge = (from: string, port: string, to: string): GraphEdge => ({ from, port, to })

export const link = (from: string, to: string, port = 'out'): GraphEdge => ({ from, port, to })

export const noForm = (): Field[] => []

/** A guard node that uses `route_to` holds a node by the guard's fields: at the top, in a group and in each row. */
export const routeToForm = (type: string, config?: Record<string, unknown>): Field[] =>
  type === 'guard' && config?.use === 'route_to'
    ? [
        { key: 'to', label: 'To', kind: 'node' },
        { key: 'settings', label: 'Settings', kind: 'group', fields: [{ key: 'reviewer', label: 'Reviewer', kind: 'node' }] },
        { key: 'rules', label: 'Rules', kind: 'rows', fields: [{ key: 'to', label: 'To', kind: 'node' }] },
      ]
    : []

export const source: ClipSource = { flow: { slug: 'editable', name: 'Editable' }, version: { id: 7, number: 2 } }

export const stepNode = (type: string, config: Record<string, unknown>): GraphNode => ({ id: 'step', type, known: true, trigger: false, calls_model: false, ports: ['out'], config })

export const judgeForm = (type: string): Field[] => (type === 'judge' ? [{ key: 'feedback_for', label: 'Feedback for', kind: 'node' }] : [])

export const givingNode = (id: string, type: string, gives: Given[] | null | undefined, trigger = false): GraphNode => ({
  id,
  type,
  known: true,
  trigger,
  calls_model: false,
  ports: [],
  config: {},
  ...(gives === undefined ? {} : { gives }),
})
