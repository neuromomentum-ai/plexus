import { beforeEach, describe, expect, it, vi } from 'vitest'
import { h, nextTick, reactive } from 'vue'
import { NO_NODES, newCase, newExample, toForm, toCase, type CaseForm, type CaseNodes } from '../cases/form'
import { caseFromRun, type RunCase } from '../cases/fromRun'
import { formOfTakes } from '../startFields'
import type { CheckDetail, FlowStart, InputTakes } from '../types'
import CaseFields from './CaseFields.vue'
import { button, choose, controlNamed, describing, mountsApps, settle, type, words } from '../testing'
import { MAIL, MAIL_FIELDS } from './fields/testing'
import { askedAt, caseOf, LEFT_BY } from '../cases/testing'

const { get } = vi.hoisted(() => ({ get: vi.fn() }))

vi.mock('../api', async (original) => ({ ...(await original<typeof import('../api')>()), get }))

/** The flow order-note, started by hand: a whole number that is required, a text of two values. */
const ORDER_NOTE = [
  { name: 'order', type: 'integer', required: true },
  { name: 'tone', type: 'string', one_of: ['warm', 'plain'] },
]

const takesOf = (trigger: string, fields: unknown[] | null): InputTakes => ({ version: 5, trigger, source: null, on: [], named: [], fields })

const START: FlowStart = { at: '2026-12-16T09:12:00Z', by: 'manual', version: 5, source: null, event: null, subject: null, input: { text: 'Three items.', items: [{ title: 'A' }], ready: true } }

beforeEach(() => {
  get.mockReset().mockResolvedValue({ starts: [START] })
})

const { mount, unmount } = mountsApps()

/** The fields of a case whose turns are drawn by what `takes` names, with the faults said of them. */
async function drawn(turns: unknown[], takes: InputTakes, faults: Record<string, string[]> = {}): Promise<{ root: HTMLElement; form: CaseForm }> {
  const { fields, source } = formOfTakes(takes, [])
  const form = reactive(toForm(caseOf(turns), NO_NODES, fields, source)) as CaseForm
  const { root } = mount({
    render: () => h(CaseFields, { form, registry: [], graph: null, number: null, groups: [{ name: 'g', kind: '' }], faults, tried: null, idOf: (path: string) => `case-${path.replace(/\./g, '-')}`, takes, slug: 'order-note' }),
  })
  await vi.waitFor(() => expect(get.mock.calls.length > 0 || !['trigger.manual', 'trigger.schedule', 'trigger.webhook', 'trigger.record'].includes(takes.trigger ?? '')).toBe(true))
  await nextTick()
  await nextTick()

  return { root, form }
}

const turnsOf = (root: HTMLElement): HTMLElement => [...root.querySelectorAll('section')].find((section) => section.querySelector('h2')?.textContent === 'Turns')!
const describedBy = (element: Element): string[] => (element.getAttribute('aria-describedby') ?? '').split(' ').filter((id) => id !== '')
const textOf = (id: string): string => document.getElementById(id)?.textContent?.trim() ?? ''

describe('CaseFields: a turn', () => {
  // Fails without: the turns headed "Turns".
  it('heads the turns Turns', async () => {
    const { root } = await drawn(['Hello'], takesOf('trigger.manual', ORDER_NOTE))

    expect(root.querySelector(`[id="${turnsOf(root).getAttribute('aria-labelledby')}"]`)?.textContent).toBe('Turns')
  })

  // Fails without: the turn drawn by InputForm where the newest version names fields, whose version is said above them.
  it('draws the form of the fields the newest version names, and no JSON button', async () => {
    const { root } = await drawn([{ order: 1042 }], takesOf('trigger.manual', ORDER_NOTE))
    const turns = turnsOf(root)

    expect(turns.textContent).toContain('The fields are those version 5 names, the newest version of the flow.')
    expect(turns.querySelector('[role="group"]')?.getAttribute('aria-labelledby')).toBeTruthy()
    expect(textOf(turns.querySelector('[role="group"]')!.getAttribute('aria-labelledby')!)).toBe('Turn 1')
    expect((turns.querySelector('input[inputmode="numeric"]') as HTMLInputElement).value).toBe('1042')
    expect([...turns.querySelectorAll('button')].map((button) => button.textContent?.trim())).not.toContain('Give the turn a JSON object instead')
  })

  // Fails without: a turn of a flow that names no field drawn as its text box alone.
  it('draws one text box where the newest version names no field', async () => {
    const { root } = await drawn(['Hi'], takesOf('trigger.chat', null))
    const turns = turnsOf(root)

    expect(turns.querySelectorAll('textarea')).toHaveLength(1)
    expect(turns.querySelector('textarea')!.value).toBe('Hi')
    expect(turns.textContent).not.toContain('The fields are those version')
    expect(turns.querySelector('[role="group"]')).toBeNull()
  })

  // Fails without: the other keys' line under the box, after the help, naming the keys it does not show.
  it("names the stored keys the box does not show, after the box's help and before a fault", async () => {
    const { root } = await drawn([{ text: 'Hi', items: [1], ready: true }], takesOf('trigger.chat', null), { 'turns.0': ['Turn 1 does not fit the input of version 5: ready must be true or false.'] })
    const box = turnsOf(root).querySelector('textarea')!
    const [help, more, fault] = describedBy(box)
    const line = document.getElementById(more!)!

    expect(textOf(help!)).toBe('The run is given this as its text.')
    expect(line.textContent).toBe('The run is also given items and ready, which this box does not show.')
    expect([...line.querySelectorAll('code')].map((code) => code.textContent)).toEqual(['items', 'ready'])
    expect(textOf(fault!)).toBe('Turn 1 does not fit the input of version 5: ready must be true or false.')
  })

  // Fails without: the other keys' line drawn only where a key is not shown.
  it('draws no such line for a turn that holds its text alone', async () => {
    const { root } = await drawn([{ text: 'Plain' }], takesOf('trigger.chat', null))
    const box = turnsOf(root).querySelector('textarea')!

    expect(describedBy(box)).toHaveLength(1)
    expect(turnsOf(root).textContent).not.toContain('The run is also given')
  })

  // Fails without: a chat flow's text drawn as the turn's own box, under "Turn 1" and its line, before the other fields.
  it("draws a chat flow's text as the turn's box, then the fields it names, and writes what is typed there", async () => {
    const CHAT = [{ name: 'text', type: 'string', required: true }, { name: 'ready', type: 'boolean' }, { name: 'locale', type: 'string' }]
    const { root, form } = await drawn([{ text: 'My order came broken.', ready: true }], takesOf('trigger.chat', CHAT))
    const label = [...turnsOf(root).querySelectorAll('label')].find((one) => one.textContent?.trim() === 'Turn 1')!
    const box = document.getElementById(label.getAttribute('for')!) as HTMLTextAreaElement
    const ready = [...turnsOf(root).querySelectorAll('select')][0]!

    expect(box.tagName).toBe('TEXTAREA')
    expect(box.value).toBe('My order came broken.')
    expect(describedBy(box).map(textOf)).toContain('The run is given this as its text.')
    expect(box.compareDocumentPosition(ready) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy()
    expect(turnsOf(root).textContent).not.toContain('text Text')
    expect(turnsOf(root).querySelectorAll('[role="group"]')).toHaveLength(0)

    box.value = 'Can I get my money back?'
    box.dispatchEvent(new Event('input'))
    await nextTick()
    expect(toCase(form).turns).toEqual([{ text: 'Can I get my money back?', ready: true }])
  })

  // Fails without: the form described by the other keys' line, saying "form", and by the turn's fault that names no field it draws.
  it('names under the form the keys no field names, and says the fault of the turn there', async () => {
    const { root } = await drawn([{ order: 1042, channel: 'mail' }], takesOf('trigger.manual', ORDER_NOTE), { 'turns.0': ['a: turn 1 does not fit the input of version 5: notes is required'] })
    const group = turnsOf(root).querySelector('[role="group"]')!
    const [more, fault] = describedBy(group)

    expect(textOf(more!)).toBe('The run is also given channel, which this form does not show.')
    expect(textOf(fault!)).toBe('a: turn 1 does not fit the input of version 5: notes is required')
  })

  // Fails without: a refused turn's problem said under the box it names, and not in the turn's line.
  it('says a problem of a refused save under the box it names, and nothing more in the turn', async () => {
    const NEWS = [{ name: 'items', type: 'group', list: true, fields: [{ name: 'title', type: 'string', required: true }, { name: 'link', type: 'string', required: true }] }]
    const { root } = await drawn([{ items: [{ title: 'A', link: 'x' }, { title: 'B' }] }], takesOf('trigger.manual', NEWS), {
      'turns.0': ['a: turn 1 does not fit the input of version 5: items.1.link is required'],
    })
    const link = [...turnsOf(root).querySelectorAll('textarea')].filter((box) => box.id.endsWith('.link'))[1]!

    expect(link.getAttribute('aria-invalid')).toBe('true')
    expect(document.getElementById(`${link.id}--problem`)?.textContent?.trim()).toBe('items.1.link is required')
    expect(document.getElementById('case-turns-0-error')).toBeNull()
    expect(turnsOf(root).textContent).not.toContain('does not fit')
  })
})

describe('CaseFields: a turn typed in', () => {
  // Fails without: a field typed in marked as the person's, so it is written from the form and the others as stored.
  it('writes the field typed in from the form, and an untouched one as it was stored', async () => {
    const { root, form } = await drawn([{ order: 1042, tone: 5 }], takesOf('trigger.manual', ORDER_NOTE))
    const order = turnsOf(root).querySelector('input[inputmode="numeric"]') as HTMLInputElement

    order.value = '7'
    order.dispatchEvent(new Event('input'))
    await nextTick()

    expect(toCase(form).turns).toEqual([{ order: 7, tone: 5 }])
  })
})

describe('CaseFields: Fill it from an earlier run', () => {
  // Fails without: FillFromStart drawn above a turn of a flow started by hand, with the line of what a case keeps.
  it("is drawn above a turn of a flow started by hand, with the line of what a case keeps, and not for a chat flow's", async () => {
    const manual = await drawn([{ order: 1042 }], takesOf('trigger.manual', ORDER_NOTE))

    expect(get).toHaveBeenCalledWith('flows/order-note/starts')
    expect(turnsOf(manual.root).querySelector('select')?.id).toBeTruthy()
    expect(turnsOf(manual.root).querySelector('label')?.textContent).toBe('Fill it from an earlier run')
    expect(turnsOf(manual.root).textContent).toContain("A case keeps what these fields hold, and goes with the flow's export. Change what should not be kept.")
    unmount()
    document.body.innerHTML = ''
    get.mockClear()

    const chat = await drawn(['Hi'], takesOf('trigger.chat', null))

    expect(get).not.toHaveBeenCalled()
    expect(turnsOf(chat.root).textContent).not.toContain('Fill it from an earlier run')
  })

  // Fails without: a fill putting the run's text in the box and naming its other keys in the line under it.
  it('fills a turn of a flow with no list: the text in the box, the other keys named under it', async () => {
    const { root, form } = await drawn([''], takesOf('trigger.webhook', null))
    const choice = turnsOf(root).querySelector('select')!

    choice.value = '0'
    choice.dispatchEvent(new Event('change'))
    await nextTick()

    expect(turnsOf(root).querySelector('textarea')!.value).toBe('Three items.')
    expect(turnsOf(root).textContent).toContain('The run is also given items and ready, which this box does not show.')
    expect(toCase(form).turns).toEqual([{ items: [{ title: 'A' }], ready: true, text: 'Three items.' }])
  })

  // Fails without: turns drawn by a key of their own, so a turn's choice of a run moves up with it after a Remove.
  it('keeps the run a turn was filled from with that turn when the turn above it is removed', async () => {
    const { root } = await drawn(['First', 'Second'], takesOf('trigger.webhook', null))
    const second = turnsOf(root).querySelectorAll('select')[1]!

    second.value = '0'
    second.dispatchEvent(new Event('change'))
    await nextTick()
    turnsOf(root).querySelector<HTMLButtonElement>('button[aria-label]')!.click()
    await nextTick()

    expect(turnsOf(root).querySelectorAll('select')).toHaveLength(1)
    expect(turnsOf(root).querySelector('select')!.value).toBe('0')
    expect(turnsOf(root).querySelector('textarea')!.value).toBe('Three items.')
  })
})

describe('CaseFields: Fill it from a firing', () => {
  const FIRING: FlowStart = {
    at: '2026-12-15T14:20:00Z',
    by: 'record',
    version: null,
    source: 'orders',
    event: 'updated',
    subject: '1042',
    input: { record: 'orders', event: 'updated', key: '1042', fields: { id: 1042, status: 'paid' }, changed: ['status'] },
  }
  const record: InputTakes = {
    version: 5,
    trigger: 'trigger.record',
    source: 'orders',
    on: ['created', 'updated'],
    named: [{ name: 'id', type: 'integer', list: false }, { name: 'status', type: 'string', list: false }],
    fields: null,
  }

  // Fails without: a turn of a record's flow drawn as the form of what the record gives, filled from what its trigger caught.
  it("draws a turn of a record's flow as what the record gives, fills it from a firing and keeps the line of what a case keeps", async () => {
    get.mockResolvedValue({ starts: [FIRING] })
    const { root, form } = await drawn([''], record)
    const choice = turnsOf(root).querySelector('select')!

    expect(turnsOf(root).querySelector('label')?.textContent).toBe('Fill it from a firing')
    expect(turnsOf(root).textContent).toContain("A case keeps what these fields hold, and goes with the flow's export. Change what should not be kept.")
    expect(turnsOf(root).textContent).not.toContain('The run is given this as its text.')

    choice.value = '0'
    choice.dispatchEvent(new Event('change'))
    await nextTick()

    expect(turnsOf(root).textContent).not.toContain('The run is also given')
    expect(toCase(form).turns).toEqual([FIRING.input])
  })
})

describe("CaseFields: a turn of a flow that starts at the end of a flow's run", () => {
  // Fails without: such a turn drawn as the form of what the end of a flow gives, which writes the flow's name and does not list it as a key it does not show.
  it('is the form of the run, how it ended and the ticked fields, and keeps the flow its firing named', async () => {
    const input = { flow: 'order-follow-up', run: 3, status: 'done', failure: null, fields: { order: { id: 1042 } } }
    get.mockResolvedValue({ starts: [{ ...START, by: 'flow', version: null, source: 'order-follow-up', event: 'done', subject: '3', input }] })
    const { root, form } = await drawn([''], { version: 5, trigger: 'trigger.flow', source: 'order-follow-up', on: ['done'], named: [{ name: 'order.id', type: 'integer', list: false }], fields: null })
    await vi.waitFor(() => expect(turnsOf(root).querySelector('label')?.textContent).toBe('Fill it from a firing'))
    const choice = turnsOf(root).querySelector('select')!

    choice.value = '0'
    choice.dispatchEvent(new Event('change'))
    await nextTick()
    const id = controlNamed(turnsOf(root), 'id') as HTMLInputElement
    id.value = '7'
    id.dispatchEvent(new Event('input'))
    await nextTick()

    expect(turnsOf(root).textContent).not.toContain('The run is also given')
    expect(toCase(form).turns).toEqual([{ ...input, fields: { order: { id: 7 } } }])
  })
})

describe('CaseFields: a turn of an event whose kept fields could not be read', () => {
  // Fails without: the source marked unread by formOfTakes, and its sentence said in the place of "nothing names".
  it('says that the fields of the event could not be read', async () => {
    get.mockResolvedValue({ starts: [] })
    const takes: InputTakes = { version: 5, trigger: 'trigger.event', source: 'order-paid', on: [], named: [], fields: null }
    const { fields, source } = formOfTakes(takes, 'unread')
    const form = reactive(toForm(caseOf(['']), NO_NODES, fields, source)) as CaseForm
    const { root } = mount({ render: () => h(CaseFields, { form, registry: [], graph: null, number: null, groups: [{ name: 'g', kind: '' }], faults: {}, tried: null, idOf: (path: string) => `case-${path}`, takes, slug: 'order-note' }) })
    await nextTick()

    expect(turnsOf(root).textContent).toContain('The fields of the event order-paid could not be read: try once more, or reload the page.')
    expect(turnsOf(root).textContent).not.toContain('none has been caught yet')
  })
})

describe('CaseFields: a turn of an event nothing names', () => {
  // Fails without: the sentence that nothing names the event's fields in the place of a text box that would say the run is given a text.
  it('says that nothing names the fields of the event, and draws no box to type in', async () => {
    get.mockResolvedValue({ starts: [] })
    const { root } = await drawn([''], { version: 5, trigger: 'trigger.event', source: 'order-paid', on: [], named: [], fields: null })

    expect(turnsOf(root).textContent).toContain('Nothing says which fields the event order-paid holds: ')
    expect(turnsOf(root).querySelector('textarea, input, select')).toBeNull()
    expect(turnsOf(root).textContent).not.toContain('The run is given this as its text.')
  })
})

describe('CaseFields: a check', () => {
  const REGISTRY = [
    { name: 'contains_any', requires: ['phrases'], validates: true, fields: [{ key: 'phrases', label: 'Phrases', kind: 'list' as const, add: 'Add a phrase' }] },
    { name: 'no_new_numbers', requires: [], validates: false, fields: [] },
  ]

  async function withChecks(checks: Record<string, unknown>[], faults: Record<string, string[]> = {}): Promise<{ root: HTMLElement; form: CaseForm; typed: string[]; moved: string[] }> {
    const form = reactive(toForm({ ...caseOf(['Hi']), checks }, NO_NODES, null, null)) as CaseForm
    const typed: string[] = []
    const moved: string[] = []
    const { root } = mount({
      render: () =>
        h(CaseFields, {
          form,
          registry: REGISTRY,
          graph: { nodes: [], edges: [] },
          number: 4,
          groups: [{ name: 'g', kind: '' }],
          faults,
          tried: null,
          idOf: (path: string) => `case-${path.replace(/\./g, '-')}`,
          slug: 'order-note',
          onTyped: (path: string) => typed.push(path),
          onMoved: (path: string) => moved.push(path),
        }),
    })
    await nextTick()
    await nextTick()

    return { root, form, typed, moved }
  }
  const checksOf = (root: HTMLElement): HTMLElement => [...root.querySelectorAll('section')].find((section) => section.querySelector('h2')?.textContent === 'Its checks')!

  // Fails without: the options left as JSON boxes, or the line naming the version the nodes come from left out of the form.
  it("draws a check's options as its fields, says the version, and has no JSON box", async () => {
    const { root, form } = await withChecks([{ use: 'contains_any', phrases: ['a'], extra: 1 }])
    const checks = checksOf(root)

    expect(checks.textContent).toContain('Each is one of the checks the application registers, with the options that check takes.')
    expect(checks.textContent).not.toContain('The nodes and ports are those of version 4')
    expect(root.textContent).toContain('The nodes and ports are those of version 4, the newest version of the flow.')
    expect(checks.textContent).toContain('Add a phrase')
    expect(checks.textContent).toContain('Also stored in this check')
    expect(checks.textContent).not.toContain('Its other options')
    expect(checks.querySelector('textarea')).toBeNull()
    expect(toCase(form).checks).toEqual([{ use: 'contains_any', phrases: ['a'], extra: 1 }])
  })

  // Fails without: a fault of an option shown under no field, or the typed option not reported to the page.
  it('says the server\'s fault under the option, and tells the page of an option typed', async () => {
    const { root, form, typed } = await withChecks([{ use: 'contains_any', phrases: ['a'] }], { 'checks.0.phrases': ['Check 1 phrases must be a list of strings.'] })

    expect(root.querySelector('#case-checks-0-phrases')?.textContent).toContain('Check 1 phrases must be a list of strings.')
    const box = root.querySelector<HTMLInputElement>('#case-checks-0-phrases input')!
    box.value = 'b'
    box.dispatchEvent(new Event('input'))
    await nextTick()

    expect(typed).toEqual(['checks.0.phrases'])
    expect(toCase(form).checks).toEqual([{ use: 'contains_any', phrases: ['b'] }])
  })

  // Fails without: a check chosen anew losing the options typed, or the form not told that its place changed.
  it('keeps the options by their names when the check is chosen anew', async () => {
    const { root, form, moved } = await withChecks([{ use: 'contains_any', phrases: ['a'] }])
    const select = root.querySelector<HTMLSelectElement>('#case-checks-0-use')!

    select.value = 'no_new_numbers'
    select.dispatchEvent(new Event('change'))
    await nextTick()
    await nextTick()

    expect(moved).toEqual(['checks.0'])
    expect(toCase(form).checks).toEqual([{ use: 'no_new_numbers', phrases: ['a'] }])
    expect(checksOf(root).textContent).toContain('Others it is given')
  })
})

describe('CaseFields: a check that waits, and a row that is linked', () => {
  const HOST: CheckDetail = { name: 'host', requires: ['limit'], validates: true, fields: [] }
  const ask = { id: 'ask', type: 'agent', known: true, trigger: false, calls_model: false, ports: ['yes', 'no'], config: {} }

  async function mountedWith(check: Record<string, unknown>, registry: CheckDetail[]): Promise<{ root: HTMLElement; invalid: boolean[] }> {
    const form = reactive(toForm({ ...caseOf(['Hi']), checks: [check] }, NO_NODES, null, null)) as CaseForm
    const invalid: boolean[] = []
    const { root } = mount({
      render: () =>
        h(CaseFields, {
          form,
          registry,
          graph: { nodes: [ask], edges: [] },
          number: 1,
          groups: [{ name: 'g', kind: '' }],
          faults: { 'checks.0.limit': ['Check 1 limit must be a number.'] },
          tried: null,
          idOf: (path: string) => `case-${path.replace(/\./g, '-')}`,
          slug: 'f',
          onInvalid: (is: boolean) => invalid.push(is),
        }),
    })
    await nextTick()
    await nextTick()

    return { root, invalid }
  }

  // Fails without: the page is never told that a check waits for its port.
  it('says it is invalid while a check waits for a port, and valid once one is chosen', async () => {
    const { root, invalid } = await mountedWith({ use: 'left_by', node: 'ask' }, [LEFT_BY])

    expect(invalid.at(-1)).toBe(true)
    const port = [...root.querySelectorAll('select')].at(-1)!
    port.value = 'yes'
    port.dispatchEvent(new Event('change'))
    await nextTick()
    await nextTick()
    expect(invalid.at(-1)).toBe(false)
  })

  // Fails without: the version named under a check that picks a port, among the checks and not only by the examples.
  it('says the version among the checks under a check with a port', async () => {
    const { root } = await mountedWith({ use: 'left_by', node: 'ask', port: 'yes' }, [LEFT_BY])
    const checks = [...root.querySelectorAll('section')].find((section) => section.querySelector('h2')?.textContent === 'Its checks')!

    expect(checks.textContent).toContain('The nodes and ports are those of version 1, the newest version of the flow.')
  })

  // Fails without: the fault list's link to an option drawn as a row finds no element.
  it('gives the row of an option the id the fault list links to', async () => {
    const { root } = await mountedWith({ use: 'host', limit: 'x' }, [HOST])

    expect(root.querySelector('#case-checks-0-limit input, #case-checks-0-limit select, #case-checks-0-limit textarea')).not.toBeNull()
  })
})

describe('CaseFields: an example drawn as its parts', () => {
  const node = (id: string, type: string, ports: string[], config: Record<string, unknown> = {}) => ({ id, type, known: true, trigger: false, calls_model: false, ports, config })
  const graph = { nodes: [node('ask', 'agent', ['yes', 'no']), node('done', 'output', [], { data: { topic: 'x' } })], edges: [] }

  async function mountedWith(turns: unknown[], good: unknown[], faults: Record<string, string[]> = {}): Promise<{ root: HTMLElement; form: CaseForm; invalid: boolean[] }> {
    const form = reactive(toForm({ ...caseOf(turns), good }, NO_NODES, null, null)) as CaseForm
    const invalid: boolean[] = []
    const { root } = mount({
      render: () =>
        h(CaseFields, {
          form,
          registry: [],
          graph,
          number: 2,
          groups: [{ name: 'g', kind: '' }],
          faults,
          tried: null,
          idOf: (path: string) => `case-${path.replace(/\./g, '-')}`,
          slug: 'f',
          onInvalid: (is: boolean) => invalid.push(is),
        }),
    })
    await nextTick()
    await nextTick()

    return { root, form, invalid }
  }

  const examples = (root: HTMLElement): HTMLElement => [...root.querySelectorAll('section')].find((section) => section.querySelector('h2')?.textContent === 'Its examples')!

  // Fails without: the JSON box of the example stays, or its parts are not drawn.
  it('draws the parts of an example and no JSON box', async () => {
    const { root } = await mountedWith(['Hi'], [{ text: 'Yes.', ended_at: 'done', route: [{ node: 'ask', port: 'yes' }], topic: 'x' }])
    const text = examples(root).textContent!

    for (const part of ['Ended at', 'The way the run went', 'What the answer also holds', "The flow's own fixed text"]) {
      expect(text).toContain(part)
    }

    expect(text).not.toContain('More of the output')
    expect(text).not.toContain('JSON')
    expect(text).not.toContain('What the earlier turns answered')
  })

  // Fails without: an example opened and saved untouched would be written as a rebuilt copy.
  it('writes an untouched example as stored', async () => {
    const stored = [{ text: 'Yes.', ended_at: 'done', route: [{ node: 'ask', port: 'yes' }], topic: 'x', count: 5 }, 'plain']
    const { form } = await mountedWith(['Hi'], stored)

    expect(toCase(form).good).toEqual(stored)
  })

  // Fails without: a step chosen in the form would not reach the case written.
  it('writes a step added and a port chosen', async () => {
    const { root, form } = await mountedWith(['Hi'], ['Yes.'])

    button(examples(root), 'Add a step').click()
    await settle()
    const node = examples(root).querySelector('select[aria-label="Node of step 1"]') as HTMLSelectElement
    node.value = 'ask'
    node.dispatchEvent(new Event('change'))
    await settle()
    const port = examples(root).querySelector('select[aria-label="Port of step 1"]') as HTMLSelectElement
    port.value = 'no'
    port.dispatchEvent(new Event('change'))
    await settle()

    expect(toCase(form).good).toEqual([{ text: 'Yes.', route: [{ node: 'ask', port: 'no' }] }])
  })

  // Fails without: a step waiting for its port, or a value with no name, would be saved: the page is not told.
  it('says it is invalid while a step waits for a port, and valid once it is removed', async () => {
    const { root, invalid } = await mountedWith(['Hi'], [{ text: 'a', route: [{ node: 'ask', port: 'yes' }] }])
    const node = root.querySelector('select[aria-label="Node of step 1"]') as HTMLSelectElement

    expect(invalid.at(-1) ?? false).toBe(false)
    button(examples(root), 'Add a step').click()
    await settle()
    const added = root.querySelector('select[aria-label="Node of step 2"]') as HTMLSelectElement
    added.value = node.value
    added.dispatchEvent(new Event('change'))
    await settle()
    expect(invalid.at(-1)).toBe(true)
    button(examples(root), 'Remove step 2').click()
    await settle()
    expect(invalid.at(-1)).toBe(false)
    button(examples(root), 'Add a value').click()
    await settle()
    expect(invalid.at(-1)).toBe(true)
  })

  // Fails without: the earlier answers of a case of one turn offered, or those stored hidden.
  it('offers "Add an earlier answer" only where the case has more than one turn, and draws one wherever stored', async () => {
    const one = await mountedWith(['Hi'], ['x'])
    expect(examples(one.root).textContent).not.toContain('Add an earlier answer')
    unmount()
    document.body.innerHTML = ''

    const stored = await mountedWith(['Hi'], [{ text: 'a', earlier: [{ text: 'before', count: 2 }] }])
    expect(examples(stored.root).textContent).toContain('What the earlier turns answered')
    expect(examples(stored.root).textContent).toContain('Also stored in this example')
    expect([...examples(stored.root).querySelectorAll('textarea')].map((box) => box.value)).toEqual(['a', 'before'])
    unmount()
    document.body.innerHTML = ''

    const two = await mountedWith(['Hi', 'And?'], ['x'])
    button(examples(two.root), 'Add an earlier answer').click()
    await settle()
    expect([...examples(two.root).querySelectorAll('textarea')].map((box) => box.value)).toEqual(['x', ''])
  })

  // Fails without: changing one earlier output would change another, or lose the example's own text.
  it('changes the text of one earlier answer and leaves the others as they were', async () => {
    const { root, form } = await mountedWith(['Hi', 'And?'], [{ text: 'a', earlier: [{ text: 'one' }, { text: 'two', fixed: true }] }])
    const box = examples(root).querySelectorAll('textarea')[2] as HTMLTextAreaElement

    box.value = 'second'
    box.dispatchEvent(new Event('input'))
    await settle()

    expect(toCase(form).good).toEqual([{ text: 'a', earlier: [{ text: 'one' }, { text: 'second', fixed: true }] }])
  })

  // Fails without: an earlier answer stays after Remove, or focus is lost with the button.
  it('removes one earlier answer, keeps the rest, and focuses the add button', async () => {
    const { root, form } = await mountedWith(['Hi', 'And?'], [{ text: 'a', earlier: [{ text: 'one' }, { text: 'two' }] }])

    button(examples(root), 'Remove earlier answer 1').click()
    await settle()

    expect(toCase(form).good).toEqual([{ text: 'a', earlier: [{ text: 'two' }] }])
    await vi.waitFor(() => expect(document.activeElement).toBe(button(examples(root), 'Add an earlier answer')))
  })

  // Fails without: an earlier list stored as a text drawn as rows and written over, or never started again.
  it('shows earlier answers stored as something else as stored, and starts again with none', async () => {
    const { root, form } = await mountedWith(['Hi', 'And?'], [{ text: 'a', earlier: 'x' }])

    expect(examples(root).querySelector('pre')?.textContent).toContain('"x"')
    expect(examples(root).textContent).toContain('Rows cannot draw this setting as it is stored.')
    expect(toCase(form).good).toEqual([{ text: 'a', earlier: 'x' }])

    button(examples(root), 'Start with rows').click()
    await settle()
    expect(toCase(form).good).toEqual([{ text: 'a', earlier: [] }])
    expect(examples(root).querySelector('pre')).toBeNull()
  })

  // Fails without: every fault of an example would be sent to a field the form no longer draws.
  it('says a fault of the example under its text', async () => {
    const { root } = await mountedWith(['Hi'], ['x'], { 'good.0': ['Good example 1 is wrong.'] })

    expect(examples(root).textContent).toContain('Good example 1 is wrong.')
  })
})

describe('CaseFields: what a called flow answers', () => {
  const partOf = (root: HTMLElement, heading: string): HTMLElement | undefined => [...root.querySelectorAll('section')].find((section) => section.querySelector('h2')?.textContent === heading)
  /** Each node of a part: its id and what stands beside it. */
  const headsOf = (part: HTMLElement): string[][] => [...part.querySelectorAll('h3')].map((head) => [words(head), words(head.nextElementSibling)])

  async function mountedWith(asked: CaseNodes, subflows?: unknown, faults: Record<string, string[]> = {}): Promise<{ root: HTMLElement; form: CaseForm; said: string[] }> {
    const form = reactive(toForm({ ...caseOf(['Hi']), ...(subflows === undefined ? {} : { subflows }) }, asked, null, null)) as CaseForm
    const said: string[] = []
    const { root } = mount({
      render: () =>
        h(CaseFields, {
          form,
          registry: [],
          graph: null,
          number: null,
          groups: [{ name: 'g', kind: '' }],
          faults,
          tried: null,
          idOf: (path: string) => `case-${path.replace(/\./g, '-')}`,
          slug: 'f',
          onTyped: (path: string) => said.push(`typed ${path}`),
          onMoved: (path: string) => said.push(`moved ${path}`),
        }),
    })
    await settle()

    return { root, form, said }
  }

  // Fails without: the part drawn after the answers and only for a flow that calls another, each node by the flow it calls.
  it('stands under what the person answers, for a flow with a sub-flow node alone', async () => {
    const { root } = await mountedWith({ approvals: [{ id: 'review', flow: null }, { id: 'sign', flow: 'Customer note' }], subflows: [{ id: 'note', name: 'Customer note' }] })
    const headings = [...root.querySelectorAll('h2')].map(words)

    expect(headings.slice(headings.indexOf('What the person answers')).slice(0, 3)).toEqual(['What the person answers', 'What a called flow answers', 'Its checks'])
    expect(headsOf(partOf(root, 'What the person answers')!)).toEqual([['review', 'Approval'], ['sign', 'Approval in Customer note']])
    expect(words(partOf(root, 'What the person answers')!)).toContain('One of a called flow fails that call, and the node that calls leaves by failed.')
    expect(headsOf(partOf(root, 'What a called flow answers')!)).toEqual([['note', 'Sub-flow, calls Customer note']])

    expect(partOf((await mountedWith(askedAt(['review']))).root, 'What a called flow answers')).toBeUndefined()
  })

  // Fails without: a result added, chosen and removed in the form, the page told of each, and the focus following the press.
  it('takes a result added, changed and removed, and moves the focus with it', async () => {
    const { root, form, said } = await mountedWith(askedAt([], { note: 'Customer note' }), { note: ['failed'] })
    const part = partOf(root, 'What a called flow answers')!

    button(part, 'Add a result').click()
    await settle()
    const added = part.querySelectorAll('select')[1]!
    expect(document.activeElement).toBe(added)
    expect(toCase(form).subflows).toEqual({ note: ['failed', 'refused'] })
    expect([...part.querySelectorAll('legend')].map(words)).toEqual(['1. Failed', '2. Refused'])

    await choose(added, 'failed')
    part.querySelector<HTMLButtonElement>('button[aria-label="Remove result 1 for note"]')!.click()
    await settle()
    expect(document.activeElement).toBe(button(part, 'Add a result'))
    expect(toCase(form).subflows).toEqual({ note: ['failed'] })
    expect(said).toEqual(['typed subflows', 'typed subflows.note.1', 'moved subflows.note', 'typed subflows'])
  })

  // Fails without: the fault of a result with a field to lead to, marked as invalid and described by the sentence.
  it("says a fault at the result it is of, and one of the whole under the part's words", async () => {
    const { root } = await mountedWith(askedAt([], { note: 'Customer note' }), { note: ['refused', 'failed'] }, { 'subflows.note.1': ['Result 2 is wrong.'], subflows: ['The part is wrong.'] })
    const box = root.querySelector<HTMLSelectElement>('select#case-subflows-note-1')!

    expect(box.getAttribute('aria-invalid')).toBe('true')
    expect(describing(root, box)).toBe('Result 2 is wrong.')
    expect(describing(root, root.querySelector('#case-subflows')!)).toBe('The part is wrong.')
  })

  // Fails without: a row's box no longer marked invalid and described by its own error, or the error under another id.
  it("marks and describes the box of an approval's row and of a sub-flow's row by the error under it", async () => {
    const asked = askedAt(['review'], { note: 'Customer note' })
    const { root } = await mountedWith(asked, { note: ['refused'] }, { 'approvals.review.0': ['The note is wrong.'], 'subflows.note.0': ['The result is wrong.'] })
    button(root, 'Add an answer').click()
    await settle()

    for (const [box, id, sentence] of [
      [root.querySelector('textarea#case-approvals-review-0')!, 'case-approvals-review-0-error', 'The note is wrong.'],
      [root.querySelector('select#case-subflows-note-0')!, 'case-subflows-note-0-error', 'The result is wrong.'],
    ] as const) {
      expect([box.getAttribute('aria-invalid'), box.getAttribute('aria-describedby')]).toEqual(['true', id])
      expect(words(root.querySelector(`#${id}`))).toBe(sentence)
    }
  })
})

describe("CaseFields: a case of a mail trigger's flow", () => {
  // Fails without: the four fields of a mail drawn for its turn, and the mailbox written with what they hold.
  it("fills a case of a mail trigger's flow through the four fields", async () => {
    const { root, form } = await drawn([{ mailbox: 'support' }], { version: 5, trigger: 'trigger.mail', source: 'support', on: [], named: MAIL_FIELDS, fields: null })

    for (const [name, value] of Object.entries(MAIL)) {
      await type(controlNamed(turnsOf(root), name) as HTMLElement, value)
    }

    expect(toCase(form).turns).toEqual([{ mailbox: 'support', fields: MAIL }])
    expect(turnsOf(root).textContent).not.toContain('The run is also given')
  })
})

describe('CaseFields: a form filled from a run', () => {
  const node = (id: string, type: string, ports: string[]) => ({ id, type, known: true, trigger: false, calls_model: false, ports, config: {} })
  const graph = { nodes: [node('ask', 'agent', ['yes', 'no']), node('done', 'output', [])], edges: [] }
  const read = (over: Partial<RunCase> = {}): RunCase => ({
    run: { id: 812, started_at: '2026-12-13T12:31:00Z', version: 7, status: 'done' },
    turns: [{ text: 'Hi' }],
    earlier: [],
    answer: { text: 'Three items.', ended_at: 'done' },
    approvals: {},
    subflows: {},
    steps: [],
    ...over,
  })

  async function mountedWith(over: Partial<RunCase> = {}, takes: InputTakes | null = null, faults: Record<string, string[]> = {}) {
    const { fields, source } = takes === null ? { fields: null, source: null } : formOfTakes(takes, [])
    const form = reactive(caseFromRun(read(over), newCase(['g'], askedAt(['sign'], { call: 'Note' }), fields, source))) as CaseForm
    const invalid: boolean[] = []
    const moved: string[] = []
    const { root } = mount({
      render: () =>
        h(CaseFields, {
          form,
          registry: [],
          graph,
          number: 2,
          groups: [{ name: 'g', kind: '' }],
          faults,
          tried: null,
          idOf: (path: string) => `case-${path.replace(/\./g, '-')}`,
          takes,
          slug: 'order-note',
          onInvalid: (is: boolean) => invalid.push(is),
          onMoved: (prefix: string) => moved.push(prefix),
        }),
    })
    await settle()

    return { root, form, invalid, moved }
  }

  const section = (root: HTMLElement, heading: string): HTMLElement => [...root.querySelectorAll('section')].find((one) => one.querySelector('h2')?.textContent === heading)!
  /** The boxes of the examples by their legends, and the switch of the choice, in the order drawn. */
  const drawnOrder = (root: HTMLElement): string[] => [...section(root, 'Its examples').querySelectorAll('legend, [role="radiogroup"]')].map((one) => (one.matches('legend') ? words(one) : 'switch'))
  const boxOf = (root: ParentNode, legend: string): HTMLElement => [...root.querySelectorAll('fieldset')].find((one) => words(one.querySelector('legend')) === legend)!

  async function press(root: HTMLElement, name: string): Promise<void> {
    button(root, name).click()
    await settle()
  }

  /** A step of the node with ports and no port chosen, which holds the save. */
  async function addWaitingStep(box: HTMLElement): Promise<void> {
    button(box, 'Add a step').click()
    await settle()
    await choose(box.querySelector<HTMLElement>('select[aria-label="Node of step 1"]')!, 'ask')
  }

  // Fails without: the run's answer is not shown, or stands after the examples it is chosen for.
  it('shows the box of the answer and the choice before the first example', async () => {
    const { root } = await mountedWith()

    expect(drawnOrder(root)).toEqual(['The answer of run 812', 'switch', 'Good example 1', 'Bad example 1'])
  })

  // Fails without: a choice leaves the answer out of the lists, keeps what was said of the rows that moved, or drops the focus.
  it('puts the answer first of the chosen side, with the switch after it and in focus, both ways', async () => {
    const { root, form, moved } = await mountedWith()
    await press(root, 'A bad example')

    expect(drawnOrder(root)).toEqual(['Good example 1', 'Bad example 1', 'switch'])
    expect(boxOf(root, 'Bad example 1').querySelector('textarea')!.value).toBe('Three items.')
    expect(boxOf(root, 'Bad example 1').querySelector<HTMLSelectElement>('select[id$="-ended"]')!.value).toBe('done')
    expect(moved).toEqual(['answer', 'good', 'bad'])
    expect(document.activeElement).toBe(button(root, 'A bad example'))

    await press(root, 'A good example')

    expect(drawnOrder(root)).toEqual(['Good example 1', 'switch', 'Bad example 1'])
    expect(form.good.map((one) => one.text)).toEqual(['Three items.'])
    expect(document.activeElement).toBe(button(root, 'A good example'))
  })

  // Fails without: a part that waits leaves a mark at its old place, which holds the save for ever, or loses the one at its new place.
  it.each([
    ['its own part', 'Bad example 1', 'Good example 1'],
    ['a part of an earlier answer', 'Earlier answer 1', 'Earlier answer 1'],
  ])('holds the save for %s that waits, where the choice put it', async (_what, from, to) => {
    const { root, invalid } = await mountedWith({ turns: [{ text: 'a' }, { text: 'b' }], earlier: [{ text: 'First' }] })
    await press(root, 'A bad example')
    await addWaitingStep(boxOf(root, from))

    expect(invalid.at(-1)).toBe(true)

    await press(root, 'A good example')

    expect(invalid.at(-1)).toBe(true)

    await press(boxOf(root, to), 'Remove step 1')

    expect(invalid.at(-1)).toBe(false)
  })

  // Fails without: the switch or the box stays for an answer the person removed, so the next choice brings it back.
  it('draws no box and no switch once the answer\'s example is removed', async () => {
    const { root, form } = await mountedWith()
    await press(root, 'A good example')
    await press(root, 'Remove good example 1')

    expect(form.from!.side).toBe('gone')
    expect(drawnOrder(root)).toEqual(['Bad example 1'])
  })

  // Fails without: a run with no answer offers a choice, or says nothing of why both examples are to be written.
  it('says why there is no answer to mark in place of the box and the choice', async () => {
    const { root } = await mountedWith({ run: { id: 812, started_at: null, version: 7, status: 'refused' }, answer: null })

    expect(words(section(root, 'Its examples'))).toContain('Run 812 was refused, so it has no answer to mark. Write both examples.')
    expect(drawnOrder(root)).toEqual(['Good example 1', 'Bad example 1'])
  })

  // Fails without: a save with neither side says nothing beside the choice.
  it('says the fault of the choice under the switch', async () => {
    const { root } = await mountedWith({}, null, { answer: ['Say which.'] })

    expect(describing(root, root.querySelector('[role="radiogroup"]')!)).toBe('Say which.')
  })

  // Fails without: rows the run filled read as written by the person, or an empty part claims the run filled it.
  it.each([
    ['What the person answers', 'approvals', { sign: [{ answer: 'no' }] }, 'Filled with the answers given in run 812. Change them if the case should answer otherwise.'],
    ['What a called flow answers', 'subflows', { call: ['failed'] }, 'Filled with the calls that were refused or failed in run 812. Change them if the case should answer otherwise.'],
  ])('ends "%s" with where its rows came from, only where the run gave one', async (heading, key, rows, line) => {
    const filled = await mountedWith({ [key]: rows })

    expect(words([...section(filled.root, heading).querySelectorAll('p')].at(-1))).toBe(line)
    unmount()
    document.body.innerHTML = ''

    expect(words((await mountedWith()).root)).not.toContain(line)
  })

  // Fails without: a chat flow's form filled from a run does not say that a case keeps what was given, or a form says it twice.
  it.each([
    ["a chat flow's, which has no list to fill from", takesOf('trigger.chat', null)],
    ['one with "Fill it from an earlier run"', takesOf('trigger.manual', ORDER_NOTE)],
  ])('says once what a case keeps in a form that is %s', async (_what, takes) => {
    const { root } = await mountedWith({}, takes)
    await vi.waitFor(() => expect(section(root, 'Turns').textContent).toContain('A case keeps what these fields hold'))

    expect(section(root, 'Turns').textContent!.split('A case keeps what these fields hold')).toHaveLength(2)
  })

  // Fails without: the sentence goes with "Fill it from an earlier run" where the flow has no run to fill from, so nothing says it.
  it('says what a case keeps where there is no run to fill a turn from', async () => {
    get.mockResolvedValue({ starts: [] })
    const { root } = await mountedWith({ turns: [{ order: 1 }, { order: 2 }] }, takesOf('trigger.manual', ORDER_NOTE))
    await vi.waitFor(() => expect(section(root, 'Turns').textContent).toContain('A case keeps what these fields hold'))

    expect(section(root, 'Turns').textContent!.split('A case keeps what these fields hold')).toHaveLength(2)
  })

  // Fails without: a later turn with nothing listed puts the sentence in the lead, beside the one under the first turn's list.
  it('says once what a case keeps where only a later turn has no run to fill from', async () => {
    get.mockResolvedValueOnce({ starts: [{ by: 'manual', at: null, version: 1, input: {} }] }).mockResolvedValue({ starts: [] })
    const { root } = await mountedWith({ turns: [{ order: 1 }, { order: 2 }] }, takesOf('trigger.manual', ORDER_NOTE))
    await vi.waitFor(() => expect(section(root, 'Turns').textContent).toContain('Fill it from an earlier run'))
    await settle()

    expect(section(root, 'Turns').textContent!.split('A case keeps what these fields hold')).toHaveLength(2)
  })

  // Fails without: a form with no run gains a line, a choice, or a key that its kept edits would hold.
  it('draws nothing of a run for a case that was not filled from one', async () => {
    const form = reactive(toForm(caseOf(['Hi']), askedAt(['sign']), null, null)) as CaseForm
    form.good = [newExample()]
    const { root } = mount({ render: () => h(CaseFields, { form, registry: [], graph, number: 2, groups: [], faults: {}, tried: null, idOf: (path: string) => path, takes: takesOf('trigger.chat', null), slug: 'f' }) })
    await settle()

    expect(root.querySelector('[role="radiogroup"]')).toBeNull()
    expect(root.textContent).not.toContain('A case keeps what these fields hold')
    expect(root.textContent).not.toContain('Filled with')

    await press(root, 'Remove good example 1')

    expect('from' in form).toBe(false)
  })
})
