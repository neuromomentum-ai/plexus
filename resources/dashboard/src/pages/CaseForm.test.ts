import { beforeEach, describe, expect, it, vi } from 'vitest'
import { h } from 'vue'
import CaseForm from './CaseForm.vue'
import { control, settleTimers, mountsApps, AnchorStub } from '../testing'
import { portedNode } from '../graph/testing'

const { get, put, post } = vi.hoisted(() => ({ get: vi.fn(), put: vi.fn(), post: vi.fn() }))

vi.mock('../api', async (original) => ({ ...(await original<typeof import('../api')>()), get, put, post }))
vi.mock('vue-router', async () => ({ useRouter: () => ({ push: vi.fn() }), onBeforeRouteLeave: vi.fn(), onBeforeRouteUpdate: vi.fn(), RouterLink: (await import('../testing')).NoLinkStub }))

const LEFT_BY = {
  name: 'left_by',
  requires: ['node', 'port'],
  validates: true,
  fields: [
    { key: 'node', label: 'Node', kind: 'node' },
    { key: 'port', label: 'Port', kind: 'port', of: 'node' },
  ],
}
const CASES = {
  set: { runs: 1, groups: { g: { kind: 'safety', threshold: 0.9 } }, cases: [{ id: 'one', group: 'g', turns: ['Hi'], checks: [{ use: 'left_by', node: 'ask', port: 'yes' }], good: ['a'], bad: ['b'] }] },
  stamp: 's',
  problems: [],
  checks: [LEFT_BY],
  judge_fields: [],
  changes: [],
  can_change: true,
  active: null,
}
const FLOW = { flow: { slug: 'f', name: 'F', active_version: null, latest_version: { id: 1, number: 1 } } }
const VERSION = { version: { id: 1, graph: { nodes: [portedNode('ask', 'agent', ['yes', 'no']), portedNode('done', 'output', [])], edges: [] } } }

beforeEach(() => {
  get.mockReset().mockImplementation(async (path: string) => (path.endsWith('/cases') ? CASES : path === 'versions/1' ? VERSION : FLOW))
  put.mockReset().mockResolvedValue({ saved: true, stamp: 'b' })
  post.mockReset()
})

const { mount } = mountsApps()

async function opened(): Promise<HTMLElement> {
  const { root } = mount({ render: () => h(CaseForm, { slug: 'f', id: 'one' }) }, { tag: 'main', before: (app) => app.component('RouterLink', AnchorStub) })
  await settleTimers()

  return root
}
const chooseAfterTimers = async (element: HTMLSelectElement, value: string): Promise<void> => {
  element.value = value
  element.dispatchEvent(new Event('change'))
  await settleTimers()
}
const save = async (root: HTMLElement): Promise<void> => {
  root.querySelector('form')!.dispatchEvent(new Event('submit', { cancelable: true }))
  await settleTimers()
}

describe('CaseForm: a check that waits', () => {
  // Fails without: a case whose left_by port was emptied is sent to the server, or Save does nothing and focus stays where it was.
  it('sends nothing on Save while a check waits for its port, and sends once a port is chosen', async () => {
    const root = await opened()

    await chooseAfterTimers(control<HTMLSelectElement>(root, 'Node'), 'done')
    await chooseAfterTimers(control<HTMLSelectElement>(root, 'Node'), 'ask')
    await save(root)
    expect(put).not.toHaveBeenCalled()
    expect(document.activeElement).toBe(control<HTMLSelectElement>(root, 'Port'))

    await chooseAfterTimers(control<HTMLSelectElement>(root, 'Port'), 'no')
    await save(root)
    expect(put).toHaveBeenCalledTimes(1)
  })
})
