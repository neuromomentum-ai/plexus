import { afterEach, describe, expect, it } from 'vitest'
import { createApp, h, nextTick, reactive, type App } from 'vue'
import type { Graph } from '../../graph/edit'
import type { Field, Given, GraphNode } from '../../types'
import CasesField from './CasesField.vue'

const CASES: Field = { key: 'cases', label: 'Cases', kind: 'cases', help: 'Tried in order. The first that holds names the port the run leaves by. Required.' }

const SORT: Given[] = [
  { path: 'text', type: 'string' },
  { path: 'structured', type: 'group' },
  { path: 'structured.count', type: 'integer' },
  { path: 'structured.urgent', type: 'boolean' },
  { path: 'structured.kind', type: 'string' },
  { path: 'structured.tags', type: 'string', list: true },
  { path: 'structured.score', type: 'any' },
  { path: 'structured.label', type: 'string' },
]

const node = (id: string, type: string, more: Partial<GraphNode> = {}): GraphNode => ({ id, type, known: true, trigger: false, calls_model: false, ports: ['out'], config: {}, ...more })

/** A chat trigger, the agent `sort`, then the condition `route` whose cases are drawn. */
const GRAPH: Graph = {
  nodes: [node('start', 'trigger.chat', { trigger: true }), node('sort', 'agent', { gives: SORT }), node('route', 'condition', { gives: [] })],
  edges: [
    { from: 'start', port: 'out', to: 'sort' },
    { from: 'sort', port: 'out', to: 'route' },
  ],
}

const URGENT = { port: 'urgent', path: 'nodes.sort.structured.urgent', equals: true }
const SMALL = { port: 'small', path: 'nodes.sort.structured.count', equals: '5' }
const REFUND = { port: 'refund', path: 'nodes.sort.structured.kind', in: ['refund', 'return'] }

let app: App | null = null

afterEach(() => {
  app?.unmount()
  app = null
  document.body.innerHTML = ''
})

async function drawn(value: unknown, more: { problems?: string[]; readOnly?: boolean } = {}): Promise<{ root: HTMLElement; sent: unknown[]; invalid: boolean[] }> {
  const root = document.createElement('div')
  document.body.append(root)
  const held = reactive<{ value: unknown }>({ value })
  const sent: unknown[] = []
  const invalid: boolean[] = []
  app = createApp({
    render: () =>
      h(CasesField, {
        field: CASES,
        value: held.value,
        id: 'cases',
        describedBy: '',
        nodeId: 'route',
        help: CASES.help!,
        changed: null,
        graph: GRAPH,
        problems: more.problems ?? [],
        readOnly: more.readOnly,
        onUpdate: (next: unknown) => {
          sent.push(next)
          held.value = next
        },
        onInvalid: (is: boolean) => invalid.push(is),
      }),
  })
  app.mount(root)
  await nextTick()

  return { root, sent, invalid }
}

const cases = (root: HTMLElement): HTMLFieldSetElement[] => [...root.querySelectorAll('fieldset')]
const legends = (root: HTMLElement): string[] => cases(root).map((one) => one.querySelector('legend')!.textContent!.trim())
const labelled = (within: ParentNode, label: string): HTMLInputElement => {
  const found = [...within.querySelectorAll('label')].find((one) => one.textContent?.trim() === label)!

  return document.getElementById(found.htmlFor) as HTMLInputElement
}
const compareOf = (within: ParentNode): HTMLSelectElement => within.querySelector<HTMLSelectElement>('select[aria-label="How it is compared"]')!

async function press(within: ParentNode, name: string): Promise<void> {
  ;[...within.querySelectorAll('button')].find((button) => button.textContent?.trim() === name)!.click()
  await nextTick()
  await nextTick()
}

async function type(box: HTMLInputElement, text: string): Promise<void> {
  box.value = text
  box.dispatchEvent(new Event('input'))
  await nextTick()
}

describe('CasesField', () => {
  // Fails without: a keyed map drawn as rows in its order, with nothing sent while it is only opened.
  it('draws a keyed map as rows and sends nothing when it is opened', async () => {
    const { root, sent, invalid } = await drawn({ urgent: URGENT, small: SMALL })

    expect(legends(root)).toEqual(['urgent', 'small'])
    expect(labelled(cases(root)[0]!, 'Leaves by').value).toBe('urgent')
    expect(cases(root)[0]!.querySelector('.cm-piece')!.textContent).toContain('sort › structured › urgent')
    expect(sent).toEqual([])
    expect(invalid).toEqual([])
    expect(root.textContent).toContain('When none holds, the run leaves by else.')
  })

  // Fails without: a case changed writing the cases as a list, each other case kept as it was, "5" still a text.
  it('writes the cases as a list once a case is changed, keeping a compared text a text', async () => {
    const { root, sent } = await drawn({ urgent: URGENT, small: SMALL })

    await type(labelled(cases(root)[0]!, 'Leaves by'), 'now')

    expect(sent).toEqual([[{ ...URGENT, port: 'now' }, SMALL]])
  })

  // Fails without: a stored value shown in the kind it has, and the note where it can never equal the value's type.
  it('shows a stored text compared with a whole number as a text, and says it is never equal', async () => {
    const { root } = await drawn([URGENT, SMALL])
    const small = cases(root)[1]!

    expect(compareOf(small).value).toBe('equals')
    expect(small.querySelector<HTMLInputElement>('input[aria-label="What it is compared with"]')!.value).toBe('5')
    expect(small.querySelector<HTMLSelectElement>('select[aria-label="Kind of the compared value"]')!.value).toBe('string')
    expect(small.textContent).toContain('sort › structured › count is a whole number, and is never equal to a text.')
    expect(cases(root)[0]!.textContent).not.toContain('never equal')
  })

  // Fails without: the note where a fraction is compared with a whole number, which it can never equal.
  it('says a fraction compared with a whole number is never equal', async () => {
    const { root } = await drawn([{ ...SMALL, equals: 2.5 }])

    expect(cases(root)[0]!.textContent).toContain('sort › structured › count is a whole number, and is never equal to 2.5.')
  })

  // Fails without: "is one of" drawn as a row a value.
  it('draws is one of as a row a value', async () => {
    const { root } = await drawn([REFUND])

    expect(compareOf(root).value).toBe('in')
    expect([...root.querySelectorAll<HTMLInputElement>('[data-row] input')].map((box) => box.value)).toEqual(['refund', 'return'])
  })

  // Fails without: a new case whose value is a list offered "is there" and "is not there" alone.
  it('offers a new case on a list "is there" and "is not there" alone', async () => {
    const { root, sent } = await drawn([URGENT])

    await press(root, 'Add a case')
    const added = cases(root)[1]!
    added.querySelector<HTMLButtonElement>('button[aria-haspopup="dialog"]')!.click()
    await nextTick()
    ;[...added.querySelectorAll<HTMLElement>('[role="option"]')].find((one) => one.textContent?.includes('structured › tags'))!.click()
    await nextTick()

    expect([...compareOf(added).options].map((option) => option.text)).toEqual(['is there', 'is not there'])
    expect(sent.at(-1)).toEqual([URGENT, { port: '', path: 'nodes.sort.structured.tags', exists: true }])
  })

  // Fails without: comparesOf() keeping a stored case's way of comparing among those of a group.
  it('keeps a stored case that compares a group for equality in its choice, and holds nothing back', async () => {
    const { root, sent, invalid } = await drawn([{ port: 'x', path: 'nodes.sort.structured', equals: 'a' }])

    expect([...compareOf(root).options].map((option) => option.value)).toEqual(['equals', 'exists', 'missing'])
    expect(compareOf(root).value).toBe('equals')
    expect(sent).toEqual([])
    expect(invalid).toEqual([])
  })

  // Fails without: a new case's value drawn again for the chosen type, a yes or no at "Choose", invalid, with no note of a kind.
  it('opens a new case on a yes or no at Choose, invalid until picked', async () => {
    const { root, invalid } = await drawn([SMALL])

    await press(root, 'Add a case')
    const added = cases(root)[1]!
    added.querySelector<HTMLButtonElement>('button[aria-haspopup="dialog"]')!.click()
    await nextTick()
    ;[...added.querySelectorAll<HTMLElement>('[role="option"]')].find((one) => one.textContent?.includes('structured › urgent'))!.click()
    await nextTick()
    await nextTick()

    const choice = added.querySelector<HTMLSelectElement>('select[aria-label="What it is compared with"]')!
    expect(choice.value).toBe('')
    expect(added.textContent).not.toContain('never equal')
    expect(invalid.at(-1)).toBe(true)

    choice.value = 'Yes'
    choice.dispatchEvent(new Event('change'))
    await nextTick()

    expect(invalid.at(-1)).toBe(false)
  })

  // Fails without: a server's sentence of case n under row n, and a gone path's under its "When", in words.
  it('says each problem under the case it names', async () => {
    const gone = { port: 'z', path: 'nodes.sort.zzz', exists: true }
    const { root } = await drawn([URGENT, { ...SMALL, port: '' }, gone], { problems: ['case 2 needs a port', 'case 10 needs a path', 'reads nodes.sort.zzz, and sort gives no zzz'] })

    expect(cases(root)[1]!.textContent).toContain('case 2 needs a port')
    expect(cases(root)[0]!.textContent).not.toContain('needs a port')
    expect(root.textContent).not.toContain('case 10')
    expect(cases(root)[2]!.textContent).toContain('When reads sort › zzz, and sort gives no zzz')
  })

  // Fails without: the "When" piece taken out by its ×, leaving "Choose a value" and the server's sentence for the case.
  it('takes a case\'s value out, back to Choose a value', async () => {
    const { root, sent } = await drawn([URGENT], { problems: ['case 1 needs a path'] })

    root.querySelector<HTMLButtonElement>('button[aria-label="Remove sort › structured › urgent"]')!.click()
    await nextTick()

    expect((sent.at(-1) as { path: string }[])[0]!.path).toBe('')
    expect(cases(root)[0]!.querySelector('button[aria-haspopup="dialog"]')!.textContent!.trim()).toBe('Choose a value')
    expect(cases(root)[0]!.textContent).toContain('case 1 needs a path')
  })

  // Fails without: the stored version's rows drawn as words with nothing to press.
  it('draws each case as words with no control when read only', async () => {
    const { root } = await drawn([URGENT, SMALL, REFUND], { readOnly: true })

    expect(root.querySelector('input, select, textarea, button')).toBeNull()
    expect(root.textContent).toContain('urgent')
    expect(root.textContent).toContain('sort › structured › kind')
    expect(root.textContent).toContain('is one of')
    expect(root.textContent).toContain('return')
  })

  // Fails without: an empty compared text drawn as two quotes, read only.
  it('draws an empty compared text as two quotes when read only', async () => {
    const { root } = await drawn([{ ...SMALL, equals: '' }], { readOnly: true })

    expect(root.querySelector('li')!.textContent).toContain('is "" (Text)')
  })

  // Fails without: a stored value rows cannot draw shown as stored, whose button empties it.
  it('shows what rows cannot draw as stored, and starts again with rows', async () => {
    const { root, sent } = await drawn([{ port: 'a', path: 'input.text', equals: 'x', matches: '/x/' }])

    expect(root.querySelector('input, textarea, select')).toBeNull()
    expect(root.textContent).toContain('Rows cannot draw this setting as it is stored.')

    await press(root, 'Start with rows')

    expect(sent).toEqual([[]])
    expect(root.textContent).toContain('Add a case')
  })

  // Fails without: no stored cases drawn as no row, ready for the first.
  it('draws no stored cases as no row', async () => {
    const { root } = await drawn(undefined)

    expect(cases(root)).toEqual([])
    expect(root.textContent).toContain('Add a case')
  })

  // Fails without: a case whose value was never given, or that is one of no value, written with no way of comparing, which the server refuses aloud.
  it('writes a case whose value was never given, or one of no value, with no way of comparing', async () => {
    const { root, sent } = await drawn([URGENT, REFUND])

    await press(root, 'Add a case')
    const added = cases(root)[2]!
    added.querySelector<HTMLButtonElement>('button[aria-haspopup="dialog"]')!.click()
    await nextTick()
    ;[...added.querySelectorAll<HTMLElement>('[role="option"]')].find((one) => one.textContent?.includes('structured › count'))!.click()
    await nextTick()
    await nextTick()

    const half = { port: '', path: 'nodes.sort.structured.count' }
    expect(sent).not.toContainEqual([URGENT, REFUND, { ...half, equals: '' }])
    expect(sent.at(-1)).toEqual([URGENT, REFUND, half])

    const removeFirst = async (): Promise<void> => {
      cases(root)[1]!.querySelector<HTMLButtonElement>('button[aria-label="Remove value 1"]')!.click()
      await nextTick()
    }

    await removeFirst()
    await removeFirst()

    expect(sent.at(-1)).toEqual([URGENT, { port: 'refund', path: REFUND.path }, half])
  })

  // Fails without: a stored case with no way of comparing drawn as a row of no value, not as stored, its map kept a map while only opened.
  it('draws a stored case with no way of comparing as a row and sends nothing', async () => {
    const { root, sent } = await drawn({ small: { port: 'small', path: 'nodes.sort.structured.count' }, urgent: URGENT }, { problems: ['case 1 needs exactly one of equals, in, matches or exists'] })

    expect(legends(root)).toEqual(['small', 'urgent'])
    expect(cases(root)[0]!.querySelector<HTMLInputElement>('input[aria-label="What it is compared with"]')!.value).toBe('')
    expect(cases(root)[0]!.textContent).toContain('case 1 needs exactly one')
    expect(cases(root)[0]!.textContent).not.toContain('never equal')
    expect(sent).toEqual([])
  })

  // Fails without: a stored text case of no value said under its box and reported invalid, its keyed map kept a map.
  it('says a stored text case of no value and sends nothing', async () => {
    const { root, sent, invalid } = await drawn({ kind: { port: 'kind', path: 'nodes.sort.structured.kind' }, urgent: URGENT })

    expect(cases(root)[0]!.textContent).toContain('Type the text to compare with.')
    expect(cases(root)[1]!.textContent).not.toContain('Type the text')
    expect(invalid).toEqual([true])
    expect(sent).toEqual([])
  })

  // Fails without: Move up changing the order the cases are tried in.
  it('moves a case up', async () => {
    const { root, sent } = await drawn([URGENT, SMALL])

    await press(cases(root)[1]!, 'Move up')

    expect(sent.at(-1)).toEqual([SMALL, URGENT])
    expect(legends(root)).toEqual(['small', 'urgent'])
  })
})

/** A step of a route: what a person does to the case at `at`, the last by default. */
type Step = (root: HTMLElement) => Promise<void>

const SENTENCES = ['Type the text to compare with.', 'This is not a number.', 'Choose yes or no.']
const [TEXT, NUMBER, CHOOSE] = SENTENCES as [string, string, string]
/** A value of any type, so the kind is chosen beside the box, and one of a text. */
const ANY = 'nodes.sort.structured.score'
const KIND = 'nodes.sort.structured.kind'

const caseAt = (root: HTMLElement, at: number): HTMLFieldSetElement => cases(root).at(at)!
const valueRowOf = (within: ParentNode, at = -1): HTMLElement => [...within.querySelectorAll<HTMLElement>('[data-row]')].at(at)!

async function pick(select: HTMLSelectElement, value: string): Promise<void> {
  select.value = value
  select.dispatchEvent(new Event('change'))
  await nextTick()
  await nextTick()
}

const path =
  (words: string): Step =>
  async (root) => {
    const row = caseAt(root, -1)
    row.querySelector<HTMLButtonElement>('button[aria-haspopup="dialog"]')!.click()
    await nextTick()
    ;[...row.querySelectorAll<HTMLElement>('[role="option"]')].find((one) => one.textContent?.includes(words))!.click()
    await nextTick()
    await nextTick()
  }
const added =
  (words: string): Step =>
  async (root) => {
    await press(root, 'Add a case')
    await path(words)(root)
  }
const kind =
  (value: string): Step =>
  (root) =>
    pick(caseAt(root, -1).querySelector<HTMLSelectElement>('select[aria-label="Kind of the compared value"]')!, value)
const typed =
  (text: string, at = -1): Step =>
  (root) =>
    type(caseAt(root, at).querySelector<HTMLInputElement>('input[aria-label="What it is compared with"]')!, text)
const chosen =
  (value: string): Step =>
  (root) =>
    pick(caseAt(root, -1).querySelector<HTMLSelectElement>('select[aria-label="What it is compared with"]')!, value)
const is =
  (value: string): Step =>
  (root) =>
    pick(compareOf(caseAt(root, -1)), value)
const port =
  (text: string, at: number): Step =>
  (root) =>
    type(labelled(caseAt(root, at), 'Leaves by'), text)
const moved =
  (at: number): Step =>
  (root) =>
    press(caseAt(root, at), 'Move up')
const removed =
  (at: number): Step =>
  (root) =>
    press(caseAt(root, at), 'Remove')
const valueAdded: Step = (root) => press(caseAt(root, -1), 'Add a value')
const valueKind =
  (value: string): Step =>
  (root) =>
    pick(valueRowOf(caseAt(root, -1)).querySelector<HTMLSelectElement>('select[id$="-kind"]')!, value)
const valueTyped =
  (text: string, at = -1): Step =>
  (root) =>
    type(valueRowOf(caseAt(root, -1), at).querySelector<HTMLInputElement>('input')!, text)

/**
 * A route to a case's compared value: where it starts, what is done, and then the cases sent last ('nothing' where
 * none were), the one sentence shown, and the last `invalid` reported (all of them where a list is given).
 */
interface Route {
  name: string
  start?: unknown
  steps: Step[]
  sent: unknown
  sentence: string | null
  invalid: boolean | boolean[]
  /** How many settings were sent in all, where a step must send none. */
  sends?: number
  /** What the compared box holds at the end. */
  box?: string
  /** That no setting sent at any step held an empty text, as "is" or in "is one of". */
  clean?: true
}

const any = (more: Record<string, unknown> = {}): Record<string, unknown> => ({ port: '', path: ANY, ...more })
const stored = (equals: unknown): Record<string, unknown>[] => [{ port: 'x', path: ANY, equals }]
const half = { port: 'x', path: KIND }

const ROUTES: Route[] = [
  { name: '1 a new case, nothing more', steps: [added('structured › kind')], sent: [{ port: '', path: KIND }], sentence: TEXT, invalid: true },
  { name: '2 a new case, "a" typed', steps: [added('structured › kind'), typed('a')], sent: [{ port: '', path: KIND, equals: 'a' }], sentence: null, invalid: false },
  { name: '2 a new case, "a" typed and deleted', steps: [added('structured › kind'), typed('a'), typed('')], sent: [{ port: '', path: KIND, equals: '' }], sentence: null, invalid: false },
  { name: '3 a new case, Number, nothing typed', steps: [added('structured › score'), kind('number')], sent: [any()], sentence: NUMBER, invalid: true, sends: 2 },
  { name: '4 a new case, Number then Text', steps: [added('structured › score'), kind('number'), kind('string')], sent: [any()], sentence: TEXT, invalid: true, sends: 2 },
  { name: '6 a new case, Yes', steps: [added('structured › score'), kind('boolean'), chosen('Yes')], sent: [any({ equals: true })], sentence: null, invalid: false },
  { name: '6 a new case, Yes then Text', steps: [added('structured › score'), kind('boolean'), chosen('Yes'), kind('string')], sent: [any()], sentence: TEXT, invalid: true },
  { name: '7 a new case, Number, "x" typed and deleted, Text', steps: [added('structured › score'), kind('number'), typed('x'), typed(''), kind('string')], sent: [any()], sentence: TEXT, invalid: true, clean: true },
  { name: '8 a new case, Number, 7, emptied', steps: [added('structured › score'), kind('number'), typed('7'), typed('')], sent: [any()], sentence: NUMBER, invalid: true, clean: true },
  { name: '8 a new case, Number, 7, emptied, Text', steps: [added('structured › score'), kind('number'), typed('7'), typed(''), kind('string')], sent: [any()], sentence: TEXT, invalid: true, clean: true },
  { name: '9 a new case, Number, 7, emptied, Yes or no', steps: [added('structured › score'), kind('number'), typed('7'), typed(''), kind('boolean')], sent: [any()], sentence: CHOOSE, invalid: true, clean: true },
  { name: '9 a new case, Number, 7, emptied, Yes or no, Text', steps: [added('structured › score'), kind('number'), typed('7'), typed(''), kind('boolean'), kind('string')], sent: [any()], sentence: TEXT, invalid: true, clean: true },
  { name: '10 a new case, is one of, a value added', steps: [added('structured › score'), is('in'), valueAdded], sent: [any()], sentence: TEXT, invalid: true, clean: true },
  { name: '10 a new case, is one of, a value added, is', steps: [added('structured › score'), is('in'), valueAdded, is('equals')], sent: [any()], sentence: TEXT, invalid: true, clean: true },
  { name: '11 a new case, is one of, "a" added, is', steps: [added('structured › score'), is('in'), valueAdded, valueTyped('a'), is('equals')], sent: [any({ equals: 'a' })], sentence: null, invalid: false },
  { name: '12 a new case, is one of, a value of Number with no number, is', steps: [added('structured › score'), is('in'), valueAdded, valueKind('number'), is('equals')], sent: [any()], sentence: TEXT, invalid: true, clean: true },
  { name: '13 a new case, Number, 5, Text', steps: [added('structured › score'), kind('number'), typed('5'), kind('string')], sent: [any({ equals: '5' })], sentence: null, invalid: false },
  { name: '14 a new case, "abc", Number, Text', steps: [added('structured › score'), typed('abc'), kind('number'), kind('string')], sent: [any({ equals: 'abc' })], sentence: null, invalid: false },
  { name: '15 a stored "", opened and left', start: stored(''), steps: [], sent: 'nothing', sentence: null, invalid: [] },
  { name: '16 a stored "", Number, Text', start: stored(''), steps: [kind('number'), kind('string')], sent: [{ port: 'x', path: ANY }], sentence: TEXT, invalid: true },
  { name: '17 a stored yes, Text', start: stored(true), steps: [kind('string')], sent: [{ port: 'x', path: ANY }], sentence: TEXT, invalid: true },
  { name: '17 a stored yes, Number', start: stored(true), steps: [kind('number')], sent: [{ port: 'x', path: ANY }], sentence: NUMBER, invalid: true },
  { name: '18 a stored 5, Text', start: stored(5), steps: [kind('string')], sent: [{ port: 'x', path: ANY, equals: '5' }], sentence: null, invalid: [] },
  { name: '19 a stored half-made case, opened and left', start: [half], steps: [], sent: 'nothing', sentence: TEXT, invalid: [true] },
  { name: '19 a stored half-made case beside a whole one, the whole one edited', start: [half, URGENT], steps: [port('now', 1)], sent: [half, { ...URGENT, port: 'now' }], sentence: TEXT, invalid: [true], sends: 1 },
  { name: '20 "a" given, a path of the same kind chosen', steps: [added('structured › kind'), typed('a'), path('structured › label')], sent: [{ port: '', path: 'nodes.sort.structured.label', equals: 'a' }], sentence: null, invalid: false },
  { name: '20 "a" given, a path of another fixed kind chosen', steps: [added('structured › kind'), typed('a'), path('structured › count')], sent: [{ port: '', path: 'nodes.sort.structured.count', equals: 'a' }], sentence: null, invalid: false },
  { name: '20 "a" given, a path of no fixed kind chosen', steps: [added('structured › kind'), typed('a'), path('structured › score')], sent: [any({ equals: 'a' })], sentence: null, invalid: false },
  { name: '20 a half-made case never touched, another path chosen', steps: [added('structured › kind'), path('structured › count')], sent: [{ port: '', path: 'nodes.sort.structured.count' }], sentence: NUMBER, invalid: true },
  { name: '20 a half-made case touched, another path chosen', steps: [added('structured › score'), kind('number'), typed('7'), typed(''), kind('string'), path('structured › kind')], sent: [{ port: '', path: KIND }], sentence: TEXT, invalid: true },
  { name: '21 "a" given, is one of, is', steps: [added('structured › kind'), typed('a'), is('in'), is('equals')], sent: [{ port: '', path: KIND, equals: 'a' }], sentence: null, invalid: false },
  { name: '21 "a" given, matches the pattern, is', steps: [added('structured › kind'), typed('a'), is('matches'), is('equals')], sent: [{ port: '', path: KIND }], sentence: TEXT, invalid: true },
  { name: '21 "a" given, is there, is', steps: [added('structured › kind'), typed('a'), is('exists'), is('equals')], sent: [{ port: '', path: KIND }], sentence: TEXT, invalid: true },
  { name: '21 "a" given, is not there, is', steps: [added('structured › kind'), typed('a'), is('missing'), is('equals')], sent: [{ port: '', path: KIND }], sentence: TEXT, invalid: true },
  { name: '22 a half-made case and a whole one, the whole one moved up', start: [half, URGENT], steps: [moved(1)], sent: [URGENT, half], sentence: TEXT, invalid: [true] },
  { name: '22 a half-made case and a whole one, moved up, the half-made one removed', start: [half, URGENT], steps: [moved(1), removed(1)], sent: [URGENT], sentence: null, invalid: [true, false] },
  // Fails without: the carry of "is one of" refusing an empty text as its first value.
  { name: 'r2 a stored in ["", "a"], is', start: [{ port: 'x', path: ANY, in: ['', 'a'] }], steps: [is('equals')], sent: [{ port: 'x', path: ANY }], sentence: TEXT, invalid: true },
  // Fails without: the carry of "is one of" giving its first value, a text.
  { name: 'r2 a stored in ["a", "b"], is', start: [{ port: 'x', path: ANY, in: ['a', 'b'] }], steps: [is('equals')], sent: [{ port: 'x', path: ANY, equals: 'a' }], sentence: null, invalid: false },
  // Fails without: the carry of "is one of" giving its first value, a number.
  { name: 'r2 a stored in [5], is', start: [{ port: 'x', path: ANY, in: [5] }], steps: [is('equals')], sent: [{ port: 'x', path: ANY, equals: 5 }], sentence: null, invalid: false },
  // Fails without: the carry of "is one of" refusing a typed and deleted first value, the empty text.
  { name: 'r3 is one of, a value typed and deleted, is', steps: [added('structured › score'), is('in'), valueAdded, valueTyped('a'), valueTyped(''), is('equals')], sent: [any()], sentence: TEXT, invalid: true },
  // Fails without: "is" to "is one of" carrying no value from a half-made case.
  { name: 'r5 a half-made case, is one of', steps: [added('structured › score'), is('in')], sent: [any()], sentence: null, invalid: false },
  // Fails without: "is" to "is one of" carrying no value from a case an emptied number left of no value.
  { name: 'r5 a number emptied, is one of', steps: [added('structured › score'), kind('number'), typed('7'), typed(''), is('in')], sent: [any()], sentence: null, invalid: false },
  // Fails without: a switch to Number reading the stored text, which is no number.
  { name: 'r6 a stored "paid", Number', start: stored('paid'), steps: [kind('number')], sent: [{ port: 'x', path: ANY }], sentence: NUMBER, invalid: true },
  // Fails without: a switch to Text carrying the text the box holds, not empty.
  { name: 'r6 a stored "paid", Number, Text', start: stored('paid'), steps: [kind('number'), kind('string')], sent: stored('paid'), sentence: null, invalid: false },
  // Fails without: a switch to Yes or no opening at Choose, holding none.
  { name: 'r6 a stored "paid", Yes or no', start: stored('paid'), steps: [kind('boolean')], sent: [{ port: 'x', path: ANY }], sentence: CHOOSE, invalid: true },
  // Fails without: the text box keeping a stored number's text through Yes or no, carried into Text.
  { name: 'r7 a stored 5, Yes or no, Text', start: stored(5), steps: [kind('boolean'), kind('string')], sent: stored('5'), sentence: null, invalid: false },
  // Fails without: a stored number emptied by typing leaving its case of no value.
  { name: 'r7 a stored 5 emptied', start: stored(5), steps: [typed('')], sent: [{ port: 'x', path: ANY }], sentence: NUMBER, invalid: [true] },
  // Fails without: a number typed after the box was emptied making the case whole again.
  { name: 'r7 a stored 5 emptied, 6', start: stored(5), steps: [typed(''), typed('6')], sent: stored(6), sentence: null, invalid: [true, false] },
  // Fails without: a switch to Text carrying no empty text out of an emptied number box.
  { name: 'r7 a stored 5 emptied, Text', start: stored(5), steps: [typed(''), kind('string')], sent: [{ port: 'x', path: ANY }], sentence: TEXT, invalid: true },
  // Fails without: noValue() writing nothing for a case already of no value.
  { name: 'r8 a stored half-made case, Number', start: [{ port: 'x', path: ANY }], steps: [kind('number')], sent: 'nothing', sentence: NUMBER, invalid: [true] },
  // Fails without: "is" to "is one of" carrying no value from a stored half-made case.
  { name: 'r8 a stored half-made case, is one of', start: [{ port: 'x', path: ANY }], steps: [is('in')], sent: [{ port: 'x', path: ANY }], sentence: null, invalid: false },
  // Fails without: an emptied number box giving none, so another path is written with no way of comparing.
  { name: 'r9 a number emptied, another path chosen', steps: [added('structured › score'), kind('number'), typed('7'), typed(''), path('structured › count')], sent: [{ port: '', path: 'nodes.sort.structured.count' }], box: '', sentence: NUMBER, invalid: true },
  // Fails without: chosen() keeping a touched case's control, of no value, under a path of another fixed kind.
  { name: 'r9 a number emptied, a text path chosen', steps: [added('structured › score'), kind('number'), typed('7'), typed(''), path('structured › kind')], sent: [{ port: '', path: KIND }], box: '', sentence: NUMBER, invalid: true },
  // Fails without: compared() drawing "is" new and of no value after an emptied number left for "matches the pattern".
  { name: 'r9 a number emptied, matches the pattern, is', steps: [added('structured › score'), kind('number'), typed('7'), typed(''), is('matches'), is('equals')], sent: [any()], sentence: TEXT, invalid: true },
  // Fails without: compared() drawing "is" new and of no value after an emptied number left for "is there".
  { name: 'r9 a number emptied, is there, is', steps: [added('structured › score'), kind('number'), typed('7'), typed(''), is('exists'), is('equals')], sent: [any()], sentence: TEXT, invalid: true },
  // Fails without: a number typed into an emptied box written as that number.
  { name: 'r9 a number emptied, 8', steps: [added('structured › score'), kind('number'), typed('7'), typed(''), typed('8')], sent: [any({ equals: 8 })], sentence: null, invalid: false },
  // Fails without: a number box typed into what is no number giving none.
  { name: 'r9 a number, then "7x"', steps: [added('structured › score'), kind('number'), typed('7'), typed('7x')], sent: [any()], box: '7x', sentence: NUMBER, invalid: true },
  // Fails without: the fraction typed after "7." making the case whole again.
  { name: 'r9 a number, then "7.", then "7.5"', steps: [added('structured › score'), kind('number'), typed('7'), typed('7.'), typed('7.5')], sent: [any({ equals: 7.5 })], sentence: null, invalid: false },
  // Fails without: a number of "is one of" emptied by typing sent no more, the others kept.
  { name: 'r9 a stored in [7, 9], the 9 emptied', start: [{ port: 'x', path: ANY, in: [7, 9] }], steps: [valueTyped('')], sent: [{ port: 'x', path: ANY, in: [7] }], sentence: NUMBER, invalid: [true] },
  // Fails without: the one number of "is one of" emptied by typing leaving a case with no way of comparing.
  { name: 'r9 a stored in [7], emptied', start: [{ port: 'x', path: ANY, in: [7] }], steps: [valueTyped('')], sent: [{ port: 'x', path: ANY }], sentence: NUMBER, invalid: [true] },
  // Fails without: an emptied one number leaving "is one of" no value to carry to "is".
  { name: 'r9 a stored in [7], emptied, is', start: [{ port: 'x', path: ANY, in: [7] }], steps: [valueTyped(''), is('equals')], sent: [{ port: 'x', path: ANY }], sentence: TEXT, invalid: true },
  // Fails without: the carry of "is one of" looking at bad, so a value after an emptied first number is not carried to "is".
  { name: 'r9 a stored in [7, 9], the 7 emptied, is', start: [{ port: 'x', path: ANY, in: [7, 9] }], steps: [valueTyped('', 0), is('equals')], sent: [{ port: 'x', path: ANY }], sentence: TEXT, invalid: true },
  // Fails without: casesToStore writing a moved case of no value as such, its last 5 not written.
  { name: 'r9 a stored 5 emptied beside a whole case, the whole one moved up', start: [{ port: 'x', path: ANY, equals: 5 }, URGENT], steps: [typed('', 0), moved(1)], sent: [URGENT, { port: 'x', path: ANY }], sentence: NUMBER, invalid: [true] },
  // Fails without: a number half typed, "7.", holding no value.
  { name: 'r9 a number, then "7."', steps: [added('structured › score'), kind('number'), typed('7'), typed('7.')], sent: [any()], box: '7.', sentence: NUMBER, invalid: true },
  // Fails without: noValue() writing nothing for a case already of no value as more that is no number is typed.
  { name: 'r9 a number, then "7x", then "7xy"', steps: [added('structured › score'), kind('number'), typed('7'), typed('7x'), typed('7xy')], sent: [any()], box: '7xy', sentence: NUMBER, invalid: true, sends: 4 },
  // Fails without: the flags following their cases when the whole one is removed.
  { name: 'r10 a stored half-made case beside a whole one, the whole one removed', start: [half, URGENT], steps: [removed(1)], sent: [half], sentence: TEXT, invalid: [true] },
  // Fails without: chosen() drawing an untouched "is one of" again with no value, its untyped value gone.
  { name: 'r11 is one of, a value never typed, another path chosen', steps: [added('structured › score'), is('in'), valueAdded, path('structured › kind')], sent: [{ port: '', path: KIND }], sentence: null, invalid: false },
  // Fails without: compared() drawing "matches the pattern" from a half-made case with an empty pattern.
  { name: 'r12 a stored half-made case, matches the pattern', start: [half], steps: [is('matches')], sent: [{ ...half, matches: '' }], sentence: null, invalid: false },
  // Fails without: compared() drawing "is" new and of no value when it leaves "matches the pattern".
  { name: 'r12 a stored half-made case, matches the pattern, is', start: [half], steps: [is('matches'), is('equals')], sent: [half], sentence: TEXT, invalid: true },
  // Fails without: "is there" written as exists: true.
  { name: 'r12 a stored half-made case, is there', start: [half], steps: [is('exists')], sent: [{ ...half, exists: true }], sentence: null, invalid: false },
  // Fails without: compared() drawing "is" new and of no value when it leaves "is there".
  { name: 'r12 a stored half-made case, is there, is', start: [half], steps: [is('exists'), is('equals')], sent: [half], sentence: TEXT, invalid: true },
  // Fails without: a case of no value in "is one of" written with no way of comparing.
  { name: 'r12 a stored half-made case, is one of', start: [half], steps: [is('in')], sent: [half], sentence: null, invalid: false },
  // Fails without: a number typed in a new case written as a number.
  { name: 'r13 a new case, Number, 7', steps: [added('structured › score'), kind('number'), typed('7')], sent: [any({ equals: 7 })], sentence: null, invalid: false },
  // Fails without: a value typed in a value row of "is one of" sent.
  { name: 'r13 a new case, is one of, "a" added', steps: [added('structured › score'), is('in'), valueAdded, valueTyped('a')], sent: [any({ in: ['a'] })], sentence: null, invalid: false },
  // Fails without: a switch to Number of a text that is no number making the case of no value.
  { name: 'r13 a new case, "abc", Number', steps: [added('structured › score'), typed('abc'), kind('number')], sent: [any()], sentence: NUMBER, invalid: true },
  // Fails without: a switch to Number of a stored empty text making the case of no value.
  { name: 'r13 a stored "", Number', start: stored(''), steps: [kind('number')], sent: [{ port: 'x', path: ANY }], sentence: NUMBER, invalid: true },
  // Fails without: compared() carrying nothing from an "is one of" of no value back to "is".
  { name: 'r13 a half-made case, is one of, is', steps: [added('structured › kind'), is('in'), is('equals')], sent: [{ port: '', path: KIND }], sentence: TEXT, invalid: true },
  // Fails without: compared() drawing "is" of no value when a half-made case leaves "matches the pattern".
  { name: 'r13 a half-made case, matches the pattern, is', steps: [added('structured › kind'), is('matches'), is('equals')], sent: [{ port: '', path: KIND }], sentence: TEXT, invalid: true },
  // Fails without: compared() drawing "is" of no value when a half-made case leaves "is there".
  { name: 'r13 a half-made case, is there, is', steps: [added('structured › kind'), is('exists'), is('equals')], sent: [{ port: '', path: KIND }], sentence: TEXT, invalid: true },
  // Fails without: compared() drawing "is" of no value when a half-made case leaves "is not there".
  { name: 'r13 a half-made case, is not there, is', steps: [added('structured › kind'), is('missing'), is('equals')], sent: [{ port: '', path: KIND }], sentence: TEXT, invalid: true },
]

describe('CasesField: every route to a compared value', () => {
  // Fails without: one predicate in ComparedValue for whether its text box holds a value, and "is one of" carrying only a given value.
  it.each(ROUTES)('$name', async (route) => {
    const { root, sent, invalid } = await drawn(route.start)

    for (const step of route.steps) {
      await step(root)
    }

    expect(route.sent === 'nothing' ? sent : sent.at(-1)).toEqual(route.sent === 'nothing' ? [] : route.sent)
    expect(SENTENCES.filter((sentence) => root.textContent!.includes(sentence))).toEqual(route.sentence === null ? [] : [route.sentence])
    const marked = [...root.querySelectorAll('[aria-invalid="true"]')].map((control) => document.getElementById(control.getAttribute('aria-describedby') ?? '')?.textContent?.trim())
    expect(marked).toEqual(route.sentence === null ? [] : [route.sentence])
    expect(Array.isArray(route.invalid) ? invalid : (invalid.at(-1) ?? false)).toEqual(route.invalid)
    if (route.sends !== undefined) {
      expect(sent).toHaveLength(route.sends)
    }
    if (route.box !== undefined) {
      expect(root.querySelectorAll<HTMLInputElement>('input[aria-label="What it is compared with"]')[0]!.value).toBe(route.box)
    }
    if (route.clean === true) {
      expect(sent.filter((setting) => (setting as Record<string, unknown>[]).some((one) => one.equals === '' || (Array.isArray(one.in) && one.in.includes(''))))).toEqual([])
    }
  })
})
