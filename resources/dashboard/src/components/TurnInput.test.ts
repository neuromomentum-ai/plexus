import { beforeEach, describe, expect, it } from 'vitest'
import { h } from 'vue'
import TurnInput from './TurnInput.vue'
import { mountsApps, words } from '../testing'

const { mount } = mountsApps()

beforeEach(() => localStorage.clear())

const draw = (turn: { text: string | null; other: unknown }, empty?: string) =>
  mount({ render: () => h(TurnInput, { turn, label: 'Asked', empty }, { name: ({ label }: { label: string }) => h('h2', label) }) }).root
const groups = (root: ParentNode) => [...root.querySelectorAll('[role="radiogroup"]')].map((group) => group.getAttribute('aria-label'))

describe('TurnInput', () => {
  // Fails without: a turn's text drawn by the viewer under the name the slot gives.
  it('draws the text by the viewer under its name, with no width of its own', () => {
    const root = draw({ text: '{"a": 1}', other: [] })

    expect(words(root.querySelector('h2')!)).toBe('Asked')
    expect(groups(root)).toEqual(['Asked, shown as'])
    expect(root.innerHTML).not.toContain('max-w-[70ch]')
  })

  // Fails without: the sentence for a turn with no text, and its other input drawn by the viewer.
  it('says that there is no text and draws the other input by the viewer', () => {
    const root = draw({ text: null, other: { order: 'A1' } })

    expect(words(root)).toContain('No text: only the input below.')
    expect(words(root.querySelector('dt')!)).toBe('order')
    expect(groups(root)).toEqual(['Asked, the input, shown as'])
  })

  // Fails without: a turn with no name over it handing the viewer none.
  it('hands no name on where it was given none', () => {
    const root = mount({ render: () => h(TurnInput, { turn: { text: 'One.', other: [] }, label: 'Turn 1' }) }).root

    expect(root.querySelector('p.whitespace-pre-wrap')!.parentElement!.classList).toContain('@min-[320px]/value:flex-1')
  })

  // Fails without: the caller's sentence for a turn with nothing.
  it('says the given sentence for a turn with nothing', () => {
    const root = draw({ text: null, other: [] }, 'No text was asked.')

    expect(words(root)).toBe('AskedNo text was asked.')
    expect(root.querySelector('button')).toBeNull()
  })
})
