import { beforeEach, describe, expect, it, vi } from 'vitest'
import { h } from 'vue'
import { configuredAt, mountsApps, settleTimers, words } from '../testing'
import type { CaseSetData } from '../types'
import TheSet from './TheSet.vue'

const { get } = vi.hoisted(() => ({ get: vi.fn() }))

vi.mock('../api', async (original) => ({ ...(await original<typeof import('../api')>()), get }))

const { mount } = mountsApps()

const REGISTRY = { model_efforts: [{ model: 'm', provider: 'anthropic', path: ['thinking', 'effort'], values: ['low', 'high'] }] }
const judge = { model: 'm', provider: 'anthropic', instructions: 'i', options: { thinking: { effort: 'low' } } }

async function drawn(set: Partial<CaseSetData>): Promise<HTMLElement> {
  const whole: CaseSetData = { runs: 1, groups: {}, cases: [], ...set }
  const { root } = mount({ render: () => h(TheSet, { id: 'set', set: whole, stamp: null }) })
  await settleTimers()

  return root
}

beforeEach(() => {
  configuredAt()
  get.mockReset()
  get.mockResolvedValue(REGISTRY)
})

describe('TheSet', () => {
  // Fails without: the registry read for a set with a judge, whose effort is said by it.
  it("reads the registry and says the judge's settings", async () => {
    const root = await drawn({ judge })

    expect(get.mock.calls.map(([path]) => path)).toEqual(['registry'])
    expect(words(root.querySelector('h2#set'))).toBe('The set')
    expect(root.textContent).toContain('effort low')
  })

  // Fails without: nothing read for a set with no judge.
  it('reads nothing with no judge', async () => {
    const root = await drawn({ judge: null })

    expect(get).not.toHaveBeenCalled()
    expect(root.textContent).toContain('No judge: its checks alone decide each answer.')
  })
})
