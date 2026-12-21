import { afterEach, describe, expect, it } from 'vitest'
import { createApp, h, nextTick, reactive, type App } from 'vue'
import type { OptionContext } from '../registry'
import type { GuardDetail, Registry } from '../types'
import GuardOptions from './GuardOptions.vue'

const WITHHOLD: GuardDetail = {
  name: 'withhold',
  requires: ['pattern', 'fallback'],
  fields: [
    { key: 'pattern', label: 'Pattern', kind: 'pattern' },
    { key: 'fallback', label: 'Fallback', kind: 'long_text' },
  ],
  validates: true,
}
const MONEY: GuardDetail = { name: 'money', requires: ['currency', 'strict'], fields: [], validates: false }
const TENDER: GuardDetail = { name: 'tender', requires: ['lang', 'pattern'], fields: [{ key: 'pattern', label: 'Pattern', kind: 'pattern' }], validates: true }
const LIMIT: GuardDetail = { name: 'limit', requires: [], fields: [{ key: 'most', label: 'Most', kind: 'number' }], validates: false }
const CEILING: GuardDetail = { name: 'ceiling', requires: [], fields: [{ key: 'most', label: 'Most', kind: 'number' }], validates: false }
const TWINS: GuardDetail = {
  name: 'twins',
  requires: ['fallback', 'fallback_text'],
  fields: [
    { key: 'fallback', label: 'Fallback', kind: 'text' },
    { key: 'fallback_text', label: 'Fallback text', kind: 'text' },
  ],
  validates: false,
}

const REGISTRY = { guards: ['withhold', 'money', 'tender', 'limit', 'ceiling', 'twins'], guard_details: [WITHHOLD, MONEY, TENDER, LIMIT, CEILING, TWINS] } as unknown as Registry
const CONTEXT: OptionContext = { registry: REGISTRY, knowledge: [], skills: [], graph: { nodes: [] } }

let app: App | null = null

afterEach(() => {
  app?.unmount()
  app = null
  document.body.innerHTML = ''
})

interface Drawn {
  root: HTMLElement
  sent: Record<string, unknown>[]
  invalid: boolean[]
  give: (config: Record<string, unknown>) => Promise<void>
  /** The node's problems, as the draft's check answers them. */
  say: (problems: string[]) => Promise<void>
}

/** The block as a node's form holds it: what it sends becomes the node's config. */
async function drawn(config: Record<string, unknown>, stored: Record<string, unknown> | null = config, problems: string[] = []): Promise<Drawn> {
  const root = document.createElement('div')
  document.body.append(root)
  const held = reactive<{ config: Record<string, unknown>; problems: string[] }>({ config, problems })
  const sent: Record<string, unknown>[] = []
  const invalid: boolean[] = []
  app = createApp({
    render: () =>
      h(GuardOptions, {
        config: held.config,
        problems: held.problems,
        own: ['use', 'text'],
        registry: REGISTRY,
        context: CONTEXT,
        stored,
        versionNumber: 1,
        id: 'guard',
        nodeId: 'guard_1',
        onUpdate: (next: Record<string, unknown>) => {
          sent.push(next)
          held.config = next
        },
        onInvalid: (is: boolean) => invalid.push(is),
      }),
  })
  app.mount(root)
  await settle()

  /** A config the block did not make, as the guard's choice beside it gives one. */
  const give = async (next: Record<string, unknown>): Promise<void> => {
    held.config = next
    await settle()
  }

  const say = async (now: string[]): Promise<void> => {
    held.problems = now
    await settle()
  }

  return { root, sent, invalid, give, say }
}

const settle = async (): Promise<void> => {
  await nextTick()
  await nextTick()
}
const control = (root: HTMLElement, label: string): HTMLInputElement =>
  document.getElementById([...root.querySelectorAll('label')].find((one) => one.textContent?.trim() === label)!.htmlFor) as HTMLInputElement
/** Each option row as its name and the kind it is asked as, in the order the rows stand. */
const rows = (root: HTMLElement): [string, string][] =>
  [...root.querySelectorAll('label')]
    .filter((one) => one.textContent?.trim() === 'Asked as')
    .map((label) => {
      const select = document.getElementById(label.htmlFor) as HTMLSelectElement
      const row = select.closest<HTMLElement>('[role="group"]')!

      return [document.getElementById(row.getAttribute('aria-labelledby')!)!.textContent!.trim(), select.selectedOptions[0]!.textContent!.trim()]
    })
const typeInto = async (element: HTMLInputElement, text: string): Promise<void> => {
  element.value = text
  element.dispatchEvent(new Event('input'))
  await settle()
}
const UNSAID = "Your application has not said what this guard's options are."

describe('GuardOptions', () => {
  // Fails without: withhold's options drawn by its own fields under the guard's name, with no row, nothing sent on mounting.
  it('draws withhold by its fields', async () => {
    const { root, sent } = await drawn({ use: 'withhold', pattern: '/\\d{4}/', fallback: 'Withheld.' })

    expect(root.textContent).toContain('Options of withhold')
    expect(control(root, 'Pattern').value).toBe('/\\d{4}/')
    expect(rows(root)).toEqual([])
    expect(root.textContent).not.toContain(UNSAID)
    expect(root.textContent).not.toContain('Add an option')
    expect(sent).toEqual([])
  })

  // Fails without: a field's edit written in its key's place, the node's other keys as they are.
  it("writes a field's value into the node's config", async () => {
    const { root, sent } = await drawn({ use: 'withhold', text: 'Hi', pattern: '/a/', fallback: 'No.' })

    await typeInto(control(root, 'Pattern'), '/b/')

    expect(sent.map((config) => Object.entries(config))).toEqual([
      [
        ['use', 'withhold'],
        ['text', 'Hi'],
        ['pattern', '/b/'],
        ['fallback', 'No.'],
      ],
    ])
  })

  // Fails without: a guard that says no fields drawn as rows, its required options first, with the sentence of the table.
  it('draws a guard with no fields by rows', async () => {
    const { root, sent } = await drawn({ use: 'money', text: 'Hi', strict: true })

    expect(root.textContent).toContain('Options of money')
    expect(rows(root)).toEqual([
      ['currency', 'Text'],
      ['strict', 'Yes or no'],
    ])
    expect(root.textContent).toContain(UNSAID)
    expect(sent).toEqual([])
  })

  // Fails without: a required option that no field names drawn as a row after the fields.
  it('asks after its fields for a required option no field names', async () => {
    const { root } = await drawn({ use: 'tender', pattern: '/a/' })

    expect(control(root, 'Pattern').compareDocumentPosition(control(root, 'Asked as')) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy()
    expect(rows(root)).toEqual([['lang', 'Text']])
    expect(root.textContent).not.toContain(UNSAID)
    expect(root.textContent).not.toContain('Add an option')
  })

  // Fails without: rows that have sent nothing drawn again only from options that differ, so a field's edit keeps a kind chosen.
  it('keeps the kind of a row through an edit of a field', async () => {
    const { root } = await drawn({ use: 'tender', pattern: '/a/' })
    const kind = document.getElementById([...root.querySelectorAll('label')].find((one) => one.textContent?.trim() === 'Asked as')!.htmlFor) as HTMLSelectElement

    kind.value = 'Number'
    kind.dispatchEvent(new Event('change'))
    await settle()
    await typeInto(control(root, 'Pattern'), '/b/')

    expect(rows(root)).toEqual([['lang', 'Number']])
  })

  // Fails without: a key of a guard that says fields, which no field names and the guard does not require, drawn by no row and kept when a field changes.
  it('leaves a stored key nobody describes beside the fields to the node, and keeps it', async () => {
    const { root, sent } = await drawn({ use: 'withhold', pattern: '/a/', fallback: 'No.', extra: 1 })

    expect(rows(root)).toEqual([])
    await typeInto(control(root, 'Fallback'), 'Withheld.')

    expect(sent).toEqual([{ use: 'withhold', pattern: '/a/', fallback: 'Withheld.', extra: 1 }])
  })

  // Fails without: such a key removed since the version shown left to the node to say, so it is said once.
  it('says nothing of such a key removed since the version shown', async () => {
    const { root } = await drawn({ use: 'withhold', pattern: '/a/', fallback: 'No.' }, { use: 'withhold', pattern: '/a/', fallback: 'No.', extra: 1 })

    expect(root.textContent).not.toContain('in version 1')
  })

  // Fails without: the options drawn again by the guard chosen, the earlier guard's keys kept as its rows.
  it('redraws the options when the guard is changed', async () => {
    const { root, sent, give } = await drawn({ use: 'withhold', pattern: '/a/', fallback: 'No.' })

    await give({ use: 'money', pattern: '/a/', fallback: 'No.' })

    expect(root.textContent).toContain('Options of money')
    expect(rows(root)).toEqual([
      ['currency', 'Text'],
      ['strict', 'Text'],
      ['pattern', 'Text'],
      ['fallback', 'Text'],
    ])
    expect(sent).toEqual([])
  })

  // Fails without: a field's fault holding the save, and leaving with the guard it was of.
  it("lets a field's fault go with its guard", async () => {
    const { root, invalid, give } = await drawn({ use: 'limit', most: 3 })
    const box = control(root, 'Most')

    Object.defineProperty(box, 'validity', { value: { badInput: true }, configurable: true })
    await typeInto(box, '')
    await give({ use: 'money', most: 3 })

    expect(invalid).toEqual([true, false])
  })

  // Fails without: every fault of the earlier guard's fields dropped with it, also one of a key the new guard's field has.
  it("lets a field's fault go with its guard where the new guard has a field of that key", async () => {
    const { root, invalid, give } = await drawn({ use: 'limit', most: 3 })
    const box = control(root, 'Most')

    Object.defineProperty(box, 'validity', { value: { badInput: true }, configurable: true })
    await typeInto(box, '')
    await give({ use: 'ceiling', most: 3 })

    expect(invalid).toEqual([true, false])
  })

  /** The words of the elements that describe a control. */
  const describing = (control: Element): string =>
    (control.getAttribute('aria-describedby') ?? '')
      .split(' ')
      .map((id) => document.getElementById(id)?.textContent?.trim() ?? '')
      .join(' ')

  // Fails without: a guard's field saying its value differs from the version shown, tied to its control, and nothing untouched.
  it('says a field changed since the version shown', async () => {
    const { root } = await drawn({ use: 'withhold', pattern: '/a/', fallback: 'No.' })

    expect(root.textContent).not.toContain('in version 1')
    await typeInto(control(root, 'Pattern'), '/b/')

    expect(describing(control(root, 'Pattern'))).toContain('Pattern is “/a/” in version 1.')
  })

  // Fails without: an option row saying its value differs from the version shown, tied to its value.
  it('says an option row changed since the version shown', async () => {
    const { root } = await drawn({ use: 'money', currency: 'EUR', strict: true })

    await typeInto(control(root, 'Value'), 'USD')

    expect(describing(control(root, 'Value'))).toContain('currency is “EUR” in version 1.')
  })

  // Fails without: an option removed said as it stands in the version shown.
  it('says an option removed since the version shown', async () => {
    const { root, sent } = await drawn({ use: 'money', currency: 'EUR', strict: true, note: 1 })

    ;[...root.querySelectorAll('button')].find((button) => button.textContent?.trim() === 'Remove note')!.click()
    await settle()

    expect(sent).toEqual([{ use: 'money', currency: 'EUR', strict: true }])
    expect(root.textContent).toContain('note is 1 in version 1.')
  })

  const NO_FALLBACK = 'the withhold guard needs the option fallback'

  // Fails without: the guard's refusal of a missing option said under that option's box, in its fault state, judged by none of the form's own.
  it('says the refusal of an emptied option under its box', async () => {
    const { root, sent, invalid, say } = await drawn({ use: 'withhold', pattern: '/a/', fallback: 'No.' })

    await typeInto(control(root, 'Fallback') as unknown as HTMLInputElement, '')
    await say([NO_FALLBACK])

    expect(sent.at(-1)).toEqual({ use: 'withhold', pattern: '/a/' })
    expect(control(root, 'Fallback').getAttribute('aria-invalid')).toBe('true')
    expect(describing(control(root, 'Fallback'))).toContain(NO_FALLBACK)
    expect(control(root, 'Pattern').getAttribute('aria-invalid')).toBeNull()
    expect(invalid).toEqual([])
  })

  // Fails without: the refusal of a required option no field names said under its row.
  it('says the refusal of a required option under its row', async () => {
    const { root, invalid } = await drawn({ use: 'money', strict: true }, null, ['the money guard needs the option currency'])
    const boxes = [...root.querySelectorAll('label')].filter((one) => one.textContent?.trim() === 'Value').map((one) => document.getElementById(one.htmlFor)!)

    expect(rows(root)[0]).toEqual(['currency', 'Text'])
    expect(boxes[0]!.getAttribute('aria-invalid')).toBe('true')
    expect(describing(boxes[0]!)).toContain('the money guard needs the option currency')
    expect(invalid).toEqual([])
  })

  // Fails without: an option matched by its whole key and by the guard chosen, so neither a key it begins nor another guard's sentence is lit.
  it.each([
    ['a key that another begins', ['the twins guard needs the option fallback'], ['Fallback']],
    ['another guard', ['the withhold guard needs the option fallback_text'], []],
  ])('lights only the option it names: %s', async (_, problems, lit) => {
    const { root } = await drawn({ use: 'twins' }, null, problems)

    expect([...root.querySelectorAll('[aria-invalid="true"]')].map((box) => root.querySelector(`label[for="${box.id}"]`)?.textContent?.trim())).toEqual(lit)
  })

  // Fails without: the sentence gone with the check's answer that held it.
  it("takes the refusal away once the check's answer no longer holds it", async () => {
    const { root, say } = await drawn({ use: 'withhold', pattern: '/a/' }, null, [NO_FALLBACK])

    expect(root.textContent).toContain(NO_FALLBACK)
    await say([])

    expect(root.textContent).not.toContain(NO_FALLBACK)
  })

  // Fails without: nothing drawn for a guard the registry does not describe.
  it('draws nothing for a guard the registry does not describe', async () => {
    const { root } = await drawn({ use: 'gone', pattern: '/a/' })

    expect(root.textContent).toBe('')
  })
})
