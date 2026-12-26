import { beforeEach, describe, expect, it, vi } from 'vitest'
import { h } from 'vue'
import type { Comparison, ListedVersion } from '../types'
import { AnchorStub, configuredAt, mountsApps, settleTimers, words } from '../testing'
import WhatChanged from './WhatChanged.vue'

const { get } = vi.hoisted(() => ({ get: vi.fn() }))

vi.mock('../api', async (original) => ({ ...(await original<typeof import('../api')>()), get }))
vi.mock('vue-router', async () => (await import('../drafts/testing')).routerStub)

const { mount } = mountsApps()

beforeEach(() => configuredAt())

const version = (id: number, number: number, called: number) => ({
  id, number, hash: 'abc', calls: [{ node: 'note', flow: { slug: 'note', name: 'Note' }, version: { number: called, hash: 'h' }, active: null, behind: false }],
}) as unknown as ListedVersion

/** The panel as it is drawn for these components that differ. */
async function panel(components: Comparison['components']): Promise<HTMLElement> {
  const side = (id: number, number: number) => ({ id, number, hash: 'abc' })
  get.mockReset().mockResolvedValue({ comparison: {
    from: side(11, 1), to: side(12, 2), flow: { slug: 'f', name: 'F' }, identical: false, same: false, skills: [], components,
    nodes: { added: [], removed: [], changed: [], unchanged: 2 }, edges: { added: [], removed: [], unchanged: 1 }, knowledge: { added: [], removed: [], changed: [], unchanged: 0 },
  } satisfies Comparison })
  const { root } = mount({ render: () => h(WhatChanged, { slug: 'f', versions: [version(12, 2, 4), version(11, 1, 3)], scrolls: false }) }, { before: (app) => app.component('RouterLink', AnchorStub) })
  await settleTimers()

  return root
}

/** The headings and the lines of the lists the panel draws. */
async function drawn(components: Comparison['components']): Promise<string[]> {
  return [...(await panel(components)).querySelectorAll<HTMLElement>('h3, li')].map(words)
}

describe('WhatChanged: the flows a version calls', () => {
  const flow = { name: 'flow:note', was: 'a', now: 'b' }
  const component = { name: 'node:classify', was: '2', now: '3' }
  const FLOWS = ['Flows it calls', 'It calls note, version 3, in version 1, and version 4 in version 2.']
  const COMPONENTS = ['Components of this application', 'node:classify: version 2 in version 1, 3 in version 2']

  // Fails without: a block of their own before the components', and each block absent where it has no line.
  it('stand under a heading of their own, right before the components of the application', async () => {
    expect(await drawn([flow, component])).toEqual([...FLOWS, ...COMPONENTS])
    expect(await drawn([flow])).toEqual(FLOWS)
    expect(await drawn([component])).toEqual(COMPONENTS)
  })

  // Fails without: the two versions handed to the sentences above the lists, which count a called flow as a component without them.
  it('are counted apart from the components of the application', async () => {
    const said = words(await panel([flow]))

    expect(said).toContain('1 flow it calls is called in another version.')
    expect(said).not.toContain('component of this application')
  })
})
