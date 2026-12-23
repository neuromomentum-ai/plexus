import { beforeEach, describe, expect, it, vi } from 'vitest'
import { h } from 'vue'
import type { PlexusSettings, SettingKey, SettingShown } from '../types'
import Settings from './Settings.vue'
import { settleTimers, mountsApps } from '../testing'

const { get, put, patch, remove } = vi.hoisted(() => ({ get: vi.fn(), put: vi.fn(), patch: vi.fn(), remove: vi.fn() }))

vi.mock('../api', async (original) => ({ ...(await original<typeof import('../api')>()), get, put, patch, remove }))
vi.mock('vue-router', async () => ({ useRouter: () => ({ push: vi.fn() }), onBeforeRouteLeave: vi.fn(), onBeforeRouteUpdate: vi.fn(), RouterLink: (await import('../testing')).NoLinkStub }))

const shown = (value: unknown): SettingShown => ({ value, config: value, from: 'config', at: null, actor: null })
const SETTINGS: PlexusSettings = {
  stamp: 's',
  migrated: true,
  can: { configure: true },
  values: {
    max_prompt_bytes: shown(1000),
    max_steps: shown(20),
    'evaluations.monthly_limit_usd': shown(null),
    retention_days: shown(30),
    abandoned_minutes: shown(60),
    'digest.to': shown([]),
    'waits.to': shown([]),
  } as Record<SettingKey, SettingShown>,
  models: [],
  providers: [],
  wiring: { path: null, connection: null, queue: { connection: null, name: null }, hooks: { path: null, max_bytes: 0 } },
}

beforeEach(() => {
  get.mockReset().mockResolvedValue(SETTINGS)
  put.mockReset().mockResolvedValue({ saved: true, stamp: 'b' })
})

const { mount } = mountsApps()

describe('Settings: a save that waits', () => {
  // Fails without: a held Save does nothing and focus stays where it was, instead of moving to the address that holds it.
  it('moves focus to the faulty address and sends nothing', async () => {
    const { root } = mount({ render: () => h(Settings) }, { tag: 'main' })
    await settleTimers()

    const add = root.querySelector<HTMLButtonElement>('button[id$="-add"]')!
    add.click()
    await settleTimers()
    const box = root.querySelector<HTMLInputElement>('input[inputmode="email"]')!
    box.value = 'not an address'
    box.dispatchEvent(new Event('input'))
    await settleTimers()
    expect(box.getAttribute('aria-invalid')).toBe('true')

    root.querySelector<HTMLButtonElement>('button[type="submit"]')!.focus()
    root.querySelector('form')!.dispatchEvent(new Event('submit', { cancelable: true }))
    await settleTimers()

    expect(put).not.toHaveBeenCalled()
    expect(document.activeElement).toBe(box)
  })
})
