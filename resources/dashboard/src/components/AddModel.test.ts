import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { createApp, h, nextTick, ref, type App } from 'vue'
import { ApiError } from '../api'
import type { CatalogEntry, ProviderStatus } from '../types'
import AddModel from './AddModel.vue'

const { patch, post } = vi.hoisted(() => ({ patch: vi.fn(), post: vi.fn() }))

vi.mock('../api', async (original) => ({ ...(await original<typeof import('../api')>()), patch, post }))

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

const HELP = 'From 0 to 2. Left empty, what config/plexus.php says of the model; with nothing there, the model takes no temperature and none is sent to it.'
const UP_TO_1 = 'The SDK sends this model a temperature up to 1.'
const NONE = 'The SDK sends this model no temperature.'
const TAKEN_AWAY = (value: string): string => `The highest temperature set here, ${value}, is taken away when this is saved.`

const providers = (...names: string[]): ProviderStatus[] => names.map((name, at) => ({ name, set: true, last4: null, default: at === 0, models: 0 }))

const row = (given: Partial<CatalogEntry>): CatalogEntry => ({
  model: 'gpt-5.2',
  provider: 'openai',
  prices: { input: 1, output: 5, cache_read: 0, cache_write: 0 },
  from: 'here',
  under: null,
  added: true,
  off: false,
  default: false,
  at: null,
  actor: null,
  used_by: 0,
  temperature: null,
  temperature_here: null,
  temperature_by_sdk: false,
  ...given,
})

let app: App | null = null

beforeEach(() => {
  post.mockReset().mockResolvedValue({})
  patch.mockReset().mockResolvedValue({})
})

afterEach(() => {
  app?.unmount()
  app = null
  document.body.innerHTML = ''
})

const settle = async (): Promise<void> => {
  await new Promise((resolve) => setTimeout(resolve))
  await nextTick()
}

async function opened(listed: ProviderStatus[], model: CatalogEntry | null = null): Promise<HTMLElement> {
  const root = document.createElement('div')
  document.body.append(root)
  const dialog = ref<InstanceType<typeof AddModel> | null>(null)
  app = createApp({ setup: () => () => h(AddModel, { ref: dialog, providers: listed, stamp: 'stamp-1' }) })
  app.mount(root)
  await nextTick()
  await dialog.value!.open(model)
  await settle()

  return root
}

const control = <T extends HTMLElement>(root: HTMLElement, label: string): T | null => {
  const id = [...root.querySelectorAll('label')].find((one) => one.textContent === label)?.htmlFor

  return id === undefined ? null : root.querySelector<T>(`[id="${id}"]`)
}

async function typeInto(root: HTMLElement, label: string, text: string): Promise<void> {
  const input = control<HTMLInputElement>(root, label)!
  input.value = text
  input.dispatchEvent(new Event('input'))
  await settle()
}

async function choose(root: HTMLElement, provider: string): Promise<void> {
  const select = control<HTMLSelectElement>(root, 'Provider')!
  select.value = provider
  select.dispatchEvent(new Event('change'))
  await settle()
}

async function submit(root: HTMLElement): Promise<void> {
  root.querySelector('form')!.dispatchEvent(new Event('submit', { cancelable: true }))
  await settle()
}

const description = (root: HTMLElement, element: HTMLElement): string =>
  (element.getAttribute('aria-describedby') ?? '')
    .split(' ')
    .map((id) => root.querySelector(`[id="${id}"]`)?.textContent?.trim() ?? '')
    .join(' ')

describe('the highest temperature of a model', () => {
  // Fails without: the field "Highest temperature" in the dialog, its help the sentence of Settings, and what is typed sent.
  it('is a box with its help, and what is typed is sent as a number', async () => {
    const root = await opened(providers('openai'))
    await typeInto(root, 'Model id', 'gpt-5.2')
    await typeInto(root, 'Highest temperature', '1.5')
    const box = control(root, 'Highest temperature')!

    expect(description(root, box)).toBe(HELP)
    expect(box.getAttribute('aria-invalid')).toBeNull()
    await submit(root)
    expect(post).toHaveBeenCalledWith('settings/models', expect.objectContaining({ model: 'gpt-5.2', provider: 'openai', temperature: 1.5 }))
  })

  // Fails without: the box read as a number from 0 to 2 before the dialog sends, and the help said as its fault.
  it.each(['3', '-1', 'abc', '1,5'])('keeps the dialog from sending %s and says the help as the fault', async (text) => {
    const root = await opened(providers('openai'))
    await typeInto(root, 'Model id', 'gpt-5.2')
    await typeInto(root, 'Highest temperature', text)
    await submit(root)
    const box = control(root, 'Highest temperature')!

    expect(post).not.toHaveBeenCalled()
    expect(box.getAttribute('aria-invalid')).toBe('true')
    expect(description(root, box)).toBe(HELP)
    expect(document.activeElement).toBe(box)
  })

  // Fails without: the field left out for a row the SDK decides for, and its place saying which of the two holds.
  it('is not drawn for a row the SDK decides for, and says what the SDK sends', async () => {
    let root = await opened(providers('anthropic'), row({ model: 'claude-haiku-4-5', provider: 'anthropic', temperature: 1, temperature_by_sdk: true }))
    expect(control(root, 'Highest temperature')).toBeNull()
    expect(root.textContent).toContain(UP_TO_1)
    app!.unmount()

    root = await opened(providers('anthropic'), row({ model: 'claude-opus-5', provider: 'anthropic', temperature: null, temperature_by_sdk: true }))
    expect(control(root, 'Highest temperature')).toBeNull()
    expect(root.textContent).toContain(NONE)
  })

  // Fails without: the SDK's rule asked of the id typed where no provider is given.
  it('is not drawn while the id typed with no provider begins claude-', async () => {
    const root = await opened([])
    await typeInto(root, 'Model id', 'claude-sonnet-4-5')
    expect(control(root, 'Highest temperature')).toBeNull()
    expect(root.textContent).toContain(UP_TO_1)

    await typeInto(root, 'Model id', 'house-model')
    expect(control(root, 'Highest temperature')).not.toBeNull()
  })

  // Fails without: the provider chosen in the dialog asked of, and nothing sent for the temperature while it is not drawn.
  it('is not drawn with anthropic chosen, and what was typed in it is not sent', async () => {
    const root = await opened(providers('openai', 'anthropic'))
    await typeInto(root, 'Model id', 'my-model')
    await typeInto(root, 'Highest temperature', '0.5')
    await choose(root, 'anthropic')

    expect(control(root, 'Highest temperature')).toBeNull()
    expect(root.textContent).toContain(NONE)
    await submit(root)
    expect(post).toHaveBeenCalledTimes(1)
    expect(post.mock.calls[0]![1]).not.toHaveProperty('temperature')
  })

  // Fails without: the field drawn again when the provider chosen is one the SDK does not decide for.
  it('comes back, empty, when the provider changes away from anthropic', async () => {
    const root = await opened(providers('anthropic', 'openai'), row({ model: 'claude-haiku-4-5', provider: 'anthropic', temperature: 1, temperature_by_sdk: true }))
    await choose(root, 'openai')

    expect(control<HTMLInputElement>(root, 'Highest temperature')!.value).toBe('')
    expect(root.textContent).not.toContain(UP_TO_1)
  })

  // Fails without: the server's refusal under temperature said under the field where it is drawn, and once.
  it("says the server's refusal under the field, and not again in the dialog's alert", async () => {
    const refusal = "A model's temperature cannot be set here yet: run the migrations."
    patch.mockRejectedValueOnce(new ApiError(422, null, { message: refusal, problems: { temperature: [refusal] } }))
    const root = await opened(providers('openai'), row({ temperature: null }))
    await typeInto(root, 'Highest temperature', '1')
    await submit(root)
    const box = control(root, 'Highest temperature')!

    expect(patch).toHaveBeenCalledWith('settings/models/gpt-5.2', { temperature: 1, stamp: 'stamp-1' })
    expect(box.getAttribute('aria-invalid')).toBe('true')
    expect(description(root, box)).toBe(refusal)
    expect(root.textContent!.split(refusal)).toHaveLength(2)
  })

  // Fails without: the number set here said as taken away, and sent as null, once the provider chosen is one the SDK decides for.
  it('says a number set here is taken away when anthropic is chosen, and sends it away', async () => {
    const root = await opened(providers('openai', 'anthropic'), row({ temperature: 1.5, temperature_here: 1.5 }))
    await choose(root, 'anthropic')

    expect(root.textContent).toContain(NONE)
    expect(root.textContent).toContain(TAKEN_AWAY('1.5'))
    await submit(root)
    expect(patch).toHaveBeenCalledWith('settings/models/gpt-5.2', { provider: 'anthropic', temperature: null, stamp: 'stamp-1' })
  })

  // Fails without: the field, the sentence and the body judged from the provider the dialog holds at the send.
  it('keeps the number set here once the provider is changed back before the save', async () => {
    const root = await opened(providers('openai', 'anthropic'), row({ temperature: 1.5, temperature_here: 1.5 }))
    await choose(root, 'anthropic')
    await choose(root, 'openai')

    expect(control<HTMLInputElement>(root, 'Highest temperature')!.value).toBe('1.5')
    expect(root.textContent).not.toContain(TAKEN_AWAY('1.5'))
    await submit(root)
    expect(patch).toHaveBeenCalledWith('settings/models/gpt-5.2', { stamp: 'stamp-1' })
  })

  // Fails without: the sentence said, and null sent, only where a number is set here (takenAway).
  it('says a number set here is taken away for a row the SDK decides for, and nothing where none is set here', async () => {
    let root = await opened(providers('anthropic'), row({ model: 'claude-z', provider: 'anthropic', temperature: null, temperature_here: 0.7, temperature_by_sdk: true }))
    expect(root.textContent).toContain(TAKEN_AWAY('0.7'))
    app!.unmount()

    root = await opened(providers('anthropic'), row({ model: 'claude-haiku-4-5', provider: 'anthropic', temperature: 1, temperature_by_sdk: true }))
    expect(root.textContent).not.toContain('is taken away when this is saved')
    await submit(root)
    expect(patch).toHaveBeenCalledWith('settings/models/claude-haiku-4-5', { stamp: 'stamp-1' })
  })
})
