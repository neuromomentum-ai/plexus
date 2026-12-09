import { afterEach, describe, expect, it } from 'vitest'
import { createApp, h, nextTick } from 'vue'
import ReplyText from './ReplyText.vue'

let host: HTMLElement | null = null

function show(text: string): HTMLElement {
  host = document.createElement('div')
  document.body.append(host)
  createApp({ render: () => h(ReplyText, { text, paragraphClass: 'm-0 mine' }) }).mount(host)

  return host
}

const button = (root: HTMLElement, label: string) => [...root.querySelectorAll('button')].find((b) => b.textContent?.trim() === label) as HTMLButtonElement

afterEach(() => {
  host?.remove()
  host = null
})

const list = JSON.stringify(Array.from({ length: 6 }, (_, i) => ({ n: i, name: `item ${i}` })))

describe('ReplyText', () => {
  it('draws a text that is not JSON as the one paragraph it always was, with nothing added', () => {
    const root = show('Hello there.\nSecond line.')

    expect(root.innerHTML).toBe('<p class="m-0 mine">Hello there.\nSecond line.</p>')
  })

  it('draws a JSON string, a number and an empty list as that paragraph too', () => {
    for (const text of ['"text"', '42', '[]', '{}']) {
      expect(show(text).querySelector('pre'), text).toBeNull()
      expect(host?.querySelector('p')?.textContent).toBe(text)
      host?.remove()
    }
  })

  it('lays a JSON text out, its first twenty lines first, and says so', () => {
    const root = show(list)
    const pre = root.querySelector('pre') as HTMLElement

    expect(pre.textContent?.split('\n')).toHaveLength(20)
    expect(pre.textContent?.startsWith('[\n  {\n    "n": 0,')).toBe(true)
    expect(root.textContent).toContain('The text is JSON; it is shown laid out.')
    expect(button(root, 'Show all 26 lines').getAttribute('aria-expanded')).toBe('false')
    expect(button(root, 'Show the text as stored').hasAttribute('aria-pressed')).toBe(false)
  })

  it('shows the rest at "Show all" and the first lines again at "Show less"', async () => {
    const root = show(list)

    button(root, 'Show all 26 lines').click()
    await nextTick()

    expect(root.querySelector('pre')?.textContent?.split('\n')).toHaveLength(26)
    expect(button(root, 'Show less').getAttribute('aria-expanded')).toBe('true')

    button(root, 'Show less').click()
    await nextTick()

    expect(root.querySelector('pre')?.textContent?.split('\n')).toHaveLength(20)
  })

  it('shows the exact stored text at "Show the text as stored" and the layout again at "Show it laid out"', async () => {
    const root = show(list)

    button(root, 'Show the text as stored').click()
    await nextTick()

    expect(root.querySelector('pre')).toBeNull()
    expect(root.querySelector('p.mine')?.textContent).toBe(list)
    expect(root.textContent).not.toContain('shown laid out')
    expect(button(root, 'Show it laid out').hasAttribute('aria-pressed')).toBe(false)
    expect(root.querySelector('p.mine')?.className).toContain('min-w-0')

    button(root, 'Show it laid out').click()
    await nextTick()

    expect(root.querySelector('pre')).not.toBeNull()
  })

  it('has no fold button for a layout that fits', () => {
    const root = show('{"a":1,"b":2}')

    expect(root.querySelector('pre')?.textContent).toBe('{\n  "a": 1,\n  "b": 2\n}')
    expect([...root.querySelectorAll('button')].map((b) => b.textContent?.trim())).toEqual(['Show the text as stored'])
  })

  it('scrolls and is a labelled, focusable group only when opened, never folded', async () => {
    const root = show(list)
    const folded = root.querySelector('pre') as HTMLElement

    expect(folded.className).not.toMatch(/overflow|max-h/)
    expect(folded.hasAttribute('tabindex')).toBe(false)
    expect(folded.hasAttribute('role')).toBe(false)

    button(root, 'Show all 26 lines').click()
    await nextTick()
    const opened = root.querySelector('pre') as HTMLElement

    expect(opened.className).toContain('overflow-y-auto')
    expect(opened.className).toContain('max-h-[422px]')
    expect(opened.getAttribute('role')).toBe('group')
    expect(opened.getAttribute('aria-label')).toBe("The text, laid out")
    expect(opened.getAttribute('tabindex')).toBe('0')
  })
})
