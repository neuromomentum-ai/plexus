import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { createApp, h, nextTick, type App } from 'vue'
import { ApiError } from '../api'
import type { PlexusSettings, Registry } from '../types'
import AddModelHere from './AddModelHere.vue'

const { get, post } = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn() }))

vi.mock('../api', async (original) => ({ ...(await original<typeof import('../api')>()), get, post }))

// jsdom may lack the dialog's methods.
HTMLDialogElement.prototype.showModal ??= function (this: HTMLDialogElement) {
  this.setAttribute('open', '')
}
HTMLDialogElement.prototype.close ??= function (this: HTMLDialogElement) {
  if (this.hasAttribute('open')) {
    this.removeAttribute('open')
    this.dispatchEvent(new Event('close'))
  }
}

const SETTINGS = { stamp: 'stamp-1', migrated: true, can: { configure: true }, providers: [{ name: 'openai', set: true, last4: null, default: true, models: 0 }] } as unknown as PlexusSettings

const registry = (configure: boolean): Registry => ({
  nodes: [],
  tools: [],
  guards: [],
  histories: [],
  sources: [],
  models: [],
  default_model: null,
  skills: [],
  tool_details: [],
  can: { configure },
})

let app: App | null = null

beforeEach(() => {
  get.mockReset().mockResolvedValue(SETTINGS)
  post.mockReset().mockResolvedValue({})
})

afterEach(() => {
  app?.unmount()
  app = null
  document.body.innerHTML = ''
})

async function drawn(configure: boolean): Promise<{ root: HTMLElement; added: string[][] }> {
  const root = document.createElement('div')
  document.body.append(root)
  const added: string[][] = []
  app = createApp({ render: () => h(AddModelHere, { registry: registry(configure), onAdded: (model: string, provider: string) => added.push([model, provider]) }) })
  app.mount(root)
  await nextTick()

  return { root, added }
}

const settle = async (): Promise<void> => {
  await new Promise((resolve) => setTimeout(resolve))
  await nextTick()
}

async function addModel(root: HTMLElement, model: string): Promise<void> {
  root.querySelector('button')!.click()
  await settle()
  const id = [...root.querySelectorAll('label')].find((label) => label.textContent === 'Model id')!.htmlFor
  const input = root.querySelector<HTMLInputElement>(`[id="${id}"]`)!
  input.value = model
  input.dispatchEvent(new Event('input'))
  root.querySelector('form')!.dispatchEvent(new Event('submit', { cancelable: true }))
  await settle()
}

describe('AddModelHere', () => {
  // Fails without: the button drawn only by can.configure, and the sentence in its place for any other.
  it('draws the button for one who may change the settings, and the sentence for one who may not', async () => {
    const may = await drawn(true)
    expect(may.root.querySelector('button')!.textContent!.trim()).toBe('Add a model')
    app!.unmount()
    app = null

    const mayNot = await drawn(false)
    expect(mayNot.root.querySelector('button')).toBeNull()
    expect(mayNot.root.textContent!.trim()).toBe('A model is added by one who may change the settings.')
  })

  // Fails without: the settings read for their stamp when pressed, and the model saved emitted by its id and its provider.
  it('reads the settings, opens the dialog, and emits the model added', async () => {
    const { root, added } = await drawn(true)
    await addModel(root, 'gpt-6')

    expect(get).toHaveBeenCalledWith('settings')
    expect(post).toHaveBeenCalledWith('settings/models', expect.objectContaining({ model: 'gpt-6', provider: 'openai', stamp: 'stamp-1' }))
    expect(added).toEqual([['gpt-6', 'openai']])
  })

  // Fails without: the dialog left closed, with the Settings page's sentence, where the settings' tables are missing.
  it('opens no dialog and says why where the settings are not migrated', async () => {
    get.mockResolvedValue({ ...SETTINGS, migrated: false })
    const { root } = await drawn(true)

    root.querySelector('button')!.click()
    await settle()

    expect(root.querySelector('form')).toBeNull()
    expect(root.querySelector('[role=alert]')?.textContent?.trim()).toBe("Run php artisan migrate: the settings' tables are missing.")
  })

  // Fails without: a stale save said and the settings read again once, so the next save sends the new stamp.
  it('says a stale save and reads the settings again once', async () => {
    post.mockRejectedValueOnce(new ApiError(409, null, { message: 'These settings were saved after you opened them: read them again.' }))
    const { root, added } = await drawn(true)
    await addModel(root, 'gpt-6')

    expect(added).toEqual([])
    expect(root.querySelector('[role=alert]')!.textContent).toContain('These settings were saved after you opened them: read them again.')
    expect(get).toHaveBeenCalledTimes(2)
  })
})
