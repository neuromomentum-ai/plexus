import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { createApp, defineComponent, h, nextTick, type App } from 'vue'
import CaseForm from './CaseForm.vue'

const { get, put, post } = vi.hoisted(() => ({ get: vi.fn(), put: vi.fn(), post: vi.fn() }))

vi.mock('../api', async (original) => ({ ...(await original<typeof import('../api')>()), get, put, post }))
vi.mock('vue-router', () => ({ useRouter: () => ({ push: vi.fn() }), onBeforeRouteLeave: vi.fn(), onBeforeRouteUpdate: vi.fn(), RouterLink: {} }))

const node = (id: string, type: string, ports: string[]) => ({ id, type, known: true, trigger: false, calls_model: false, ports, config: {} })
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
const VERSION = { version: { id: 1, graph: { nodes: [node('ask', 'agent', ['yes', 'no']), node('done', 'output', [])], edges: [] } } }

let app: App | null = null

beforeEach(() => {
  get.mockReset().mockImplementation(async (path: string) => (path.endsWith('/cases') ? CASES : path === 'versions/1' ? VERSION : path === 'registry' ? {} : FLOW))
  put.mockReset().mockResolvedValue({ saved: true, stamp: 'b' })
  post.mockReset()
})

afterEach(() => {
  app?.unmount()
  app = null
  document.body.innerHTML = ''
})

const settle = async (): Promise<void> => {
  for (let at = 0; at < 8; at++) {
    await new Promise((resolve) => setTimeout(resolve, 0))
    await nextTick()
  }
}

async function opened(): Promise<HTMLElement> {
  const root = document.createElement('main')
  document.body.append(root)
  app = createApp({ render: () => h(CaseForm, { slug: 'f', id: 'one' }) })
  app.component('RouterLink', defineComponent({ setup: (_, { slots }) => () => h('a', slots.default?.()) }))
  app.mount(root)
  await settle()

  return root
}

const select = (root: HTMLElement, label: string): HTMLSelectElement => root.querySelector<HTMLSelectElement>(`#${[...root.querySelectorAll('label')].find((one) => one.textContent?.trim() === label)!.htmlFor}`)!
const choose = async (element: HTMLSelectElement, value: string): Promise<void> => {
  element.value = value
  element.dispatchEvent(new Event('change'))
  await settle()
}
const save = async (root: HTMLElement): Promise<void> => {
  root.querySelector('form')!.dispatchEvent(new Event('submit', { cancelable: true }))
  await settle()
}

describe('CaseForm: a check that waits', () => {
  // Fails without: a case whose left_by port was emptied is sent to the server, or Save does nothing and focus stays where it was.
  it('sends nothing on Save while a check waits for its port, and sends once a port is chosen', async () => {
    const root = await opened()

    await choose(select(root, 'Node'), 'done')
    await choose(select(root, 'Node'), 'ask')
    await save(root)
    expect(put).not.toHaveBeenCalled()
    expect(document.activeElement).toBe(select(root, 'Port'))

    await choose(select(root, 'Port'), 'no')
    await save(root)
    expect(put).toHaveBeenCalledTimes(1)
  })
})
