import type { Given } from '../types'

export const URGENT = { port: 'urgent', path: 'nodes.sort.structured.urgent', equals: true }

export const REFUND = { port: 'refund', path: 'nodes.sort.structured.kind', in: ['refund', 'return'] }

export const AGENT: Given[] = [
  { path: 'text', type: 'string' },
  { path: 'structured', type: 'group' },
  { path: 'structured.tags', type: 'string', list: true },
]
