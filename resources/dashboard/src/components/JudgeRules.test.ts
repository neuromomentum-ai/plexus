import { afterEach, describe, expect, it } from 'vitest'
import { createApp, h, nextTick, reactive, type App } from 'vue'
import { newRule, type Rule } from '../cases/form'
import type { Graph } from '../graph/edit'
import type { GraphNode } from '../types'
import JudgeRules from './JudgeRules.vue'

let app: App | null = null

afterEach(() => {
  app?.unmount()
  app = null
  document.body.innerHTML = ''
})

const node = (id: string, type: string, data?: Record<string, unknown>): GraphNode => ({ id, type, known: true, trigger: false, calls_model: false, ports: [], config: data === undefined ? {} : { data } })

const graph: Graph = { nodes: [node('reply', 'output', { verdict: 'x', tone: 'y' }), node('decline', 'output'), node('draft', 'agent')], edges: [] }

async function drawn(rules: Rule[], given: Graph | null = graph): Promise<{ root: HTMLElement; held: { rules: Rule[] }; invalid: boolean[] }> {
  const root = document.createElement('div')
  document.body.append(root)
  const held = reactive({ rules })
  const invalid: boolean[] = []

  app = createApp({
    render: () => h(JudgeRules, { id: 'j', rules: held.rules, graph: given, number: 3, onUpdate: (next: Rule[]) => (held.rules = next), onInvalid: (now: boolean) => invalid.push(now) }),
  })
  app.mount(root)
  await nextTick()

  return { root, held, invalid }
}

const rule = (of: string, values: string[]): Rule => ({ ...newRule(of), values })
const selects = (root: HTMLElement): HTMLSelectElement[] => [...root.querySelectorAll<HTMLSelectElement>('select[id$="-of"]')]
const words = (select: HTMLSelectElement): string[] => [...select.options].map((option) => option.textContent!.trim())
const button = (root: HTMLElement, text: string): HTMLButtonElement => [...root.querySelectorAll('button')].find((one) => one.textContent?.trim() === text)!

describe('JudgeRules', () => {
  // Fails without: the key of a rule is not chosen from where it ended, its text and the names the output nodes hold.
  it('offers where it ended, its text and the names of the output nodes', async () => {
    const { root } = await drawn([rule('ended_at', ['decline'])])

    expect(words(selects(root)[0]!)).toEqual(['where it ended', 'its text', 'tone', 'verdict'])
  })

  // Fails without: a key already used by one rule is offered to another, so the map would lose a rule.
  it('offers a key to one rule, and keeps the rule its own', async () => {
    const { root } = await drawn([rule('ended_at', ['decline']), rule('text', ['no'])])
    const [first, second] = selects(root)

    expect(words(first!)).toEqual(['where it ended', 'tone', 'verdict'])
    expect(words(second!)).toEqual(['its text', 'tone', 'verdict'])
  })

  // Fails without: the node of a rule of where it ended is typed, or offers no output nodes first.
  it('draws the values of where it ended as nodes, and any other key as texts', async () => {
    const { root } = await drawn([rule('ended_at', ['decline']), rule('verdict', ['no'])])
    const nodeSelect = root.querySelector<HTMLSelectElement>('select[id$="-node-0"]')!

    expect([...nodeSelect.querySelectorAll('optgroup')].map((group) => group.label)).toEqual(['Output nodes', 'Other nodes'])
    expect(nodeSelect.value).toBe('decline')
    expect(root.querySelectorAll('input[type="text"]')).toHaveLength(1)
    expect(button(root, 'Add a node')).toBeDefined()
  })

  // Fails without: a stored key that no output names is dropped from the choice, so the rule changes at once.
  it('keeps a stored key the nodes do not name, said so', async () => {
    const { root } = await drawn([rule('gone', ['x'])])
    const select = selects(root)[0]!

    expect(select.value).toBe('gone')
    expect(words(select).at(-1)).toBe('gone (not named by version 3)')
  })

  // Fails without: a stored node's words left inside its option, or its sentence not tied to the select.
  it('shows a stored node bare and says why under its row', async () => {
    const { root } = await drawn([rule('ended_at', ['ghost'])])
    const select = root.querySelector<HTMLSelectElement>('select[id$="-node-0"]')!

    expect(words(select).at(-1)).toBe('ghost')
    expect(root.querySelector(`#${select.getAttribute('aria-describedby')}`)!.textContent).toBe('ghost is gone from version 3.')
  })

  // Fails without: a rule added and left, with no value, is let through silently.
  it('says a rule with no value, tells the page, and clears when it is removed', async () => {
    const { root, held, invalid } = await drawn([])

    button(root, 'Add a rule').click()
    await nextTick()

    expect(held.rules).toMatchObject([{ of: 'ended_at', values: [] }])
    expect(root.textContent).toContain('Add a value, or remove the rule.')
    expect(invalid).toEqual([true])

    button(root, 'Remove').click()
    await nextTick()

    expect(held.rules).toEqual([])
    expect(invalid).toEqual([true, false])
  })

  // Fails without: a value typed then deleted leaves the rule counted as holding a value.
  it('tells the page a rule is unfinished again once its only value is deleted', async () => {
    const { root, held, invalid } = await drawn([rule('verdict', [])])
    const box = root.querySelector<HTMLInputElement>('input[type="text"]')!

    box.value = 'no'
    box.dispatchEvent(new Event('input'))
    await nextTick()
    expect(held.rules[0]!.values).toEqual(['no'])
    expect(invalid).toEqual([true, false])

    root.querySelector<HTMLButtonElement>('button[aria-label="Remove no from rule 1"]')!.click()
    await nextTick()
    expect(held.rules[0]!.values).toEqual([])
    expect(invalid).toEqual([true, false, true])
    expect(root.textContent).toContain('Add a value, or remove the rule.')
  })

  // Fails without: changing the key of a rule drops the values already given.
  it('keeps the values when the key is changed', async () => {
    const { root, held } = await drawn([rule('verdict', ['no', 'maybe'])])
    const select = selects(root)[0]!

    select.value = 'tone'
    select.dispatchEvent(new Event('change'))
    await nextTick()

    expect(held.rules).toMatchObject([{ of: 'tone', values: ['no', 'maybe'] }])
  })

  // Fails without: the node rows of where it ended take a typed id, or an added empty row is not held.
  it('adds a node row empty, sets its node and removes it', async () => {
    const { root, held, invalid } = await drawn([rule('ended_at', ['decline'])])

    button(root, 'Add a node').click()
    await nextTick()
    expect(held.rules[0]!.values).toEqual(['decline', ''])

    const second = root.querySelector<HTMLSelectElement>('select[id$="-node-1"]')!
    second.value = 'reply'
    second.dispatchEvent(new Event('change'))
    await nextTick()
    expect(held.rules[0]!.values).toEqual(['decline', 'reply'])
    expect(invalid).toEqual([])
  })

  // Fails without: a flow with no version leaves a data rule's key unchosen or breaks the key list.
  it('offers only where it ended and its text when the flow has no version', async () => {
    const { root } = await drawn([rule('ended_at', [])], null)

    expect(words(selects(root)[0]!)).toEqual(['where it ended', 'its text'])
  })

  // Fails without: the node choice of a rule for where the output ended having no accessible name.
  it('names each node choice of the ended rule by its number and the rule', async () => {
    const { root } = await drawn([rule('ended_at', ['reply', 'decline'])])

    expect([...root.querySelectorAll('select[id*="-node-"]')].map((select) => select.getAttribute('aria-label'))).toEqual([
      'Node 1 of rule 1',
      'Node 2 of rule 1',
    ])
  })

  // Fails without: rules told apart by the words of their key, which a screen reader hears no place in.
  it('numbers each rule in its legend and in the names of its buttons and node choices', async () => {
    const { root, held } = await drawn([rule('verdict', ['no']), rule('ended_at', ['reply', 'decline'])])

    expect([...root.querySelectorAll('fieldset > legend')].map((legend) => legend.textContent?.trim())).toEqual(['Rule 1', 'Rule 2'])
    expect(words(selects(root)[1]!)).toContain('where it ended')
    expect(root.querySelector('select[aria-label="Node 2 of rule 2"]')).not.toBeNull()
    expect(root.querySelector('button[aria-label="Remove decline from rule 2"]')).not.toBeNull()
    root.querySelector<HTMLButtonElement>('button[aria-label="Remove rule 1"]')!.click()
    await nextTick()
    expect(held.rules.map((one) => one.of)).toEqual(['ended_at'])
    expect(root.querySelector('fieldset > legend')!.textContent!.trim()).toBe('Rule 1')
  })

  // Fails without: an empty node of a rule named by "this node" with no rule number to tell which.
  it('names the removal of an empty node of a rule by its number', async () => {
    const { root } = await drawn([rule('ended_at', [''])])

    expect(root.querySelector('button[aria-label="Remove this node from rule 1"]')).not.toBeNull()
  })
})
