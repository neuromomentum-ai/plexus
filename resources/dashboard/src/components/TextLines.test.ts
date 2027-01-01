import { describe, expect, it } from 'vitest'
import { h } from 'vue'
import TextLines from './TextLines.vue'
import { button, mountsApps, press } from '../testing'

const { mount } = mountsApps()

const lines = Array.from({ length: 26 }, (_, at) => `line ${at + 1}`).join('\n')
const draw = (props: { text: string; laid?: boolean; whole?: boolean }) =>
  mount({ render: () => h(TextLines, { label: 'Asked', ...props }) }).root
const count = (root: ParentNode, tag: string) => root.querySelector(tag)!.textContent!.split('\n').length

describe('TextLines', () => {
  // Fails without: a plain text drawn as one paragraph that keeps its line breaks.
  it('is one paragraph with its line breaks', () => {
    const root = draw({ text: 'One.\nTwo.' })
    const paragraph = root.querySelector('p')!

    expect(paragraph.textContent).toBe('One.\nTwo.')
    expect(paragraph.className).toContain('whitespace-pre-wrap')
    expect(root.querySelector('pre, button')).toBeNull()
  })

  // Fails without: the laid block, which once unfolded scrolls and is named for one who does not see the page.
  it('is a block where laid, named by its label once unfolded', async () => {
    const root = draw({ text: lines, laid: true })

    expect(root.querySelector('pre')!.hasAttribute('role')).toBe(false)

    await press(root, 'Show all 26 lines')

    expect(root.querySelector('pre')!.getAttribute('role')).toBe('group')
    expect(root.querySelector('pre')!.getAttribute('aria-label')).toBe('Asked')
    expect(root.querySelector('pre')!.getAttribute('tabindex')).toBe('0')
    expect(root.querySelector('pre')!.className).toMatch(/max-h-\S+ overflow-y-auto/)
  })

  // Fails without: the fold at 20 lines, of a plain text as of a laid one.
  it.each([
    ['p', false],
    ['pre', true],
  ])('shows 20 of 26 lines in a %s until the rest are asked for', async (tag, laid) => {
    const root = draw({ text: lines, laid })

    expect(count(root, tag)).toBe(20)

    await press(root, 'Show all 26 lines')

    expect(count(root, tag)).toBe(26)
    expect(button(root, 'Show less').getAttribute('aria-expanded')).toBe('true')
  })

  // Fails without: a text left whole for a box that bounds it itself.
  it.each([false, true])('folds nothing where whole, laid %s', (laid) => {
    const root = draw({ text: lines, laid, whole: true })

    expect(count(root, laid ? 'pre' : 'p')).toBe(26)
    expect(root.querySelector('button')).toBeNull()
    expect(root.innerHTML).not.toContain('overflow-y-auto')
  })
})
