import { describe, expect, it } from 'vitest'
import { h, reactive } from 'vue'
import { checkForm, writeCheck, type CheckForm, type CheckSaid } from '../cases/checks'
import type { Graph } from '../graph/edit'
import CheckOptions from './CheckOptions.vue'
import { button, choicesOf, choose, control, mountsApps, settle, type } from '../testing'
import { portedNode } from '../graph/testing'
import { LEFT_BY } from '../cases/testing'

const GRAPH = { nodes: [portedNode('ask', 'agent', ['yes', 'no']), portedNode('plain', 'agent', []), portedNode('done', 'output', []), portedNode('declined', 'output', [])], edges: [] } as Graph

const phrases: CheckSaid = { name: 'contains_any', requires: ['phrases'], validates: true, fields: [{ key: 'phrases', label: 'Phrases', kind: 'list', add: 'Add a phrase' }] }
const patterns: CheckSaid = { name: 'matches_none', requires: ['patterns'], validates: true, fields: [{ key: 'patterns', label: 'Patterns', kind: 'list', of: 'pattern', add: 'Add a pattern' }] }
const equals: CheckSaid = { name: 'equals', requires: ['text'], validates: true, fields: [{ key: 'text', label: 'Text', kind: 'long_text' }] }
const endsAt: CheckSaid = { name: 'ends_at', requires: ['node'], validates: true, fields: [{ key: 'node', label: 'Node', kind: 'node' }] }
const isFixed: CheckSaid = { name: 'is_fixed', requires: [], validates: false, fields: [] }
const tone: CheckSaid = { name: 'tone', requires: ['mode'], validates: false, fields: [{ key: 'mode', label: 'Mode', kind: 'choice', options: ['strict', 'lax'], default: 'strict' }] }
const host: CheckSaid = { name: 'host', requires: ['limit'], validates: true, fields: [] }
const hostStrict: CheckSaid = { name: 'host_strict', requires: ['limit'], validates: false, fields: [] }

const { mount } = mountsApps()

interface Drawn {
  root: HTMLElement
  /** Every check the block sent, as the check holds it written. */
  written: () => Record<string, unknown>[]
  invalid: boolean[]
  held: { check: CheckForm }
}

async function drawn(read: Record<string, unknown>, said: CheckSaid | null, options: { graph?: Graph | null; number?: number | null; faults?: Record<string, string[]> } = {}): Promise<Drawn> {
  const held = reactive<{ check: CheckForm }>({ check: checkForm(read) })
  const sent: CheckForm[] = []
  const invalid: boolean[] = []
  const { root } = mount({
    render: () =>
      h(CheckOptions, {
        check: held.check,
        said,
        graph: options.graph === undefined ? GRAPH : options.graph,
        number: options.number === undefined ? 3 : options.number,
        id: 'check',
        faults: options.faults ?? {},
        onUpdate: (next: CheckForm) => {
          sent.push(next)
          held.check = next
        },
        onInvalid: (is: boolean) => invalid.push(is),
      }),
  })
  await settle()

  return { root, written: () => sent.map(writeCheck), invalid, held }
}

const UNSAID = "Your application has not said what this check's options are."

describe('CheckOptions: the package checks', () => {
  // Fails without: phrases left as a JSON box instead of a row each, with their own button.
  it('draws contains_any as rows of phrases', async () => {
    const { root, written } = await drawn({ use: 'contains_any', phrases: ['a', 'b'] }, phrases)

    expect(root.textContent).toContain('Phrases')
    expect([...root.querySelectorAll('input')].map((input) => input.value)).toEqual(['a', 'b'])
    expect(button(root, 'Add a phrase')).toBeDefined()
    expect(root.textContent).not.toContain('Add an option')
    expect(written()).toEqual([])
  })

  // Fails without: a required option's default stored when it is chosen, since a case is refused without it.
  it('stores the default of a required choice', async () => {
    const { root, written } = await drawn({ use: 'tone' }, tone)

    await choose(control(root, 'Mode'), 'strict')

    expect(written()).toEqual([{ use: 'tone', mode: 'strict' }])
  })

  // Fails without: patterns drawn without their own button, or written as a text.
  it('draws matches_none as rows of patterns and writes a pattern typed', async () => {
    const { root, written } = await drawn({ use: 'matches_none' }, patterns)

    button(root, 'Add a pattern').click()
    await settle()
    await type(root.querySelector('input')!, '/\\d+/')

    expect(written()).toEqual([{ use: 'matches_none', patterns: ['/\\d+/'] }])
  })

  // Fails without: the text of equals left out, or written when nothing was typed.
  it('draws equals as a text and writes what is typed', async () => {
    const { root, written } = await drawn({ use: 'equals', text: 'Yes.' }, equals)
    const box = control(root, 'Text') as HTMLTextAreaElement

    expect(box.value).toBe('Yes.')
    expect(written()).toEqual([])
    await type(box, 'No.')
    expect(written()).toEqual([{ use: 'equals', text: 'No.' }])
  })

  // Fails without: the node chosen from a list with the output nodes first, the stored one kept.
  it('draws ends_at as a choice of the newest version\'s nodes, the output nodes first', async () => {
    const { root, written } = await drawn({ use: 'ends_at', node: 'done' }, endsAt)
    const select = control(root, 'Node')

    expect(choicesOf(select)).toEqual(['Choose a node', 'Output nodes: declined', 'Output nodes: done', 'Other nodes: ask', 'Other nodes: plain'])
    expect((select as HTMLSelectElement).value).toBe('done')
    await choose(select, 'declined')
    expect(written()).toEqual([{ use: 'ends_at', node: 'declined' }])
  })

  // Fails without: is_fixed and no_new_numbers drawn with an empty box or an "Add an option" they cannot use.
  it('says a check that asks for no options asks for none', async () => {
    const { root } = await drawn({ use: 'is_fixed' }, isFixed)

    expect(root.textContent).toContain('This check asks for no options.')
    expect(root.textContent).not.toContain('Add an option')
    expect(root.querySelector('input, textarea, select')).toBeNull()
  })
})

describe('CheckOptions: left_by', () => {
  // Fails without: the port left when its node changes, naming a port the new node may not have.
  it('empties the port when the node changes, and waits for another', async () => {
    const { root, written, invalid } = await drawn({ use: 'left_by', node: 'ask', port: 'yes' }, LEFT_BY)

    expect(choicesOf(control(root, 'Port'))).toEqual(['Choose a port', 'yes', 'no'])
    await choose(control(root, 'Node'), 'declined')
    await choose(control(root, 'Node'), 'ask')

    expect(written().at(-1)).toStrictEqual({ use: 'left_by', node: 'ask' })
    expect(invalid.at(-1)).toBe(true)
    await choose(control(root, 'Port'), 'no')
    expect(written().at(-1)).toEqual({ use: 'left_by', node: 'ask', port: 'no' })
    expect(invalid.at(-1)).toBe(false)
  })

  // Fails without: a stored port its node lacks dropped or shown as a port of the node.
  it('keeps a stored port the node lacks, said under "Stored in this case"', async () => {
    const { root, written } = await drawn({ use: 'left_by', node: 'ask', port: 'maybe' }, LEFT_BY)
    const select = control(root, 'Port')

    expect(choicesOf(select)).toEqual(['Choose a port', 'Stored in this case: maybe (not a port of ask)', 'Ports of ask: yes', 'Ports of ask: no'])
    expect((select as HTMLSelectElement).value).toBe('maybe')
    expect(written()).toEqual([])
  })

  // Fails without: the port `error` offered of a step that its loop skips, as the route offers it.
  it('offers the port error of a step whose loop skips a failed item', async () => {
    const loop = portedNode('each_item', 'foreach', ['each', 'done'], { item_fails: 'skip' })
    const graph = { nodes: [loop, { ...portedNode('summarize', 'agent'), loop: 'each_item' }], edges: [] } as Graph
    const { root } = await drawn({ use: 'left_by', node: 'summarize', port: 'error' }, LEFT_BY, { graph })
    const port = control(root, 'Port') as HTMLSelectElement

    expect([port.value, choicesOf(port)]).toEqual(['error', ['Choose a port', 'out', 'error']])
  })

  // Fails without: a stored node of an older version dropped, or offered as one of the newest.
  it('keeps a stored node the version lacks and says so', async () => {
    const { root, written } = await drawn({ use: 'left_by', node: 'old', port: 'x' }, LEFT_BY)

    expect(choicesOf(control(root, 'Node'))).toContain('Stored in this case: old (gone from version 3)')
    expect((control(root, 'Node') as HTMLSelectElement).value).toBe('old')
    expect(written()).toEqual([])
  })

  // Fails without: a flow with no version drawn with nodes it has not got.
  it('offers no node for a flow with no version', async () => {
    const { root } = await drawn({ use: 'ends_at' }, endsAt, { graph: null, number: null })

    expect(choicesOf(control(root, 'Node'))).toEqual(['Choose a node'])
  })
})

describe('CheckOptions: a check of the application', () => {
  // Fails without: a key beside the check's fields written back and never shown, or removed with no way to take it out.
  it('puts a key none of the fields draws under "Also stored in this check", and removes it', async () => {
    const { root, written } = await drawn({ use: 'contains_any', phrases: ['a'], extra: { deep: 1 } }, phrases)

    expect(root.textContent).toContain('Also stored in this check')
    expect(root.textContent).toContain('"deep":1')
    button(root, 'Remove extra').click()
    await settle()

    expect(written()).toEqual([{ use: 'contains_any', phrases: ['a'] }])
    expect(root.textContent).not.toContain('Also stored in this check')
  })

  // Fails without: a check that says no fields drawn without its required option, or without the others and "Add an option".
  it('draws a check that says no fields as rows, the required option first, with "Add an option" where it validates', async () => {
    const { root, written } = await drawn({ use: 'host', limit: 5, mode: 'fast' }, host)

    expect(root.textContent).toContain('The options it must be given')
    expect(root.textContent).toContain('Others it is given')
    expect(root.textContent).toContain('Add an option')
    expect(root.textContent).toContain(UNSAID)
    expect(root.textContent).toContain('An option the check does not ask for is added by its name')
    expect([...root.querySelectorAll('label')].filter((label) => label.textContent?.trim() === 'Asked as')).toHaveLength(2)
    expect(written()).toEqual([])

    await type(document.getElementById(`${(control(root, 'Value') as HTMLElement).id}`)!, '7')
    expect(written()).toEqual([{ use: 'host', limit: 7, mode: 'fast' }])
  })

  // Fails without: an option added to a check that has no validator.
  it('gives a check with no validator no "Add an option"', async () => {
    const { root } = await drawn({ use: 'host_strict', limit: 5 }, hostStrict)

    expect(root.textContent).not.toContain('Add an option')
  })

  // Fails without: a check nobody registered drawn as a JSON box, or able to add options it cannot name.
  it('draws the stored options of a check that is not registered as rows, with no "Add an option"', async () => {
    const { root, written } = await drawn({ use: 'gone', a: 'x', b: true }, null)

    expect([...root.querySelectorAll('label')].filter((label) => label.textContent?.trim() === 'Asked as')).toHaveLength(2)
    expect(root.textContent).not.toContain('Add an option')
    expect(root.textContent).toContain(UNSAID)
    expect(written()).toEqual([])
  })
})

describe('CheckOptions: what the server said', () => {
  // Fails without: a refusal of an option shown nowhere, or under the check's name.
  it('says a fault under the field of the option it names', async () => {
    const { root } = await drawn({ use: 'contains_any', phrases: [] }, phrases, { faults: { phrases: ['Check 1 phrases must be a list of strings.'] } })

    expect(root.textContent).toContain('Check 1 phrases must be a list of strings.')
    expect(root.querySelector('#check-phrases')?.textContent).toContain('Check 1 phrases must be a list of strings.')
  })

  // Fails without: a refusal of a row's option left unsaid.
  it('says a fault under the row of the option it names', async () => {
    const { root } = await drawn({ use: 'host', limit: 'x' }, host, { faults: { limit: ['Check 1 limit must be a number.'] } })

    expect(root.textContent).toContain('Check 1 limit must be a number.')
  })
})

describe('CheckOptions: every route to an option', () => {
  // Fails without: an empty phrase row written as a phrase, or the check held back for it.
  it('writes nothing for a phrase added and left empty', async () => {
    const { root, written, invalid } = await drawn({ use: 'contains_any' }, phrases)

    button(root, 'Add a phrase').click()
    await settle()

    expect(written()).toEqual([])
    expect(invalid.at(-1) ?? false).toBe(false)
  })

  // Fails without: a node chosen with no port written as complete.
  it('waits when a node with ports is chosen and no port', async () => {
    const { root, written, invalid } = await drawn({ use: 'left_by' }, LEFT_BY)

    await choose(control(root, 'Node'), 'ask')

    expect(written()).toEqual([{ use: 'left_by', node: 'ask' }])
    expect(invalid.at(-1)).toBe(true)
  })

  // Fails without: a held save would have no faulty port to move focus to, and the port would not look unfinished.
  it('marks the port faulty while it waits, and not once it is chosen', async () => {
    const { root } = await drawn({ use: 'left_by' }, LEFT_BY)

    await choose(control(root, 'Node'), 'ask')
    expect(control(root, 'Port').getAttribute('aria-invalid')).toBe('true')
    await choose(control(root, 'Port'), 'yes')
    expect(control(root, 'Port').hasAttribute('aria-invalid')).toBe(false)
  })

  // Fails without: a check changed to one whose port is stored as a number holding the save with nothing said at the port.
  it('says why it waits where the port is stored as no text, until it starts with rows', async () => {
    const says = 'Press "Start with rows" and choose a port of ask, or remove the check.'
    const { root, invalid, held } = await drawn({ use: 'left_by', port: 5 }, LEFT_BY)
    expect(root.textContent).not.toContain(says)

    held.check = { ...held.check, options: { ...held.check.options, node: 'ask' } }
    await settle()
    expect(root.querySelector('#check-port')?.textContent).toContain(says)
    expect(invalid.at(-1)).toBe(true)

    button(root, 'Start with rows').click()
    await settle()
    expect(root.textContent).not.toContain(says)
    expect(control(root, 'Port').getAttribute('aria-invalid')).toBe('true')
  })

  // Fails without: a node with no ports waiting for a port it cannot have.
  it('does not wait for the port of a node that has none', async () => {
    const { root, invalid } = await drawn({ use: 'left_by' }, LEFT_BY)

    await choose(control(root, 'Node'), 'plain')

    expect(invalid.at(-1) ?? false).toBe(false)
  })

  // Fails without: a number emptied by typing written as 0 or as an empty text.
  it('writes no key for an option asked as a number once it is emptied', async () => {
    const { root, written } = await drawn({ use: 'host', limit: 5 }, host)

    await type(control(root, 'Value'), '')

    expect(written()).toStrictEqual([{ use: 'host' }])
  })

  // Fails without: a list emptied left in the check as an empty list that was never stored.
  it('writes no key for a list emptied that was not stored empty', async () => {
    const { root, written } = await drawn({ use: 'contains_any', phrases: ['a'] }, phrases)

    root.querySelector<HTMLButtonElement>('button[aria-label="Remove a"]')!.click()
    await settle()

    expect(written()).toStrictEqual([{ use: 'contains_any' }])
  })

  // Fails without: an untouched option stored as null, as "", or as an object written back changed, or taken for missing.
  it.each([null, '', { deep: [1] }])('writes %j back as stored while the check is untouched', async (stored) => {
    const { root, written, invalid } = await drawn({ use: 'host', limit: 1, odd: stored }, host)

    expect(root.querySelector('[aria-invalid="true"]')).toBeNull()
    expect(written()).toEqual([])
    expect(invalid.at(-1) ?? false).toBe(false)
  })
})
