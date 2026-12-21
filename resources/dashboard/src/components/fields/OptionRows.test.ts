import { afterEach, describe, expect, it } from 'vitest'
import { createApp, h, nextTick, reactive, type App } from 'vue'
import OptionRows from './OptionRows.vue'
import { rowsOf, written } from './options'

const OWN = ['use', 'text']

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
}

/** The rows as a guard's block holds them: what they send is written into the config, and the rows are read again from it. */
async function drawn(config: Record<string, unknown>, requires: string[], validates: boolean, whose: 'guard' | 'check' = 'guard', refusals: Record<string, string> = {}, stored: Record<string, unknown> | null = null): Promise<Drawn> {
  const root = document.createElement('div')
  document.body.append(root)
  const held = reactive<{ config: Record<string, unknown> }>({ config })
  const sent: Record<string, unknown>[] = []
  const invalid: boolean[] = []
  app = createApp({
    render: () =>
      h(OptionRows, {
        rows: rowsOf(held.config, OWN, requires),
        requires,
        validates,
        whose,
        id: 'options',
        taken: OWN,
        refusals,
        stored,
        versionNumber: 1,
        onUpdate: (rows: ReturnType<typeof rowsOf>) => {
          const next = written(held.config, rows, OWN)

          if (next !== held.config) {
            sent.push(next)
            held.config = next
          }
        },
        onInvalid: (is: boolean) => invalid.push(is),
      }),
  })
  app.mount(root)
  await nextTick()

  return { root, sent, invalid }
}

const labelled = (root: HTMLElement, label: string): HTMLElement[] =>
  [...root.querySelectorAll('label')].filter((one) => one.textContent?.trim() === label).map((one) => document.getElementById(one.htmlFor)!)
/** Each row's "Asked as" choice, in the order the rows stand. */
const kinds = (root: HTMLElement): HTMLSelectElement[] => labelled(root, 'Asked as') as HTMLSelectElement[]
/** Each row as its name, the kind it is asked as and its value's words. */
function shown(root: HTMLElement): [string, string, string][] {
  return kinds(root).map((select) => {
    const row = select.closest<HTMLElement>('[role="group"]')!
    const name = document.getElementById(row.getAttribute('aria-labelledby')!)!
    const value = labelled(row, 'Value')[0] as HTMLInputElement | undefined

    return [name instanceof HTMLInputElement ? name.value : name.textContent!.trim(), select.selectedOptions[0]!.textContent!.trim(), value?.value ?? '']
  })
}

const settle = async (): Promise<void> => {
  await nextTick()
  await nextTick()
}
const typeInto = async (element: HTMLInputElement, text: string): Promise<void> => {
  element.value = text
  element.dispatchEvent(new Event('input'))
  await settle()
}
const value =
  (at: number, text: string) =>
  async (root: HTMLElement): Promise<void> =>
    typeInto(labelled(kinds(root)[at]!.closest<HTMLElement>('[role="group"]')!, 'Value')[0] as HTMLInputElement, text)
/** A browser's answer for text a number box cannot read: no value, and `badInput`. */
const unreadable =
  (at: number) =>
  async (root: HTMLElement): Promise<void> => {
    const box = labelled(kinds(root)[at]!.closest<HTMLElement>('[role="group"]')!, 'Value')[0] as HTMLInputElement

    Object.defineProperty(box, 'validity', { value: { badInput: true }, configurable: true })
    await typeInto(box, '')
  }
const named =
  (at: number, text: string) =>
  async (root: HTMLElement): Promise<void> =>
    typeInto(labelled(root, 'Option')[at] as HTMLInputElement, text)
const kind =
  (at: number, chosen: string) =>
  async (root: HTMLElement): Promise<void> => {
    kinds(root)[at]!.value = chosen
    kinds(root)[at]!.dispatchEvent(new Event('change'))
    await settle()
  }
const press =
  (words: string) =>
  async (root: HTMLElement): Promise<void> => {
    ;[...root.querySelectorAll('button')].find((button) => (button.getAttribute('aria-label') ?? button.textContent?.trim()) === words)!.click()
    await settle()
  }

const SENTENCES = ['An option needs a name.', 'Two options are named lang.', 'use has a field of its own above.', 'This is not a number.', 'An empty list.']

interface Route {
  name: string
  start: Record<string, unknown>
  requires?: string[]
  validates?: boolean
  steps: ((root: HTMLElement) => Promise<void>)[]
  sent: Record<string, unknown>[] | 'nothing'
  sentences: string[]
  invalid: boolean[]
  rows?: [string, string, string][]
}

const ROUTES: Route[] = [
  // Fails without: a required option that is not stored drawn as an empty text, and nothing written for it.
  { name: 'a required option not stored', start: { use: 'money' }, requires: ['lang'], steps: [], sent: 'nothing', sentences: [], invalid: [], rows: [['lang', 'Text', '']] },
  // Fails without: a required option written once it is given a value.
  { name: 'a required option given a text', start: { use: 'money' }, requires: ['lang'], steps: [value(0, 'lt')], sent: [{ use: 'money', lang: 'lt' }], sentences: [], invalid: [] },
  // Fails without: a number written as a number, never as its text.
  { name: 'a number typed', start: { use: 'money', most: 5 }, steps: [value(0, '7.5')], sent: [{ use: 'money', most: 7.5 }], sentences: [], invalid: [] },
  // Fails without: an emptied number taking its key out, also for a required option, and its row kept as a number.
  { name: 'a number emptied by typing', start: { use: 'money', most: 5 }, requires: ['most'], steps: [value(0, '')], sent: [{ use: 'money' }], sentences: [], invalid: [], rows: [['most', 'Number', '']] },
  // Fails without: a number that cannot be one refused and not written.
  { name: 'a number that cannot be read typed', start: { use: 'money', most: 5 }, steps: [unreadable(0)], sent: 'nothing', sentences: ['This is not a number.'], invalid: [true] },
  // Fails without: the fault of a number leaving when its kind is changed.
  { name: 'a refused number given another kind', start: { use: 'money', most: 5 }, steps: [unreadable(0), kind(0, 'Text')], sent: [{ use: 'money' }], sentences: [], invalid: [true, false] },
  // Fails without: a kind changed to Number emptying the value, and the row staying although it writes no key.
  { name: 'a text changed to a number', start: { use: 'money', lang: 'lt' }, steps: [kind(0, 'Number')], sent: [{ use: 'money' }], sentences: [], invalid: [], rows: [['lang', 'Number', '']] },
  // Fails without: a kind changed to Yes or no writing the no its box shows.
  { name: 'a text changed to a yes or no', start: { use: 'money', lang: 'lt' }, steps: [kind(0, 'Yes or no')], sent: [{ use: 'money', lang: false }], sentences: [], invalid: [] },
  // Fails without: a kind changed to a list writing an empty list, and saying so.
  { name: 'a text changed to a list', start: { use: 'money', lang: 'lt' }, steps: [kind(0, 'List of texts')], sent: [{ use: 'money', lang: [] }], sentences: ['An empty list.'], invalid: [] },
  // Fails without: a list emptied written as an empty list, and saying so.
  { name: 'a list emptied', start: { use: 'money', tags: ['a'] }, steps: [press('Remove a')], sent: [{ use: 'money', tags: [] }], sentences: ['An empty list.'], invalid: [] },
  // Fails without: a value of none of the kinds shown as stored, its kind unchosen, and written back untouched.
  { name: 'a value of none of the kinds untouched', start: { use: 'money', shape: { a: 1 } }, steps: [], sent: 'nothing', sentences: [], invalid: [], rows: [['shape', 'As stored', '']] },
  // Fails without: a kind chosen for a value of none of the kinds emptying it.
  { name: 'a value of none of the kinds given a kind', start: { use: 'money', shape: { a: 1 } }, steps: [kind(0, 'Text')], sent: [{ use: 'money' }], sentences: [], invalid: [] },
  // Fails without: Remove taking out an option that is not required.
  { name: 'an option removed', start: { use: 'money', lang: 'lt', extra: 1 }, requires: ['lang'], steps: [press('Remove extra')], sent: [{ use: 'money', lang: 'lt' }], sentences: [], invalid: [] },
  // Fails without: an added option saying it needs a name, and written once it has one and a value.
  {
    name: 'an option added by name',
    start: { use: 'money' },
    validates: true,
    steps: [press('Add an option'), named(0, 'unit'), value(0, 'kg')],
    sent: [{ use: 'money', unit: 'kg' }],
    sentences: [],
    invalid: [true, false],
    rows: [['unit', 'Text', 'kg']],
  },
  // Fails without: an added row that holds no name yet saying so.
  { name: 'an option added and left', start: { use: 'money' }, validates: true, steps: [press('Add an option')], sent: 'nothing', sentences: ['An option needs a name.'], invalid: [true] },
  // Fails without: the fault of an added row leaving with the row.
  { name: 'an option added and removed', start: { use: 'money' }, validates: true, steps: [press('Add an option'), press('Remove this option')], sent: 'nothing', sentences: [], invalid: [true, false] },
  // Fails without: a name an option already has refused, and nothing written over that option.
  {
    name: 'a name twice',
    start: { use: 'money', lang: 'lt' },
    validates: true,
    steps: [press('Add an option'), named(0, 'lang'), value(1, 'en')],
    sent: 'nothing',
    sentences: ['Two options are named lang.'],
    invalid: [true],
  },
  // Fails without: a name the node keeps for itself refused.
  { name: "a name of the node's own", start: { use: 'money' }, validates: true, steps: [press('Add an option'), named(0, 'use'), value(0, 'other')], sent: 'nothing', sentences: ['use has a field of its own above.'], invalid: [true] },
]

describe('OptionRows: every route to an option', () => {
  it.each(ROUTES)('$name', async (route) => {
    const { root, sent, invalid } = await drawn(route.start, route.requires ?? [], route.validates ?? false)

    for (const step of route.steps) {
      await step(root)
    }

    expect(sent).toEqual(route.sent === 'nothing' ? [] : route.sent)
    expect(SENTENCES.filter((sentence) => root.textContent!.includes(sentence))).toEqual(route.sentences)
    const marked = [...root.querySelectorAll('[aria-invalid="true"]')].map((control) => document.getElementById(control.getAttribute('aria-describedby') ?? '')?.textContent?.trim())
    expect(marked).toEqual(route.sentences.filter((sentence) => sentence !== 'An empty list.'))
    expect(invalid).toEqual(route.invalid)
    if (route.rows !== undefined) {
      expect(shown(root)).toEqual(route.rows)
    }
  })
})

describe('OptionRows', () => {
  const buttons = (root: HTMLElement): string[] => [...root.querySelectorAll('button')].map((button) => button.textContent!.trim())

  // Fails without: an option removed said by its name where its value cannot be said, as a list of removed keys says it.
  it('says an option removed by its name where its value cannot be said', async () => {
    const stored = { use: 'money', shape: { a: 1 }, tag: 'kept' }
    const { root } = await drawn(stored, [], false, 'guard', {}, stored)

    await press('Remove shape')(root)
    await press('Remove tag')(root)

    expect(root.textContent).toContain('shape has been removed since version 1.')
    expect(root.textContent).toContain('tag is “kept” in version 1.')
  })

  // Fails without: "Add an option" drawn only where the owner checks the names itself, with its sentence.
  it('offers to add an option only where the guard validates', async () => {
    const without = await drawn({ use: 'money', lang: 'lt' }, [], false)

    expect(buttons(without.root)).toEqual(['Remove lang'])
    expect(without.root.textContent).not.toContain('added by its name')
    app!.unmount()
    app = null

    const { root } = await drawn({ use: 'money', lang: 'lt' }, [], true)

    expect(buttons(root)).toEqual(['Remove lang', 'Add an option'])
    expect(root.textContent).toContain('An option the guard does not ask for is added by its name, and the guard itself says whether it knows it.')
  })

  // Fails without: the required options and the others under their own headings, the required ones with no Remove.
  it('stands the required options apart from the others', async () => {
    const { root } = await drawn({ use: 'money', extra: true, lang: 'lt' }, ['lang'], false)
    const heading = (words: string): HTMLElement => [...root.querySelectorAll<HTMLElement>('[role="group"]')].find((group) => document.getElementById(group.getAttribute('aria-labelledby')!)?.textContent?.trim() === words)!

    expect(shown(heading('The options it must be given'))).toEqual([['lang', 'Text', 'lt']])
    expect(shown(heading('Others it is given'))).toEqual([['extra', 'Yes or no', '']])
    expect(buttons(root)).toEqual(['Remove extra'])
  })

  // Fails without: the sentence that the owner said nothing of its options drawn under the rows it must be given, above the others.
  it('says under the rows it must be given, above the others, that the guard did not describe its options', async () => {
    const { root } = await drawn({ use: 'money', lang: 'lt' }, ['lang'], true)
    const unsaid = [...root.querySelectorAll('p')].find((one) => one.textContent?.startsWith('Your application has not said'))!
    const row = root.querySelector('[role="group"][aria-labelledby$="-option"]')!
    const others = [...root.querySelectorAll('span')].find((one) => one.textContent === 'Others it is given')!

    expect(row.compareDocumentPosition(unsaid) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy()
    expect(unsaid.compareDocumentPosition(others) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy()
  })

  // Fails without: the words that name the owner said of a check.
  it('says its sentences of a check', async () => {
    const { root } = await drawn({ use: 'money' }, [], true, 'check')

    expect(root.textContent).toContain("Your application has not said what this check's options are.")
    expect(root.textContent).toContain('An option the check does not ask for is added by its name, and the check itself says whether it knows it.')
  })

  // Fails without: each control of a row tied to a label by the row's own key, and none by a name typed.
  it('labels the controls of a row by its own key', async () => {
    const { root } = await drawn({ use: 'money', lang: 'lt' }, [], true)

    await press('Add an option')(root)
    await named(0, 'lang')(root)
    const ids = [...labelled(root, 'Option'), ...labelled(root, 'Asked as'), ...labelled(root, 'Value')].map((control) => control.id)

    expect(ids).toHaveLength(5)
    expect(new Set(ids).size).toBe(5)
    expect(ids.some((id) => id.includes('lang'))).toBe(false)
  })

  // Fails without: the rows drawn again from a config given from outside, as an Undo gives it back.
  it('draws again a value given from outside', async () => {
    const root = document.createElement('div')
    document.body.append(root)
    const held = reactive<{ config: Record<string, unknown> }>({ config: { use: 'money', lang: 'lt' } })
    app = createApp({ render: () => h(OptionRows, { rows: rowsOf(held.config, OWN, []), requires: [], validates: false, whose: 'guard', id: 'options', taken: OWN }) })
    app.mount(root)
    await nextTick()

    held.config = { use: 'money', lang: 'en', most: 3 }
    await settle()

    expect(shown(root)).toEqual([
      ['lang', 'Text', 'en'],
      ['most', 'Number', '3'],
    ])
  })
})

describe('OptionRows: a refusal said under its option', () => {
  const REFUSAL = 'the money guard needs the option currency'

  // Fails without: a sentence given for an option said under its row's value, the value in its fault state and tied to it, and no fault of the rows' own.
  it('says it under the row of the option it names', async () => {
    const { root, sent, invalid } = await drawn({ use: 'money', strict: true }, ['currency', 'strict'], false, 'guard', { currency: REFUSAL })
    const boxes = labelled(root, 'Value') as HTMLInputElement[]
    const said = (box: HTMLElement): string[] => (box.getAttribute('aria-describedby') ?? '').split(' ').map((id) => document.getElementById(id)?.textContent?.trim() ?? '')

    expect(shown(root)[0]).toEqual(['currency', 'Text', ''])
    expect(boxes[0]!.getAttribute('aria-invalid')).toBe('true')
    expect(said(boxes[0]!)).toContain(REFUSAL)
    expect(root.textContent!.split(REFUSAL)).toHaveLength(2)
    expect(sent).toEqual([])
    expect(invalid).toEqual([])
  })
})
