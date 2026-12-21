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
async function shown(values: string[], most?: number, add?: string): Promise<{ root: HTMLElement; sent: string[][] }> {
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
})
