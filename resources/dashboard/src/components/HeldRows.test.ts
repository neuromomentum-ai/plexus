import { describe, expect, it } from 'vitest'
import { h, reactive } from 'vue'
import type { Held } from '../cases/examples'
import HeldRows from './HeldRows.vue'
import { button, choicesOf, choose, mountsApps, settle, type } from '../testing'

const { mount } = mountsApps()

async function drawn(held: Held[], names: string[] = ['topic', 'reason'], ended = 'done') {
  const state = reactive<{ held: Held[] }>({ held })
  const invalid: boolean[] = []
  const { root } = mount({
    render: () => h(HeldRows, { id: 'held', held: state.held, names, ended, onUpdate: (next: Held[]) => (state.held = next), onInvalid: (is: boolean) => invalid.push(is) }),
  })
  await settle()

  return { root, state, invalid }
}

const name = (root: HTMLElement, at: number): HTMLSelectElement => root.querySelector(`select[aria-label="Name of value ${at}"]`) as HTMLSelectElement
const value = (root: HTMLElement, at: number): HTMLInputElement => root.querySelector(`input[aria-label="Text of value ${at}"]`) as HTMLInputElement

describe('HeldRows: a value, every way into the state', () => {
  // Fails without: a screen reader would say the row and the box of its text by one name.
  it('names a row, its name, its text and its button each otherwise', async () => {
    const { root } = await drawn([{ key: 0, name: 'topic', value: 'a' }])

    expect([...root.querySelectorAll('[role="group"], [role="group"] [aria-label]')].map((one) => one.getAttribute('aria-label'))).toEqual(['Value 1', 'Name of value 1', 'Text of value 1', 'Remove value 1'])
  })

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
    await type(value(root, 1), 'billing')
    expect(state.held).toEqual([{ key: 0, name: 'topic', value: 'billing' }])
  })

  // Fails without: a name the node does not name would be dropped from the choice, and the stored value lose it.
  it('keeps a stored name the node does not name, said so, and offers only the names the node gives', async () => {
    const { root, state } = await drawn([{ key: 0, name: 'mood', value: 'calm' }], ['topic', 'reason'], 'done')

    expect(choicesOf(name(root, 1))).toEqual(['Choose a name', 'topic', 'reason', 'Stored in this example: mood'])
    expect(root.querySelector(`#${name(root, 1).getAttribute('aria-describedby')}`)!.textContent).toBe('mood is not named by done.')
    expect(name(root, 1).value).toBe('mood')
    expect(state.held).toEqual([{ key: 0, name: 'mood', value: 'calm' }])
  })

  // Fails without: two rows could take one name, and one would overwrite the other.
  it('offers a name once: the one another row has is not offered again', async () => {
    const { root } = await drawn([{ key: 0, name: 'topic', value: 'a' }, { key: 1, name: '', value: '' }])

    expect(choicesOf(name(root, 2))).toEqual(['Choose a name', 'reason'])
    expect(choicesOf(name(root, 1))).toEqual(['Choose a name', 'topic', 'reason'])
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
