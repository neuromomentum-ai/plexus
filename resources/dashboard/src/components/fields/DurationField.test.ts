import { afterEach, describe, expect, it } from 'vitest'
import { createApp, h, nextTick, reactive, type App } from 'vue'
import type { Field } from '../../types'
import DurationField from './DurationField.vue'

const WAIT: Field = { key: 'for', label: 'Wait for', kind: 'duration', units: ['minute', 'hour', 'day'], required: true }
const LIMIT: Field = { key: 'limit', label: 'Limit', kind: 'duration', units: ['hour', 'day'] }

let app: App | null = null

afterEach(() => {
  app?.unmount()
  app = null
  document.body.innerHTML = ''
})

interface Drawn {
  root: HTMLElement
  sent: unknown[]
  invalid: boolean[]
}

/** The field as a form holds it: what it sends is given back to it. */
async function drawn(field: Field, value: unknown): Promise<Drawn> {
  const root = document.createElement('div')
  document.body.append(root)
  const held = reactive<{ value: unknown }>({ value })
  const sent: unknown[] = []
  const invalid: boolean[] = []
  app = createApp({
    render: () =>
      h(DurationField, {
        field,
        value: held.value,
        id: 'wait',
        describedBy: '',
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

const box = (root: HTMLElement): HTMLInputElement => root.querySelector<HTMLInputElement>('input')!
const unitOf = (root: HTMLElement): HTMLSelectElement => root.querySelector<HTMLSelectElement>('select')!

const typed =
  (text: string) =>
  async (root: HTMLElement): Promise<void> => {
    box(root).value = text
    box(root).dispatchEvent(new Event('input'))
    await nextTick()
  }
const unit =
  (chosen: string) =>
  async (root: HTMLElement): Promise<void> => {
    unitOf(root).value = chosen
    unitOf(root).dispatchEvent(new Event('change'))
    await nextTick()
  }

const SENTENCES = ['Type how many minutes.', 'Type how many hours.', 'Type how many days.']

interface Route {
  name: string
  field: Field
  start: unknown
  steps: ((root: HTMLElement) => Promise<void>)[]
  sent: unknown[] | 'nothing'
  sentence: string | null
  invalid: boolean | boolean[]
  box?: string
  unit?: string
}

const ROUTES: Route[] = [
  // Fails without: a wait with no number saying what is missing from the first, and locking Save.
  { name: 'a new wait', field: WAIT, start: undefined, steps: [], sent: 'nothing', sentence: 'Type how many minutes.', invalid: [true], box: '', unit: 'minute' },
  // Fails without: a limit with no number holding nothing a save would refuse.
  { name: 'a new limit', field: LIMIT, start: undefined, steps: [], sent: 'nothing', sentence: null, invalid: [], box: '', unit: 'hour' },
  // Fails without: a number written with the unit shown, as written() writes it.
  { name: 'a number typed', field: LIMIT, start: undefined, steps: [typed('3')], sent: ['3 hours'], sentence: null, invalid: [] },
  // Fails without: a wait's sentence going once a number is typed.
  { name: 'a number typed into a new wait', field: WAIT, start: undefined, steps: [typed('1')], sent: ['1 minute'], sentence: null, invalid: [true, false] },
  // Fails without: an emptied number writing no key, and a limit left valid.
  { name: 'a number deleted by typing', field: LIMIT, start: '2 days', steps: [typed('')], sent: [undefined], sentence: null, invalid: [] },
  // Fails without: an emptied wait saying what is missing.
  { name: 'a number of a wait deleted by typing', field: WAIT, start: '5 minutes', steps: [typed('')], sent: [undefined], sentence: 'Type how many minutes.', invalid: [true] },
  // Fails without: a unit with no number writing nothing.
  { name: 'the unit changed with no number', field: LIMIT, start: undefined, steps: [unit('day')], sent: 'nothing', sentence: null, invalid: [] },
  // Fails without: the sentence naming the unit chosen.
  { name: 'the unit of a wait changed with no number', field: WAIT, start: undefined, steps: [unit('hour')], sent: 'nothing', sentence: 'Type how many hours.', invalid: [true] },
  // Fails without: the unit changing what is written.
  { name: 'the unit changed with a number', field: LIMIT, start: '2 hours', steps: [unit('day')], sent: ['2 days'], sentence: null, invalid: [] },
  // Fails without: parsed() reading a unit with its s after one.
  { name: '1 hours untouched', field: LIMIT, start: '1 hours', steps: [], sent: 'nothing', sentence: null, invalid: [], box: '1', unit: 'hour' },
  // Fails without: written() writing one without its s.
  { name: '1 hours with the unit changed', field: LIMIT, start: '1 hours', steps: [unit('day')], sent: ['1 day'], sentence: null, invalid: [] },
  // Fails without: the stored text written back as it was once the number and the unit are again what it says.
  { name: '1 hours with the unit changed and changed back', field: LIMIT, start: '1 hours', steps: [unit('day'), unit('hour')], sent: ['1 day', '1 hours'], sentence: null, invalid: [] },
  // Fails without: parsed() reading more than one space.
  { name: 'two spaces untouched', field: LIMIT, start: '2  hours', steps: [], sent: 'nothing', sentence: null, invalid: [], box: '2', unit: 'hour' },
  // Fails without: parsed() trimming as the server does.
  { name: 'a leading space untouched', field: LIMIT, start: ' 2 hours', steps: [], sent: 'nothing', sentence: null, invalid: [], box: '2', unit: 'hour' },
  // Fails without: an empty stored limit drawn as no number, not as one rows cannot draw.
  { name: '"" untouched', field: LIMIT, start: '', steps: [], sent: 'nothing', sentence: null, invalid: [], box: '' },
  // Fails without: a stored null drawn as no number.
  { name: 'null untouched', field: LIMIT, start: null, steps: [], sent: 'nothing', sentence: null, invalid: [], box: '' },
  // Fails without: a nought refused as the server refuses it, and nothing written for it.
  { name: 'a nought typed', field: LIMIT, start: '2 hours', steps: [typed('0')], sent: 'nothing', sentence: 'Type how many hours.', invalid: [true] },
  // Fails without: a part of a number refused.
  { name: 'a part of a number typed', field: LIMIT, start: undefined, steps: [typed('1.5')], sent: 'nothing', sentence: 'Type how many hours.', invalid: [true] },
  // Fails without: seven digits refused, as the server reads at most six.
  { name: 'seven digits typed', field: LIMIT, start: undefined, steps: [typed('1234567')], sent: 'nothing', sentence: 'Type how many hours.', invalid: [true] },
  // Fails without: a refused number given up when the number is emptied.
  { name: 'a nought typed and deleted', field: LIMIT, start: '2 hours', steps: [typed('0'), typed('')], sent: [undefined], sentence: null, invalid: [true, false] },
  // Fails without: a stored unit the field does not offer kept in the choice, never put in the place of another.
  { name: 'a unit not offered untouched', field: LIMIT, start: '30 minutes', steps: [], sent: 'nothing', sentence: null, invalid: [], box: '30', unit: 'minute' },
  // Fails without: a stored unit the field does not offer kept while the number changes.
  { name: 'a unit not offered, a number typed', field: LIMIT, start: '30 minutes', steps: [typed('4')], sent: ['4 minutes'], sentence: null, invalid: [] },
]

describe('DurationField: every route to a wait', () => {
  it.each(ROUTES)('$name', async (route) => {
    const { root, sent, invalid } = await drawn(route.field, route.start)

    for (const step of route.steps) {
      await step(root)
    }

    expect(sent).toEqual(route.sent === 'nothing' ? [] : route.sent)
    expect(SENTENCES.filter((sentence) => root.textContent!.includes(sentence))).toEqual(route.sentence === null ? [] : [route.sentence])
    const marked = [...root.querySelectorAll('[aria-invalid="true"]')].map((control) => document.getElementById(control.getAttribute('aria-describedby') ?? '')?.textContent?.trim())
    expect(marked).toEqual(route.sentence === null ? [] : [route.sentence])
    expect(invalid).toEqual(route.invalid)
    if (route.box !== undefined) {
      expect(box(root).value).toBe(route.box)
    }
    if (route.unit !== undefined) {
      expect(unitOf(root).value).toBe(route.unit)
    }
  })
})

describe('DurationField', () => {
  // Fails without: the label tied to the number and the unit named for a screen reader.
  it('labels the number by the field and offers the units it names', async () => {
    const { root } = await drawn(LIMIT, '2 hours')

    expect(root.querySelector(`label[for="${box(root).id}"]`)?.textContent?.trim()).toBe('Limit')
    expect(unitOf(root).getAttribute('aria-label')).toBe('Limit, unit')
    expect([...unitOf(root).options].map((option) => option.textContent?.trim())).toEqual(['hours', 'days'])
  })

  // Fails without: a stored value parsed() cannot read shown as stored, never drawn as a number and a unit.
  it('shows a text it cannot read as stored, and empties it when started with rows', async () => {
    const { root, sent } = await drawn(LIMIT, 'soon')

    expect(root.querySelector('input, select')).toBeNull()
    expect(JSON.parse(root.querySelector('pre')!.textContent!)).toBe('soon')

    ;[...root.querySelectorAll('button')].find((button) => button.textContent?.trim() === 'Start with rows')!.click()
    await nextTick()

    expect(sent).toEqual([undefined])
    expect(box(root).value).toBe('')
  })

  // Fails without: the reason a text that is no number and a unit is shown as stored.
  it('says why a text that is no number and a unit is shown as stored', async () => {
    const { root } = await drawn(LIMIT, 'soon')

    expect(root.textContent).toContain('Rows cannot draw this setting as it is stored. It is not a number and a unit.')
  })

  // Fails without: the reason said only for a text, not for a number stored in its place.
  it('gives no reason for a number', async () => {
    const { root } = await drawn(LIMIT, 5)

    expect(root.textContent).toContain('Rows cannot draw this setting as it is stored.')
    expect(root.textContent).not.toContain('a number and a unit')
  })

  // Fails without: a number stored in the place of a text shown as stored.
  it('shows a number as stored', async () => {
    const { root, sent } = await drawn(LIMIT, 5)

    expect(root.querySelector('input, select')).toBeNull()
    expect(root.querySelector('pre')!.textContent).toBe('5')
    expect(sent).toEqual([])
  })

  // Fails without: an undone edit drawn again from the config.
  it('draws again a value given from outside', async () => {
    const root = document.createElement('div')
    document.body.append(root)
    const held = reactive<{ value: unknown }>({ value: '2 hours' })
    app = createApp({ render: () => h(DurationField, { field: LIMIT, value: held.value, id: 'wait', describedBy: '' }) })
    app.mount(root)
    await nextTick()

    held.value = '3 days'
    await nextTick()

    expect(box(root).value).toBe('3')
    expect(unitOf(root).value).toBe('day')
  })

  // Fails without: the number and its unit drawn without the full width of a control, so they stand side by side.
  it('draws the number and its unit at widths of their own, side by side', async () => {
    const { root } = await drawn(LIMIT, '2 hours')

    expect(unitOf(root).classList.contains('w-full')).toBe(false)
    expect(box(root).classList.contains('w-full')).toBe(false)
  })
})
