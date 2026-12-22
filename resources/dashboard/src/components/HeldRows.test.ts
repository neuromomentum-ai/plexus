import { afterEach, describe, expect, it } from 'vitest'
import { createApp, h, nextTick, reactive, type App } from 'vue'
import type { Held } from '../cases/examples'
import HeldRows from './HeldRows.vue'

let app: App | null = null

afterEach(() => {
  app?.unmount()
  app = null
  document.body.innerHTML = ''
})

const settle = async (): Promise<void> => {
  await nextTick()
  await nextTick()
}

async function drawn(held: Held[], names: string[] = ['topic', 'reason'], ended = 'done') {
  const root = document.createElement('div')
  document.body.append(root)
  const state = reactive<{ held: Held[] }>({ held })
  const invalid: boolean[] = []
  app = createApp({
    render: () => h(HeldRows, { id: 'held', held: state.held, names, ended, onUpdate: (next: Held[]) => (state.held = next), onInvalid: (is: boolean) => invalid.push(is) }),
  })
  app.mount(root)
  await settle()

  return { root, state, invalid }
}

const name = (root: HTMLElement, at: number): HTMLSelectElement => root.querySelector(`select[aria-label="Name of value ${at}"]`) as HTMLSelectElement
const value = (root: HTMLElement, at: number): HTMLInputElement => root.querySelector(`input[aria-label="Value ${at}"]`) as HTMLInputElement
const button = (root: HTMLElement, text: string): HTMLButtonElement => [...root.querySelectorAll('button')].find((one) => one.textContent?.trim() === text || one.getAttribute('aria-label') === text)!
const choices = (element: HTMLSelectElement): string[] => [...element.options].map((option) => [option.parentElement instanceof HTMLOptGroupElement ? option.parentElement.label : null, option.textContent?.trim()].filter((part) => part !== null).join(': '))
const choose = async (element: HTMLSelectElement, chosen: string): Promise<void> => {
  element.value = chosen
  element.dispatchEvent(new Event('change'))
  await settle()
}
const typeInto = async (element: HTMLInputElement, text: string): Promise<void> => {
  element.value = text
  element.dispatchEvent(new Event('input'))
  await settle()
}

describe('HeldRows: a value, every way into the state', () => {
  // Fails without: a value added and left would be saved with no name, and silently dropped.
  it('holds the save for a value added and left, and lets it go once named', async () => {
    const { root, state, invalid } = await drawn([])

    button(root, 'Add a value').click()
    await settle()
    expect(state.held).toHaveLength(1)
    expect(state.held[0]).toMatchObject({ name: '', value: '' })
    expect(invalid.at(-1)).toBe(true)

    await choose(name(root, 1), 'topic')
    expect(state.held[0]).toMatchObject({ name: 'topic', value: '' })
    expect(invalid.at(-1)).toBe(false)
  })

  // Fails without: a value with a name and no text would be held back, or lose its name.
  it('keeps a value named with no text, and does not hold the save', async () => {
    const { root, state, invalid } = await drawn([{ key: 0, name: 'topic', value: '' }])

    expect(name(root, 1).value).toBe('topic')
    expect(value(root, 1).value).toBe('')
    expect(invalid.at(-1) ?? false).toBe(false)
    await typeInto(value(root, 1), 'billing')
    expect(state.held).toEqual([{ key: 0, name: 'topic', value: 'billing' }])
  })

  // Fails without: a name the node does not name would be dropped from the choice, and the stored value lose it.
  it('keeps a stored name the node does not name, said so, and offers only the names the node gives', async () => {
    const { root, state } = await drawn([{ key: 0, name: 'mood', value: 'calm' }], ['topic', 'reason'], 'done')

    expect(choices(name(root, 1))).toEqual(['Choose a name', 'topic', 'reason', 'Stored in this example: mood'])
    expect(root.querySelector(`#${name(root, 1).getAttribute('aria-describedby')}`)!.textContent).toBe('mood is not named by done.')
    expect(name(root, 1).value).toBe('mood')
    expect(state.held).toEqual([{ key: 0, name: 'mood', value: 'calm' }])
  })

  // Fails without: two rows could take one name, and one would overwrite the other.
  it('offers a name once: the one another row has is not offered again', async () => {
    const { root } = await drawn([{ key: 0, name: 'topic', value: 'a' }, { key: 1, name: '', value: '' }])

    expect(choices(name(root, 2))).toEqual(['Choose a name', 'reason'])
    expect(choices(name(root, 1))).toEqual(['Choose a name', 'topic', 'reason'])
  })

  // Fails without: removing the unnamed value would leave the save held.
  it('stops holding the save when the unnamed value is removed', async () => {
    const { root, state, invalid } = await drawn([{ key: 0, name: '', value: 'x' }])

    expect(invalid.at(-1)).toBe(true)
    button(root, 'Remove value 1').click()
    await settle()
    expect(state.held).toEqual([])
    expect(invalid.at(-1)).toBe(false)
  })
})
