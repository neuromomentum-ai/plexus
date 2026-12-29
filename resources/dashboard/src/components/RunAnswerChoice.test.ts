import { describe, expect, it, vi } from 'vitest'
import { h } from 'vue'
import { exampleForm } from '../cases/examples'
import { newExample } from '../cases/form'
import { describing, mountsApps, words } from '../testing'
import RunAnswerChoice from './RunAnswerChoice.vue'

const { mount } = mountsApps()

const ANSWER = { ...newExample(), text: 'Line one.\nLine two.' }

function drawn(props: { answer?: typeof ANSWER | null; side?: 'good' | 'bad' | null; faults?: string[] } = {}) {
  const mark = vi.fn()
  const { root } = mount({ render: () => h(RunAnswerChoice, { id: 'answer', run: 812, answer: ANSWER, side: null, faults: [], onMark: mark, ...props }) })
  const radios = [...root.querySelectorAll<HTMLButtonElement>('[role="radio"]')]

  return { mark, root, radios, group: root.querySelector('[role="radiogroup"]')! }
}

describe('RunAnswerChoice', () => {
  // Fails without: the run's answer is not read before the choice, its lines run together, or a side reads as chosen.
  it("shows the answer in a box of the run's number, with neither side on", () => {
    const { root, radios, group } = drawn()
    const box = root.querySelector('fieldset')!

    expect(words(box.querySelector('legend'))).toBe('The answer of run 812')
    expect(box.querySelector('p')!.textContent).toBe('Line one.\nLine two.')
    expect(box.querySelector('p')!.classList).toContain('whitespace-pre-wrap')
    expect(group.getAttribute('aria-label')).toBe('What the answer of run 812 is')
    expect(radios.map((one) => [words(one), one.getAttribute('aria-checked')])).toEqual([['A good example', 'false'], ['A bad example', 'false']])
  })

  // Fails without: the box of an answer with no text stands blank, or shows the way the run went as a field of the answer.
  it('says that an answer holds no text, and lists its other fields', () => {
    const answer = exampleForm({ order: 'A1', route: [{ node: 'ask', port: 'yes' }], earlier: [{ text: 'First' }], ended_at: 'done', fixed: true })
    const box = drawn({ answer }).root.querySelector('fieldset')!

    expect(words(box.querySelector('p'))).toBe('The output holds no text.')
    expect(box.querySelector('p')!.classList).toContain('text-muted')
    expect([...box.querySelectorAll('dt')].map(words)).toEqual(['order'])
  })

  // Fails without: what the answer holds beside its text is marked unread.
  it('lists the other fields under the text of an answer', () => {
    const box = drawn({ answer: exampleForm({ text: 'Done.', order: 'A1' }) }).root.querySelector('fieldset')!

    expect(words(box.querySelector('p'))).toBe('Done.')
    expect([...box.querySelectorAll('dt')].map(words)).toEqual(['order'])
  })

  // Fails without: the side pressed is not told to the form.
  it('asks to mark the side pressed', () => {
    const { mark, radios } = drawn()
    radios[1]!.click()

    expect(mark).toHaveBeenCalledExactlyOnceWith('bad')
  })

  // Fails without: the box stays, a second copy of the answer, once the answer stands in an example.
  it('draws the side that is on and no box once there is no answer to show', () => {
    const { root, radios } = drawn({ answer: null, side: 'good' })

    expect(root.querySelector('fieldset')).toBeNull()
    expect(radios[0]!.getAttribute('aria-checked')).toBe('true')
  })

  // Fails without: a screen reader hears no sentence of what is wrong with the choice.
  it('says the fault under the choice, which the group is described by', () => {
    const { root, group } = drawn({ faults: ['Say which.'] })

    expect(group.getAttribute('aria-invalid')).toBe('true')
    expect(describing(root, group)).toBe('Say which.')
  })

  // Fails without: a screen reader is not told that a side must be chosen.
  it('says that the choice is required', () => {
    expect(drawn().group.getAttribute('aria-required')).toBe('true')
  })
})
