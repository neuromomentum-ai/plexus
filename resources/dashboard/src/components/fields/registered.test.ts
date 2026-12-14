import { describe, expect, it } from 'vitest'
import type { Field, GraphNode, Registry } from '../../types'
import { mayGo } from './registered'

describe('mayGo', () => {
  // Fails without: the answer for the two triggers alone; a host's choice with no list would be taken for an event's.
  it("is null for a host's own type whose choice names no list, though its value is a registered event", () => {
    const node: GraphNode = { id: 'start', type: 'acme.watch', known: true, trigger: true, calls_model: false, ports: ['out'], config: { event: 'order-paid' } }
    const field = { key: 'event', label: 'Event', kind: 'choice', options: null } as unknown as Field

    expect(mayGo(node, [field], { records: [], events: ['order-paid'] } as unknown as Registry)).toBeNull()
  })
})
