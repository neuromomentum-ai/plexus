import { afterEach, describe, expect, it } from 'vitest'
import { createApp, h, nextTick, type App } from 'vue'
import type { Compared, Kind } from '../../values/cases'
import ComparedRows from './ComparedRows.vue'

const KINDS: { value: Kind | 'null'; label: string }[] = [
  { value: 'string', label: 'Text' },
  { value: 'number', label: 'Number' },
  { value: 'boolean', label: 'Yes or no' },
  { value: 'null', label: 'Nothing' },
]

let app: App | null = null

afterEach(() => {
  app?.unmount()
  app = null
  document.body.innerHTML = ''
})

async function drawn(values: (Compared | null)[], fixed: Kind | null = null): Promise<{ root: HTMLElement; sent: (Compared | null)[][]; invalid: boolean[] }> {
  const root = document.createElement('div')
  document.body.append(root)
  const sent: (Compared | null)[][] = []
  const invalid: boolean[] = []
  app = createApp({
    render: () =>
      h(ComparedRows, {
        id: 'in',
        label: 'is one of',
        values,
        kinds: KINDS,
        fixed,
        onUpdate: (next: (Compared | null)[]) => sent.push(next),
        onInvalid: (is: boolean) => invalid.push(is),
      }),
  })
  app.mount(root)
  await nextTick()

  return { root, sent, invalid }
}

/** Each row's kind as its choice holds it, and what its box or choice holds. */
const rows = (root: HTMLElement): [string, string][] =>
  [...root.querySelectorAll<HTMLElement>('[data-row]')].map((row) => [
    row.querySelector<HTMLSelectElement>('select[id$="-kind"]')?.value ?? '',
    row.querySelector<HTMLInputElement | HTMLSelectElement>('[id$="-value"]')?.value ?? '',
  ])

async function press(root: HTMLElement, name: string): Promise<void> {
  ;[...root.querySelectorAll('button')].find((button) => button.textContent?.trim() === name)!.click()
  await nextTick()
}

async function type(box: HTMLInputElement, text: string): Promise<void> {
  box.value = text
  box.dispatchEvent(new Event('input'))
  await nextTick()
}

describe('ComparedRows', () => {
  // Fails without: each stored value drawn in the kind it has, and sent back in it when a row is added and typed in.
  it('draws each value in its kind and sends them back so after a row is added and typed in', async () => {
    const { root, sent } = await drawn([null, 'a', 5, true])

    expect(rows(root)).toEqual([
      ['null', ''],
      ['string', 'a'],
      ['number', '5'],
      ['boolean', 'Yes'],
    ])
    expect(sent).toEqual([])

    await press(root, 'Add a value')

    expect(rows(root)).toHaveLength(5)
    await type(root.querySelectorAll<HTMLInputElement>('[data-row] input')[2]!, 'b')

    expect(sent.at(-1)).toEqual([null, 'a', 5, true, 'b'])
  })

  // Fails without: every row being a value, an empty text box the text "".
  it('sends an empty text row as an empty text', async () => {
    const { root, sent } = await drawn(['a'])

    await type(root.querySelector<HTMLInputElement>('[data-row] input')!, '')

    expect(sent.at(-1)).toEqual([''])
  })

  // Fails without: a number box that holds no number marking its row and saying the rows are invalid.
  it('says a number row that holds no number is invalid', async () => {
    const { root, sent, invalid } = await drawn([5], 'number')

    await type(root.querySelector<HTMLInputElement>('[data-row] input')!, 'seven')

    expect(sent.at(-1)).toEqual([])
    expect(invalid).toEqual([true])
    expect(root.querySelector('[data-row] input')!.getAttribute('aria-invalid')).toBe('true')
    expect(root.textContent).toContain('This is not a number.')

    await type(root.querySelector<HTMLInputElement>('[data-row] input')!, '7')

    expect(invalid).toEqual([true, false])
    expect(sent.at(-1)).toEqual([7])
  })

  // Fails without: a number row emptied by typing sent no more, and sent again once a number is typed.
  it('sends no value for a number row emptied by typing', async () => {
    const { root, sent, invalid } = await drawn([7, 9], 'number')
    const box = root.querySelectorAll<HTMLInputElement>('[data-row] input')[1]!

    await type(box, '')

    expect(sent.at(-1)).toEqual([7])
    expect(invalid).toEqual([true])

    await type(box, '8')

    expect(sent.at(-1)).toEqual([7, 8])
    expect(invalid).toEqual([true, false])
  })

  // Fails without: remove() reporting the rows valid again with nothing more sent, the emptied row never sent.
  it('sends nothing more when an emptied number row is removed', async () => {
    const { root, sent, invalid } = await drawn([7, 9], 'number')

    await type(root.querySelectorAll<HTMLInputElement>('[data-row] input')[1]!, '')
    root.querySelector<HTMLButtonElement>('button[aria-label="Remove value 2"]')!.click()
    await nextTick()

    expect(sent).toEqual([[7]])
    expect(invalid).toEqual([true, false])
  })

  // Fails without: a row already of no value sending nothing more as it is typed into.
  it('sends nothing more for a row of no value typed into what is no number', async () => {
    const { root, sent, invalid } = await drawn([7, 9], 'number')
    const box = root.querySelectorAll<HTMLInputElement>('[data-row] input')[1]!

    await type(box, '')
    await type(box, 'x')

    expect(sent).toEqual([[7]])
    expect(invalid).toEqual([true])
  })

  // Fails without: a new yes or no opening at "Choose", with no value, invalid until one is picked.
  it('opens a new yes or no row at Choose, invalid until picked', async () => {
    const { root, sent, invalid } = await drawn([true], 'boolean')

    await press(root, 'Add a value')

    const choice = root.querySelectorAll<HTMLSelectElement>('[data-row] select[id$="-value"]')[1]!
    expect(choice.value).toBe('')
    expect(choice.options[0]!.text).toBe('Choose')
    expect(invalid).toEqual([true])
    expect(sent).toEqual([])

    choice.value = 'No'
    choice.dispatchEvent(new Event('change'))
    await nextTick()

    expect(invalid).toEqual([true, false])
    expect(sent.at(-1)).toEqual([true, false])
  })

  // Fails without: the kind's choice standing beside a row only where the kind is not fixed or the value is of another.
  it('shows the choice of the kind where the kind is not fixed or differs', async () => {
    const { root } = await drawn([5, 'a'], 'number')

    expect(rows(root)).toEqual([
      ['', '5'],
      ['string', 'a'],
    ])
  })

  // Fails without: Add a value being off at `most`.
  it('adds no row past the most it takes', async () => {
    const root = document.createElement('div')
    document.body.append(root)
    app = createApp({ render: () => h(ComparedRows, { id: 'in', label: 'is one of', values: ['a', 'b'], kinds: KINDS, fixed: null, most: 2 }) })
    app.mount(root)
    await nextTick()

    await press(root, 'Add a value')

    expect(root.querySelectorAll('[data-row]')).toHaveLength(2)
  })

  // Fails without: a new text row holding no value until a key is pressed in it, as a new number row holds none.
  it('sends a new text row only once it is typed in, an emptied one as an empty text', async () => {
    const { root, sent, invalid } = await drawn(['a'])

    await press(root, 'Add a value')

    const box = root.querySelectorAll<HTMLInputElement>('[data-row] input')[1]!
    expect(sent).toEqual([])
    expect(invalid).toEqual([true])
    expect(box.getAttribute('aria-invalid')).toBe('true')
    expect(root.textContent).toContain('Type the text to compare with.')

    await type(box, 'b')
    await type(box, '')

    expect(sent.at(-1)).toEqual(['a', ''])
    expect(invalid).toEqual([true, false])
  })

  // Fails without: a stored empty text drawn as a text given, sent back as it was beside an edited row.
  it('keeps a stored empty text when another row is edited', async () => {
    const { root, sent, invalid } = await drawn(['', 'a'])

    expect(root.textContent).not.toContain('Type the text to compare with.')
    await type(root.querySelectorAll<HTMLInputElement>('[data-row] input')[1]!, 'b')

    expect(sent).toEqual([['', 'b']])
    expect(invalid).toEqual([])
  })

  // Fails without: a row whose switch of kind leaves its control holding none sending no value of the kind it left.
  it('sends no value for a row switched to a kind whose control holds none', async () => {
    const { root, sent, invalid } = await drawn(['a', 'b'])

    const kind = root.querySelector<HTMLSelectElement>('[data-row] select[id$="-kind"]')!
    kind.value = 'boolean'
    kind.dispatchEvent(new Event('change'))
    await nextTick()

    expect(sent.at(-1)).toEqual(['b'])
    expect(invalid).toEqual([true])
  })

  // Fails without: a new row that has a value box leaves the focus on its kind, because the second focus call always runs.
  it('puts the focus on the value box of a row it adds', async () => {
    const { root } = await drawn([])

    await press(root, 'Add a value')
    await nextTick()

    expect(document.activeElement).toBe(root.querySelector('[id$="-value"]'))
  })
})
