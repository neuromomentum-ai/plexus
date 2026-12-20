import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { createApp, h, nextTick, reactive, type App } from 'vue'
import { toForm, toCase, type CaseForm } from '../cases/form'
import { formOfTakes } from '../startFields'
import type { CaseData, FlowStart, InputTakes } from '../types'
import CaseFields from './CaseFields.vue'

const { get } = vi.hoisted(() => ({ get: vi.fn() }))

vi.mock('../api', async (original) => ({ ...(await original<typeof import('../api')>()), get }))

/** The flow order-note, started by hand: a whole number that is required, a text of two values. */
const ORDER_NOTE = [
  { name: 'order', type: 'integer', required: true },
  { name: 'tone', type: 'string', one_of: ['warm', 'plain'] },
]

const takesOf = (trigger: string, fields: unknown[] | null): InputTakes => ({ version: 5, trigger, source: null, on: [], named: [], fields })

const START: FlowStart = { at: '2026-12-16T09:12:00Z', by: 'manual', version: 5, source: null, event: null, subject: null, input: { text: 'Three items.', items: [{ title: 'A' }], ready: true } }

const caseOf = (turns: unknown[]): CaseData => ({ id: 'a', group: 'g', turns, checks: [], good: [], bad: [] })

let app: App | null = null

beforeEach(() => {
  get.mockReset().mockResolvedValue({ starts: [START] })
})

afterEach(() => {
  app?.unmount()
  app = null
  document.body.innerHTML = ''
})

/** The fields of a case whose turns are drawn by what `takes` names, with the faults said of them. */
async function drawn(turns: unknown[], takes: InputTakes, faults: Record<string, string[]> = {}): Promise<{ root: HTMLElement; form: CaseForm }> {
  const { fields, source } = formOfTakes(takes, [])
  const form = reactive(toForm(caseOf(turns), {}, [], fields, source)) as CaseForm
  const root = document.createElement('div')
  document.body.append(root)
  app = createApp({
    render: () => h(CaseFields, { form, registry: [], groups: [{ name: 'g', kind: '' }], faults, tried: null, idOf: (path: string) => `case-${path.replace(/\./g, '-')}`, takes, slug: 'order-note' }),
  })
  app.mount(root)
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
    const link = [...turnsOf(root).querySelectorAll('textarea')].filter((box) => box.id.endsWith('-link'))[1]!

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
    app?.unmount()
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

describe('CaseFields: a turn of an event whose kept fields could not be read', () => {
  // Fails without: the source marked unread by formOfTakes, and its sentence said in the place of "nothing names".
  it('says that the fields of the event could not be read', async () => {
    get.mockResolvedValue({ starts: [] })
    const takes: InputTakes = { version: 5, trigger: 'trigger.event', source: 'order-paid', on: [], named: [], fields: null }
    const { fields, source } = formOfTakes(takes, 'unread')
    const form = reactive(toForm(caseOf(['']), {}, [], fields, source)) as CaseForm
    const root = document.createElement('div')
    document.body.append(root)
    app = createApp({ render: () => h(CaseFields, { form, registry: [], groups: [{ name: 'g', kind: '' }], faults: {}, tried: null, idOf: (path: string) => `case-${path}`, takes, slug: 'order-note' }) })
    app.mount(root)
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
