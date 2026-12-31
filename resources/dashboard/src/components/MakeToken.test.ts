import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { defineComponent, h, ref } from 'vue'
import { leaves } from '../drafts/testing'
import { TOKEN } from '../tokens'
import { button, configuredAt, control, flush, mountsApps, press, settle, type, words } from '../testing'
import MakeToken from './MakeToken.vue'

vi.mock('vue-router', async () => (await import('../drafts/testing')).routerStub)

const { mount } = mountsApps()
const SECRET = `plx_${'a'.repeat(40)}`
const copy = vi.fn()

beforeEach(() => {
  configuredAt()
  leaves.length = 0
  copy.mockReset().mockResolvedValue(undefined)
  vi.stubGlobal('isSecureContext', true)
  vi.stubGlobal('navigator', { clipboard: { writeText: copy } })
  vi.stubGlobal('fetch', vi.fn(async () => new Response(JSON.stringify({ made: null, token: SECRET }), { status: 201 })))
})

afterEach(() => {
  vi.unstubAllGlobals()
})

/** The dialog with a token made and shown. */
async function shown() {
  const made: string[] = []
  const opened = ref<{ open: () => Promise<void> } | null>(null)
  const { root } = mount(defineComponent({ setup: () => () => h(MakeToken, { ref: opened, slug: 'news', onMade: (name: string) => made.push(name) }) }))
  await opened.value!.open()
  await type(control(root, 'Name'), 'ci')
  button(root, TOKEN.makeButton).form!.dispatchEvent(new Event('submit', { cancelable: true }))
  await flush()
  await settle()

  return { root, made, dialog: root.querySelector('dialog')!, status: () => words(root.querySelector('[role="status"]')!) }
}

describe('the token shown once', () => {
  // Fails without: the focus on the copy button, and a line that says the token was copied.
  it('takes the focus to its copy button and says that it copied', async () => {
    const { root, status } = await shown()
    expect(document.activeElement).toBe(button(root, TOKEN.copy))

    await press(root, TOKEN.copy)
    await flush()

    expect(copy).toHaveBeenCalledWith(SECRET)
    expect(status()).toBe(TOKEN.copied)
  })

  // Fails without: Escape held while the token is shown, and the reason said.
  it('holds Escape and says why', async () => {
    const { dialog, status } = await shown()
    const escape = new Event('cancel', { cancelable: true })
    dialog.dispatchEvent(escape)
    await settle()

    expect(escape.defaultPrevented).toBe(true)
    expect(status()).toBe(TOKEN.onlyNow)
  })

  // Fails without: the token gone from the page once it is closed, and the name said to the page.
  it('closes by its button, keeps no token and says the name', async () => {
    const { root, made, dialog } = await shown()
    await press(root, TOKEN.close)

    expect(dialog.open).toBe(false)
    expect(root.textContent).not.toContain(SECRET)
    expect(made).toEqual(['ci'])
  })

  // Fails without: the question before the page is left with a token shown, and none once it is closed.
  it('asks before the page is left while the token is shown', async () => {
    const { root } = await shown()
    const asked = vi.fn(() => false)
    vi.stubGlobal('confirm', asked)
    /** Whether the browser would ask, as the page is reloaded or closed. */
    const unloads = (): boolean => !window.dispatchEvent(new Event('beforeunload', { cancelable: true }))
    expect([leaves.map((one) => one()), asked.mock.calls, unloads()]).toEqual([[false], [['Leave? The token ci is not shown again.']], true])

    await press(root, TOKEN.close)
    expect(unloads()).toBe(false)
  })

  // Fails without: the token emptied for a page the browser keeps to go back to.
  it('holds no token once the page is hidden away', async () => {
    const { root } = await shown()
    window.dispatchEvent(new Event('pagehide'))
    await settle()

    expect(root.textContent).not.toContain(SECRET)
  })
})
