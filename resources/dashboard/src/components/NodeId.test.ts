import { afterEach, describe, expect, it, vi } from 'vitest'
import { createApp, h, nextTick, type App } from 'vue'
import NodeId from './NodeId.vue'

const REASON = 'The id is the same: type another to rename.'
let app: App | null = null

afterEach(() => {
  app?.unmount()
  app = null
  document.body.innerHTML = ''
})

function mounted(rename: (to: string) => string | null = () => null): HTMLElement {
  const root = document.createElement('div')
  document.body.append(root)
  app = createApp({ render: () => h(NodeId, { id: 'answer', rename }) })
  app.mount(root)

  return root
}

const button = (root: HTMLElement) => root.querySelector('button')!
const field = (root: HTMLElement) => root.querySelector('input')!
/** The element the button's description names, or null when it names none. */
function reason(root: HTMLElement): HTMLElement | null {
  const id = button(root).getAttribute('aria-describedby')

  return id === null ? null : root.querySelector<HTMLElement>(`[id="${id}"]`)
}

async function typed(root: HTMLElement, text: string): Promise<void> {
  field(root).value = text
  field(root).dispatchEvent(new Event('input'))
  await nextTick()
}

describe('NodeId', () => {
  it('describes the inert Rename by its reason, kept for a screen reader until it is pressed', () => {
    // Fails without: :aria-describedby="same ? `${ids}-same` : undefined" on the button of NodeId.vue.
    const root = mounted()

    expect(button(root).getAttribute('aria-disabled')).toBe('true')
    expect(reason(root)?.textContent?.trim()).toBe(REASON)
    expect(reason(root)?.classList.contains('sr-only')).toBe(true)
  })

  it('shows the reason once the inert button is pressed, and keeps it for a screen reader only again when the field is edited', async () => {
    // Fails without: `pressed.value = true` in submit() of NodeId.vue when the id is the same.
    const root = mounted()
    button(root).click()
    await nextTick()
    expect(reason(root)?.classList.contains('sr-only')).toBe(false)

    await typed(root, 'answer')
    expect(reason(root)?.classList.contains('sr-only')).toBe(true)
  })

  it('names no reason while the id differs, and renames', async () => {
    // A pin: the renaming and the absence of a reason held before this task; it keeps the reason's paragraph drawn only while the id is the node's own.
    const rename = vi.fn(() => null)
    const root = mounted(rename)
    await typed(root, 'writer')

    expect(button(root).getAttribute('aria-disabled')).toBeNull()
    expect(reason(root)).toBeNull()
    expect(root.textContent).not.toContain(REASON)
    button(root).click()
    expect(rename).toHaveBeenCalledWith('writer')
  })
})
