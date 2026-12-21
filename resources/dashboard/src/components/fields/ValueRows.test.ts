import { afterEach, describe, expect, it } from 'vitest'
import { createApp, h, nextTick, reactive, type App } from 'vue'
import ValueRows from './ValueRows.vue'

let app: App | null = null

afterEach(() => {
  app?.unmount()
  app = null
  document.body.innerHTML = ''
})

/** The rows as a form holds them: what they emit is given back to them. */
async function shown(values: string[], most?: number, add?: string, fault?: (text: string) => string | null): Promise<{ root: HTMLElement; sent: string[][] }> {
  const root = document.createElement('div')
  document.body.append(root)
  const held = reactive({ values })
  const sent: string[][] = []
  app = createApp({
    render: () =>
      h(ValueRows, {
        id: 'tone',
        values: held.values,
        label: 'One of',
        most,
        add,
        fault,
        onUpdate: (next: string[]) => {
          sent.push(next)
          held.values = next
        },
      }),
  })
  app.mount(root)
  await nextTick()

  return { root, sent }
}

const button = (root: HTMLElement, name: string): HTMLButtonElement =>
  [...root.querySelectorAll('button')].find((one) => (one.getAttribute('aria-label') ?? one.textContent?.trim()) === name)!
const boxes = (root: HTMLElement): HTMLInputElement[] => [...root.querySelectorAll('input')]

async function type(box: HTMLInputElement, text: string): Promise<void> {
  box.value = text
  box.dispatchEvent(new Event('input'))
  await nextTick()
}

describe('ValueRows', () => {
  // Fails without: a row a value, each typed and removed on its own, and the values given back as a list.
  it('adds a row, types into it, and removes a value by its own button', async () => {
    const { root, sent } = await shown(['warm', 'plain'])

    expect(boxes(root).map((box) => box.value)).toEqual(['warm', 'plain'])

    button(root, 'Add a value').click()
    await nextTick()
    await nextTick()
    expect(boxes(root)).toHaveLength(3)
    expect(document.activeElement).toBe(boxes(root)[2])

    await type(boxes(root)[2]!, 'cold')
    expect(sent.at(-1)).toEqual(['warm', 'plain', 'cold'])

    button(root, 'Remove warm').click()
    await nextTick()
    expect(sent.at(-1)).toEqual(['plain', 'cold'])
    expect(boxes(root).map((box) => box.value)).toEqual(['plain', 'cold'])
  })

  // Fails without: an empty row sent as a value, or dropped from the rows while it is being typed.
  it('keeps an empty row on the page and sends nothing for it', async () => {
    const { root, sent } = await shown(['warm'])

    button(root, 'Add a value').click()
    await nextTick()
    expect(sent).toEqual([])

    await type(boxes(root)[0]!, 'cool')
    expect(sent).toEqual([['cool']])
    expect(boxes(root)).toHaveLength(2)
  })

  // Fails without: the words of the adding button given by the list that holds the rows.
  it('says the adding button in the words it is given', async () => {
    const { root } = await shown([], undefined, 'Add a phrase')

    button(root, 'Add a phrase').click()
    await nextTick()

    expect(boxes(root)).toHaveLength(1)
  })

  // Fails without: more values than the list may hold.
  it('turns "Add a value" off at the most it may hold', async () => {
    const { root } = await shown(['a', 'b'], 2)
    const add = button(root, 'Add a value')

    expect(add.getAttribute('aria-disabled')).toBe('true')
    add.click()
    await nextTick()
    expect(boxes(root)).toHaveLength(2)
  })

  // Fails without: an empty row sent while a fault is asked for, so a number left empty holds the form back.
  it('sends every row as typed, an empty one too, where it is given a fault, and keeps the new box', async () => {
    const { root, sent } = await shown(['1'], undefined, undefined, (text) => (text === '' ? 'Empty.' : null))

    button(root, 'Add a value').click()
    await nextTick()
    await nextTick()
    expect(sent).toEqual([['1', '']])
    expect(document.activeElement).toBe(boxes(root)[1])

    await type(boxes(root)[1]!, '2')
    expect(sent.at(-1)).toEqual(['1', '2'])
  })

  // Fails without: the buttons named by whose the values are, so two lists of values hold no two buttons of one name.
  it('names its buttons by whose the values are', async () => {
    const root = document.createElement('div')
    document.body.append(root)
    app = createApp({ render: () => h(ValueRows, { id: 'tone', values: ['warm', ''], label: 'One of', named: 'en › title' }) })
    app.mount(root)
    await nextTick()

    expect([...root.querySelectorAll('button')].map((one) => one.getAttribute('aria-label') ?? one.textContent!.trim())).toEqual(['Remove warm from en › title', 'Remove this value from en › title', 'Add a value to en › title'])
  })

  // Fails without: the fault of a row said under its own box and tied to it.
  it('says the fault of a row under its box', async () => {
    const { root } = await shown(['1', 'x'], undefined, undefined, (text) => (text === 'x' ? 'This is not a number.' : null))
    const [good, bad] = boxes(root)

    expect(good!.getAttribute('aria-invalid')).toBeNull()
    expect(bad!.getAttribute('aria-invalid')).toBe('true')
    expect(document.getElementById(bad!.getAttribute('aria-describedby')!)?.textContent?.trim()).toBe('This is not a number.')
    expect(root.textContent?.match(/This is not a number\./g)).toHaveLength(1)
  })
})
