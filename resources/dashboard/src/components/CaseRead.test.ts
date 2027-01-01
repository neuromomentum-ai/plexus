import { describe, expect, it } from 'vitest'
import { h } from 'vue'
import type { CaseData, CheckDetail } from '../types'
import CaseRead from './CaseRead.vue'
import { mountsApps, words } from '../testing'
import { caseOf } from '../cases/testing'

const REGISTRY: CheckDetail[] = [
  {
    name: 'contains',
    requires: [],
    validates: true,
    fields: [
      { key: 'phrases', label: 'Phrases', kind: 'list' },
      { key: 'left_by', label: 'Node', kind: 'node' },
      { key: 'port', label: 'Port', kind: 'port', of: 'left_by' },
      { key: 'strict', label: 'Strict', kind: 'toggle' },
    ],
  },
]

const { mount } = mountsApps()

function drawn(read: Partial<CaseData>, checks: CheckDetail[] = REGISTRY): string {
  const { root } = mount({ render: () => h(CaseRead, { read: { id: 'a', group: 'g', turns: [], checks: [], good: [], bad: [], ...read } as CaseData, checks }) })

  return root.textContent ?? ''
}

// Fails without: a turn that gives nothing drawn as a blank.
it('says that a turn gives no text where it gives nothing', () => {
  expect(drawn({ turns: [{}] })).toContain('No text.')
})

// Fails without: a case's turn read by the viewer, its other input by its fields.
it("shows a turn's other input by its fields, and no line of raw JSON", () => {
  localStorage.clear()
  const { root } = mount({ render: () => h(CaseRead, { read: { id: 'a', group: 'g', turns: [{ text: 'Where is it?', order: 'A1' }], checks: [], good: [], bad: [] } as unknown as CaseData, checks: [] }) })

  expect([...root.querySelectorAll('dt')].map(words)).toContain('order')
  expect(root.textContent).toContain('Where is it?')
  expect(root.textContent).not.toContain('{"order"')
})

// Fails without: a case's examples and earlier answers drawn by the viewer, each named by its example.
it('shows examples by their fields, and names each earlier answer with its example', () => {
  localStorage.clear()
  const earlier = [{ text: 'First' }]
  const { root } = mount({ render: () => h(CaseRead, { read: { id: 'a', group: 'g', turns: [], checks: [], good: [{ text: '{"topic": "tea"}', earlier }], bad: [{ text: 'No', earlier }] } as unknown as CaseData, checks: [] }) })
  const copies = [...root.querySelectorAll('button[aria-label^="Copy"]')].map((button) => button.getAttribute('aria-label'))

  expect([...root.querySelectorAll('dt')].map(words)).toContain('topic')
  expect(copies).toEqual(['Copy, Good example 1', 'Copy, Earlier answer 1, Good example 1', 'Copy, Bad example 1', 'Copy, Earlier answer 1, Bad example 1'])
  expect(root.textContent).toContain('Earlier answer 1')
  expect(root.textContent).not.toContain('Earlier answer 1, Good')
})

// Fails without: a stored text that is an object shown as the object it is, not as a text that is JSON.
it('hands the viewer the stored value of a turn and of an example', () => {
  localStorage.clear()
  const { root } = mount({ render: () => h(CaseRead, { read: { id: 'a', group: 'g', turns: [{ text: { a: 1 } }], checks: [], good: [{ text: { b: 2 } }], bad: [] } as unknown as CaseData, checks: [] }) })

  expect([...root.querySelectorAll('dt')].map(words)).toEqual(expect.arrayContaining(['a', 'b']))
  expect(root.textContent).not.toContain('The text is JSON.')
})

describe('CaseRead: a check', () => {
  // Fails without: a check's options read by their fields' labels, a list as its lines, with no JSON.
  it('reads the options by the labels of their fields, a list as its lines', () => {
    const text = drawn({ checks: [{ use: 'contains', phrases: ['red', 'blue'], left_by: 'out', port: 'ok', strict: true }] })

    expect(text).toContain('Phrases')
    expect(text).toContain('red')
    expect(text).toContain('blue')
    expect(text).toContain('Node')
    expect(text).toContain('Port')
    expect(text).not.toContain('["red","blue"]')
  })

  // Fails without: a key no field describes listed under "Also stored in this check" with its value.
  it('lists an option no field describes under Also stored in this check', () => {
    const text = drawn({ checks: [{ use: 'contains', phrases: [], extra: { a: 1 } }] })

    expect(text).toContain('Also stored in this check')
    expect(text).toContain('extra')
    expect(text).toContain('{"a":1}')
  })

  // Fails without: an empty list said as such, and a stored null as stored, where no line would be drawn.
  it('says an empty list and a stored null, and leaves no option blank', () => {
    const { root } = mount({ render: () => h(CaseRead, { read: { id: 'a', group: 'g', turns: [], checks: [{ use: 'contains', phrases: [], left_by: null }], good: [], bad: [] } as unknown as CaseData, checks: REGISTRY }) })

    expect([...root.querySelectorAll('dd')].slice(-2).map((value) => value.textContent)).toEqual(['An empty list.', 'null'])
  })

  // Fails without: an option stored as an empty text would leave its line blank.
  it('says an empty text as two quotes, alone and in a list', () => {
    const { root } = mount({ render: () => h(CaseRead, { read: { id: 'a', group: 'g', turns: [], checks: [{ use: 'contains', phrases: ['red', ''], left_by: '' }], good: [], bad: [] } as unknown as CaseData, checks: REGISTRY }) })

    expect([...root.querySelectorAll('dd')].slice(-2).map((value) => [...value.children].map((line) => line.textContent))).toEqual([['red', '""'], ['""']])
  })
})

describe('CaseRead: a case read with no registry', () => {
  // Fails without: where the checks the application registers are not read, a check's options would go unsaid or be listed as ones it does not read.
  it('reads every option under its stored name, a yes or no in words', () => {
    const text = drawn({ checks: [{ use: 'contains', phrases: ['red'], strict: true, loose: false }] }, [])

    expect(text).toContain('Check 1: containsphrasesredstrictyeslooseno')
    expect(text).not.toContain('Also stored in this check')
  })
})

describe('CaseRead: an example', () => {
  const example = { text: 'Done', ended_at: 'out', route: [{ node: 'a', port: 'ok' }, { node: 'b', port: '' }], topic: 'tea', also: 1, earlier: [{ text: 'First', topic: 'milk' }] }

  // Fails without: the way as its steps in order, the values as names and texts, the earlier answers the same, and no JSON but under Also stored.
  it('reads the way, the values and the earlier answers in words', () => {
    const text = drawn({ good: [example] })

    expect(text).toContain('The way the run went')
    expect(text).toContain('a, by ok')
    expect(text).toMatch(/b(?!, by)/)
    expect(text).toContain('What the answer also holds')
    expect(text).toContain('topic')
    expect(text).toContain('tea')
    expect(text).toContain('What the earlier turns answered')
    expect(text).toContain('Earlier answer 1')
    expect(text).toContain('milk')
    expect(text).toContain('Also stored in this example')
    expect(text).not.toContain('"node"')
    expect(text).not.toContain('[{')
  })

  // Fails without: a route stored as texts read as the step names, with no port.
  it('reads a route stored as texts as the step names', () => {
    const text = drawn({ good: [{ text: 'x', route: ['a', 'b'] }] })

    expect(text).toContain('The way the run went')
    expect(text).toContain('a')
    expect(text).not.toContain('["a","b"]')
    expect(text).not.toContain('by')
  })

  // Fails without: a step's other keys, or a port that is no text, would be left out of the way without a word.
  it.each([
    [[{ node: 'a', port: 'ok', took: 3 }, 'b']],
    [[{ node: 'a', port: 5 }]],
    [[{ node: 'a', port: null }]],
  ])('lists a way whose steps hold more than a node and a port as stored: %j', (route) => {
    const text = drawn({ good: [{ text: 'x', route }] } as unknown as Partial<CaseData>)

    expect(text).toContain('Also stored in this example')
    expect(text).toContain(JSON.stringify(route))
    expect(text).not.toContain('The way the run went')
  })

  // Fails without: a step stored with no port at all would be shown as JSON.
  it('reads a step stored with its node alone as the node', () => {
    const text = drawn({ good: [{ text: 'x', route: [{ node: 'a' }] }] })

    expect(text).toContain('The way the run went')
    expect(text).not.toContain('Also stored in this example')
  })
})

// Fails without: one who may not change the case reading what it says a called flow answers, a node's results on one line, and any other shape as stored.
it('reads what a called flow answers, each node on a line, and nothing of it for a case without it', () => {
  const { root } = mount({ render: () => h(CaseRead, { read: { ...caseOf([]), subflows: { note: ['refused', 'failed'], odd: ['done'] } } as CaseData, checks: [] }) })
  const part = [...root.querySelectorAll('section')].find((section) => section.querySelector('h2')?.textContent === 'What a called flow answers')!

  expect([...part.querySelectorAll('p')].map(words)).toEqual(['note: 1. Refused, 2. Failed', 'odd: ["done"]'])
  expect(drawn({})).not.toContain('What a called flow answers')
})
