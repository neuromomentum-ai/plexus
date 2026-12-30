import { describe, expect, it } from 'vitest'
import icon from '../components/TypeIcon.vue?raw'
import * as builtIn from './builtIn'
import { typeWords } from './shape'

const { BUILT_IN_TYPES } = builtIn

describe('BUILT_IN_TYPES', () => {
  it('is what the node types are worded by, and a type of the host is worded as stored', () => {
    for (const row of BUILT_IN_TYPES) {
      expect(typeWords(row.type)).toBe(row.words)
    }

    expect(typeWords('acme.own')).toBe('acme.own')
  })

  // Fails without: a built-in type added to the table and left without a mark of its own.
  it('has a mark of its own drawn for each type', () => {
    const constants = new Map(Object.entries(builtIn).map(([name, value]) => [value as unknown, name]))

    for (const row of BUILT_IN_TYPES) {
      expect(icon, row.type).toContain(`type === ${constants.get(row.type) ?? `'${row.type}'`}`)
    }
  })

  // Fails without: one of the triggers of records, events, a flow's end or mails missing from the table, or placed anywhere but after the webhook's and before the output.
  it('offers the record, the event, the flow and the mail trigger between the webhook trigger and the output', () => {
    const types = BUILT_IN_TYPES.map((row) => row.type)

    expect(types.slice(types.indexOf('trigger.webhook'), types.indexOf('output') + 1)).toEqual(['trigger.webhook', 'trigger.record', 'trigger.event', 'trigger.flow', 'trigger.mail', 'output'])
    expect(BUILT_IN_TYPES.filter((row) => ['trigger.record', 'trigger.event', 'trigger.flow'].includes(row.type))).toEqual([
      { type: 'trigger.record', words: 'Record trigger', group: 'Start and end', line: "A record's event starts a run" },
      { type: 'trigger.event', words: 'Event trigger', group: 'Start and end', line: 'A Laravel event starts a run' },
      { type: 'trigger.flow', words: 'Flow trigger', group: 'Start and end', line: "The end of a flow's run starts a run" },
    ])
  })

  // Fails without: the sub-flow entry missing from the palette, placed anywhere but after the tool, or marked as a node that waits.
  it('offers the sub-flow after the tool, in the group code decides, as a node that does not wait', () => {
    const at = BUILT_IN_TYPES.findIndex((row) => row.type === 'tool')

    expect(BUILT_IN_TYPES[at + 1]).toEqual({ type: 'subflow', words: 'Sub-flow', group: 'Code decides', line: 'Calls another flow' })
  })

  // Fails without: Transform missing from the palette, or placed anywhere but after the sub-flow.
  it('offers Transform after the sub-flow, in the group code decides', () => {
    const at = BUILT_IN_TYPES.findIndex((row) => row.type === 'subflow')
    const line = 'Shapes values for the next steps'

    expect(BUILT_IN_TYPES[at + 1]).toEqual({ type: 'transform', words: 'Transform', group: 'Code decides', line })
  })

  // Fails without: For each missing from the palette, or placed anywhere but after Transform.
  it('offers For each after Transform, in the group code decides', () => {
    const at = BUILT_IN_TYPES.findIndex((row) => row.type === 'transform')
    const line = 'Repeats steps for each item of a list'

    expect(BUILT_IN_TYPES[at + 1]).toEqual({ type: 'foreach', words: 'For each', group: 'Code decides', line })
  })

  // Fails without: the two types that wait left out of the table, or standing in a group of their own out of order.
  it('ends with the two types that wait, in a group of their own after the others', () => {
    expect([...new Set(BUILT_IN_TYPES.map((row) => row.group))]).toEqual(['A model decides', 'Code decides', 'Start and end', 'People and time'])
    expect(BUILT_IN_TYPES.slice(-2)).toEqual([
      { type: 'approval', words: 'Approval', group: 'People and time', line: "Waits for a person's yes or no", waits: true },
      { type: 'delay', words: 'Delay', group: 'People and time', line: 'Waits a set time', waits: true },
    ])
    expect(BUILT_IN_TYPES.filter((row) => row.waits === true)).toHaveLength(2)
  })

  // Fails without: the mail trigger missing from the palette, or worded otherwise.
  it('words the mail trigger among the triggers', () => {
    expect(BUILT_IN_TYPES.find((row) => row.type === 'trigger.mail')).toEqual({ type: 'trigger.mail', words: 'Mail trigger', group: 'Start and end', line: 'A mail your app hands over starts a run' })
  })
})
