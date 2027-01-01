import { beforeEach, describe, expect, it } from 'vitest'
import { h } from 'vue'
import ReplyBody from './ReplyBody.vue'
import { replyOf } from '../output'
import { mountsApps, words } from '../testing'

const { mount } = mountsApps()

beforeEach(() => localStorage.clear())

const draw = (output: unknown) =>
  mount({ render: () => h(ReplyBody, { reply: replyOf(output), label: 'Answered' }, { name: ({ label }: { label: string }) => h('h2', label) }) }).root
const groups = (root: ParentNode) => [...root.querySelectorAll('[role="radiogroup"]')].map((group) => group.getAttribute('aria-label'))

describe('ReplyBody', () => {
  // Fails without: a reply's text and the rest of its output drawn by the one viewer.
  it('draws the text and the rest of the output by the viewer, each with its own bar', () => {
    const root = draw({ text: '{"a": 1}', kind: 'draft' })

    expect(words(root.querySelector('h2')!)).toBe('Answered')
    expect(words(root)).toContain('The text is JSON. Shown by its fields.')
    expect(words(root)).toContain('The rest of the output')
    expect(groups(root)).toEqual(['Answered, shown as', 'The rest of the output, shown as'])
  })

  // Fails without: the sentence in place of a reply with no text, under its name.
  it('says what stands in place of a text under the name, with no bar of its own', () => {
    const root = draw({ kind: 'draft' })

    expect(words(root.querySelector('h2')!)).toBe('Answered')
    expect(words(root)).toContain('The output holds no text.')
    expect(groups(root)).toEqual(['The rest of the output, shown as'])
  })

  // Fails without: an output that is neither an object nor a text shown by the viewer.
  it('shows what is given whole by the viewer', () => {
    const root = draw([1, 2])

    expect(groups(root)).toEqual(['Answered, shown as'])
    expect(root.children).toHaveLength(1)
    expect(root.firstElementChild!.querySelector('h2')).not.toBeNull()
  })

  // Fails without: no name handed to the viewer where the reply was given none, so that its text stands beside "Copy".
  it('hands no name on where it was given none', () => {
    const root = mount({ render: () => h(ReplyBody, { reply: replyOf('Done.'), label: 'Turn 1' }) }).root

    expect(root.querySelector('p.whitespace-pre-wrap')!.parentElement!.classList).toContain('@min-[320px]/value:flex-1')
  })

  // Fails without: a caller's size of the text falling on the text's viewer.
  it('puts a class given to it on the viewer of its text', () => {
    const root = mount({ render: () => h(ReplyBody, { reply: replyOf('Done.'), label: 'Answered', class: 'mine' }) }).root

    expect(root.querySelector('.mine')!.textContent).toContain('Done.')
  })
})
