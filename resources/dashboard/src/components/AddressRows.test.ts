import { afterEach, describe, expect, it } from 'vitest'
import { createApp, h, nextTick, reactive, type App } from 'vue'
import AddressRows from './AddressRows.vue'
import { firstInvalid } from '../navigation'

let app: App | null = null

afterEach(() => {
  app?.unmount()
  app = null
  document.body.innerHTML = ''
})

async function drawn(value: string, readOnly = false): Promise<{ root: HTMLElement; held: { value: string }; sent: string[]; invalid: boolean[] }> {
  const root = document.createElement('div')
  document.body.append(root)
  const held = reactive({ value })
  const sent: string[] = []
  const invalid: boolean[] = []

  app = createApp({
    render: () => h(AddressRows, { id: 'a', label: 'The weekly digest goes to', value: held.value, readOnly, onUpdate: (next: string) => { sent.push(next); held.value = next }, onInvalid: (now: boolean) => invalid.push(now) }),
  })
  app.mount(root)
  await nextTick()

  return { root, held, sent, invalid }
}

const boxes = (root: HTMLElement): HTMLInputElement[] => [...root.querySelectorAll<HTMLInputElement>('input')]
const button = (root: HTMLElement, label: string): HTMLButtonElement => [...root.querySelectorAll('button')].find((one) => one.textContent?.trim() === label || one.getAttribute('aria-label') === label)!

async function type(box: HTMLInputElement, text: string): Promise<void> {
  box.value = text
  box.dispatchEvent(new Event('input'))
  await nextTick()
}

describe('AddressRows', () => {
  // Fails without: the component, a stored list drawn as one row an address and left unsent.
  it('draws a stored list as a row an address and sends nothing', async () => {
    const { root, sent, invalid } = await drawn('a@x.io, b@x.io')

    expect(boxes(root).map((box) => box.value)).toEqual(['a@x.io', 'b@x.io'])
    expect(sent).toEqual([])
    expect(invalid.at(-1) ?? false).toBe(false)
  })

  // Fails without: Add an address sending the joined text once the new row holds an address.
  it('sends the joined text when an address is added', async () => {
    const { root, sent } = await drawn('a@x.io')

    button(root, 'Add an address').click()
    await nextTick()
    await type(boxes(root)[1]!, 'b@x.io')

    expect(sent.at(-1)).toBe('a@x.io, b@x.io')
  })

  // Fails without: Remove {address} sending the empty text for the last row.
  it('sends the empty text when every row is removed', async () => {
    const { root, sent } = await drawn('a@x.io, b@x.io')

    button(root, 'Remove a@x.io').click()
    await nextTick()
    button(root, 'Remove b@x.io').click()
    await nextTick()

    expect(sent).toEqual(['b@x.io', ''])
    expect(boxes(root)).toHaveLength(0)
  })

  // Fails without: a person who may not change the settings seeing inputs.
  it('draws the addresses as lines for one who may not change them', async () => {
    const { root } = await drawn('a@x.io, b@x.io', true)

    expect(boxes(root)).toHaveLength(0)
    expect(root.textContent).toContain('a@x.io')
    expect(root.textContent).toContain('b@x.io')
    expect(root.querySelector('button')).toBeNull()
  })

  // Fails without: the new text of the page after Back to config reaching the rows.
  it('follows a value set from outside', async () => {
    const { root, held } = await drawn('a@x.io')

    held.value = 'c@x.io, d@x.io'
    await nextTick()

    expect(boxes(root).map((box) => box.value)).toEqual(['c@x.io', 'd@x.io'])
  })
})

describe('AddressRows: every route to an address', () => {
  // Fails without: an empty row saying what to do and holding the save.
  it('says an added row left empty needs an address, and sends nothing', async () => {
    const { root, sent, invalid } = await drawn('a@x.io')

    button(root, 'Add an address').click()
    await nextTick()

    expect(root.textContent).toContain('Type an address, or remove the row.')
    expect(invalid.at(-1)).toBe(true)
    expect(sent).toEqual([])
  })

  // Fails without: a row with text and no @ saying it is not an address.
  it('says nope is not an e-mail address', async () => {
    const { root, invalid } = await drawn('')

    button(root, 'Add an address').click()
    await nextTick()
    await type(boxes(root)[0]!, 'nope')

    expect(root.textContent).toContain('This is not an e-mail address.')
    expect(root.textContent).not.toContain('Type an address')
    expect(invalid.at(-1)).toBe(true)
  })

  // Fails without: the row typed empty keeping the first sentence and the lock.
  it('says an address typed and deleted by typing needs an address, and drops it from what is sent', async () => {
    const { root, sent, invalid } = await drawn('a@x.io')

    await type(boxes(root)[0]!, '')

    expect(root.textContent).toContain('Type an address, or remove the row.')
    expect(sent.at(-1)).toBe('')
    expect(invalid.at(-1)).toBe(true)
  })

  // Fails without: the lock lifting once the faulty row is removed.
  it('lifts the fault when the faulty row is removed', async () => {
    const { root, invalid } = await drawn('a@x.io')

    button(root, 'Add an address').click()
    await nextTick()
    button(root, 'Remove this address').click()
    await nextTick()

    expect(invalid.at(-1)).toBe(false)
    expect(root.textContent).not.toContain('Type an address')
  })

  // Fails without: the last row removed sending the empty text the server answers.
  it('sends the empty text when the last row is removed', async () => {
    const { root, sent, invalid } = await drawn('a@x.io')

    button(root, 'Remove a@x.io').click()
    await nextTick()

    expect(sent).toEqual([''])
    expect(invalid.at(-1) ?? false).toBe(false)
  })

  // Fails without: an address read from config that has no "@" holding the save while the person has not touched it.
  it('reports invalid for a faulty row only once it is edited, and still says it', async () => {
    const { root, invalid } = await drawn('bad, a@x.io')

    expect(invalid.at(-1) ?? false).toBe(false)
    expect(root.textContent).toContain('This is not an e-mail address.')

    await type(boxes(root)[0]!, 'still bad')

    expect(invalid.at(-1)).toBe(true)
  })

  // Fails without: a stored faulty row marked invalid, so a refused save focuses it instead of the row that holds the save.
  it('marks invalid only the row that holds the save, and still says the stored fault', async () => {
    const { root } = await drawn('nope')

    button(root, 'Add an address').click()
    await nextTick()

    const [stored, added] = boxes(root)

    expect(firstInvalid(root, null)).toBe(added)
    expect(stored!.hasAttribute('aria-invalid')).toBe(false)
    expect(root.querySelector(`#${stored!.getAttribute('aria-describedby')}`)?.textContent).toContain('This is not an e-mail address.')
  })
})
