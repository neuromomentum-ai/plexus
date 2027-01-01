import { afterEach, describe, expect, it, vi } from 'vitest'
import { h, nextTick, ref } from 'vue'
import LongText from './LongText.vue'
import { button, mountsApps, press, stubResizes, words } from '../testing'

const { mount } = mountsApps()

afterEach(() => {
  vi.unstubAllGlobals()
})

/** Gives the clamped box the heights a browser would measure: of the whole text, and of its lines. */
const measured = (root: HTMLElement, whole: number, drawn: number) => {
  const box = root.querySelector('[style]')!
  Object.defineProperty(box, 'scrollHeight', { configurable: true, value: whole })
  Object.defineProperty(box, 'clientHeight', { configurable: true, value: drawn })
}

describe('LongText', () => {
  // Fails without: the button standing only while the lines cut something, as the box is drawn and as it changes.
  it('has no button while its lines show it whole, and keeps "Show less" once opened', async () => {
    const resized = stubResizes()
    const { root } = mount({ render: () => h(LongText, { text: 'e'.repeat(638), over: 400, lines: 6, label: 'body, the input' }) })
    expect(button(root, 'Show all 638 characters')).toBeDefined()
    await nextTick()

    measured(root, 120, 120)
    resized()
    await nextTick()
    expect(root.querySelector('button')).toBeNull()

    measured(root, 240, 120)
    resized()
    await nextTick()
    await press(root, 'Show all 638 characters')
    resized()
    await nextTick()
    expect(button(root, 'Show less')).toBeDefined()
  })

  // Fails without: the button that has the focus kept while the box comes to hold the text, until the focus leaves it.
  it.each([
    ['"Show less" is pressed in a box that widened', true],
    ['the box widens under "Show all"', false],
  ])('keeps the focused button where %s', async (_, opened) => {
    const resized = stubResizes()
    const { root } = mount({ render: () => h(LongText, { text: 'h'.repeat(638), over: 400, lines: 6, label: 'body, the input' }) })
    await nextTick()
    const pressed = button(root, 'Show all 638 characters')
    pressed.focus()

    if (opened) {
      await press(root, 'Show all 638 characters')
      await press(root, 'Show less')
      await nextTick()
    }

    measured(root, 120, 120)
    resized()
    await nextTick()
    expect(root.querySelector('button')).toBe(pressed)

    pressed.blur()
    await nextTick()
    expect(root.querySelector('button')).toBeNull()
  })

  // Fails without: "Show less" for a text the caller opens after its box was found to hold it.
  it('has "Show less" where the caller opens a text its lines hold', async () => {
    const resized = stubResizes()
    const open = ref(false)
    const { root } = mount({ render: () => h(LongText, { text: 'i'.repeat(638), over: 400, lines: 6, label: 'body, the input', open: open.value }) })
    await nextTick()
    measured(root, 120, 120)
    resized()
    await nextTick()
    expect(root.querySelector('button')).toBeNull()

    open.value = true
    await nextTick()

    expect(button(root, 'Show less')).toBeDefined()
  })

  // Fails without: another text in the same box measured anew, though the box keeps its size.
  it('measures again where the text is another one', async () => {
    stubResizes()
    const text = ref('f'.repeat(638))
    const { root } = mount({ render: () => h(LongText, { text: text.value, over: 400, lines: 6, label: 'body, the input' }) })
    await nextTick()
    await nextTick()
    expect(root.querySelector('button')).toBeNull()

    measured(root, 240, 120)
    text.value = 'g'.repeat(900)
    await nextTick()
    await nextTick()

    expect(button(root, 'Show all 900 characters')).toBeDefined()
  })

  // Fails without: a fold that the changes between versions and the viewer of a value share.
  it('cuts a long text to its first characters, and shows it whole in a named region', async () => {
    const { root } = mount({ render: () => h(LongText, { text: 'a'.repeat(250), over: 200, label: 'prompt, the input' }) })

    expect(words(root)).toContain(`${'a'.repeat(200)}…`)

    await press(root, 'Show all 250 characters')

    expect(root.querySelector('[role="group"]')?.getAttribute('aria-label')).toBe('prompt, the input')
    expect(words(root.querySelector('[role="group"]')!)).toBe('a'.repeat(250))
    expect(button(root, 'Show less').getAttribute('aria-expanded')).toBe('true')
  })

  // Fails without: the viewer's fold, which keeps the whole text in the page and cuts it by lines.
  it('holds the whole text and cuts it by lines where lines are given', () => {
    const { root } = mount({ render: () => h(LongText, { text: 'b'.repeat(942), over: 400, lines: 6, label: 'body, the input' }) })

    expect(words(root)).toContain('b'.repeat(942))
    const cut = root.querySelector<HTMLElement>('[style]')!

    expect(cut.style.getPropertyValue('--lines')).toBe('6')
    expect(cut.classList).toContain('line-clamp-(--lines)')
    expect(button(root, 'Show all 942 characters').getAttribute('aria-expanded')).toBe('false')
  })

  // Fails without: a long text among a value's fields drawn with no box, like the short ones over it.
  it('has no box where bare, folded or unfolded, and still scrolls unfolded', async () => {
    const { root } = mount({ render: () => h(LongText, { text: 'd'.repeat(942), over: 400, lines: 6, bare: true, label: 'body, the input' }) })
    const boxed = () => root.querySelector('div.border, div.px-3, div.text-\\[13px\\]')

    expect(boxed()).toBeNull()

    await press(root, 'Show all 942 characters')

    expect(boxed()).toBeNull()
    expect(root.querySelector('[role="group"]')!.className).toContain('max-h-[422px]')
  })

  // Fails without: a text at the limit standing whole.
  it('draws a text that is not over the limit whole, with no button', () => {
    const { root } = mount({ render: () => h(LongText, { text: 'c'.repeat(400), over: 400, lines: 6, label: 'body, the input' }) })

    expect(words(root)).toBe('c'.repeat(400))
    expect(root.querySelector('button')).toBeNull()
    expect(root.querySelector('[style]')).toBeNull()
  })
})
