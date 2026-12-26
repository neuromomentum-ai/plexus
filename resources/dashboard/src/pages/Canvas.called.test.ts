import { beforeEach, expect, it, vi } from 'vitest'
import { h } from 'vue'
import Canvas from './Canvas.vue'
import { AnchorStub, choose as select, configuredAt, control, mountsApps, settleTimers, type } from '../testing'
import { portedNode } from '../graph/testing'
import type { GraphNode } from '../types'
import { stubLayout } from '../values/fixture'

const { get, post } = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn() }))
/** The drawing's `select`, as the stand-in hands it to a test. */
const drawn = vi.hoisted(() => ({ select: (_id: string): void => {} }))

vi.mock('../api', async (original) => ({ ...(await original<typeof import('../api')>()), get, post }))
vi.mock('vue-router', async () => ({ useRouter: () => ({ push: () => {}, resolve: () => ({ fullPath: '' }) }), useRoute: () => ({ name: 'canvas', params: { slug: 'f', number: '1' }, query: {} }), onBeforeRouteLeave: () => {}, onBeforeRouteUpdate: () => {}, RouterLink: (await import('../testing')).NoLinkStub }))
vi.mock('../components/GraphCanvas.vue', async () => {
  const { defineComponent } = await import('vue')

  return {
    default: defineComponent({
      inheritAttrs: false,
      setup(_, { attrs, expose }) {
        expose({ focusDrawing: () => {} })
        drawn.select = (id) => (attrs.onSelect as (id: string, add: boolean) => void)(id, false)

        return () => null
      },
    }),
  }
})

const FLOWS = [{ slug: 'customer-note', name: 'Customer note' }, { slug: 'restock', name: 'Restock' }]
const FORM = [{ key: 'flow', label: 'Flow', kind: 'choice', options: 'flows' }, { key: 'input', label: 'Input', kind: 'given' }]
const REGISTRY = { nodes: [{ type: 'subflow', label: 'Sub-flow', trigger: false, form: FORM }], tools: [], guards: [], histories: [], sources: [], models: [], default_model: null, skills: [], tool_details: [], records: [], events: [], flows: FLOWS }
const NODES = ['note', 'other'].map((id) => portedNode(id, 'subflow', ['out'], { flow: 'customer-note' }))
const TAKES = { version: 5, trigger: 'trigger.manual', source: null, on: [], named: [], fields: [{ name: 'order', type: 'integer' }] }
/** The calls of the nodes, each of the active version of its flow, which takes a whole number `order`. */
const callsOf = (nodes: GraphNode[]) =>
  nodes.map(({ id, config }) => ({ node: id, flow: FLOWS.find((one) => one.slug === config.flow), version: { number: 5, hash: 'abc' }, active: { number: 5, hash: 'abc' }, behind: false, takes: TAKES }))
const VERSION = { id: 1, number: 1, state: 'draft', hash: 'abc', note: null, author: null, readable: true, problems: [], graph: { nodes: NODES, edges: [] }, positions: {}, knowledge: [], skills: [], held_skills: [], held_knowledge: [], flow: { slug: 'f', name: 'F', active_version: null }, can: { change: true, export: true, edit: true, activate: false, evaluate: false }, evaluation: null, latest_evaluation: null, evaluation_checked: true, components_changed: null, calls_model: false, why_not_activatable: null, passed_by: null, nodes: 2, created_at: null, passed_at: null, calls: callsOf(NODES) }

beforeEach(() => {
  localStorage.clear()
  configuredAt('/plexus', 'anna')
  stubLayout()
  get.mockReset().mockImplementation(async (path: string) =>
    path === 'registry' ? REGISTRY : path === 'versions/1' ? { version: JSON.parse(JSON.stringify(VERSION)) } : { flow: { slug: 'f', name: 'F', active_version: null, latest_version: { id: 1, number: 1 } }, versions: [VERSION], can: {} },
  )
  post.mockReset().mockImplementation(async (_: string, { graph }: { graph: { nodes: GraphNode[] } }) => ({ graph: { nodes: graph.nodes.map((one) => ({ ...NODES[0], ...one, problems: [] })), edges: [] }, problems: [], valid: true, cases_name: {}, cases_judge: null, calls: callsOf(graph.nodes) }))
})

const { mount } = mountsApps()

const reason = (root: HTMLElement): string | undefined => {
  const save = [...root.querySelectorAll('button')].find((one) => one.textContent?.trim().startsWith('Save as version'))!

  return document.getElementById(save.getAttribute('aria-describedby') ?? '')?.textContent?.trim()
}
const open = async (id: string): Promise<void> => {
  drawn.select(id)
  await settleTimers()
}

// Fails without: the text kept, listed and holding the save from the choice of another flow until its version is known, with the node closed meanwhile.
it('holds the save for a number a sub-flow cannot give while the flow chosen next is asked for its version', async () => {
  const { root } = mount({ render: () => h(Canvas, { slug: 'f', number: '1' }) }, { tag: 'main', before: (app) => app.component('RouterLink', AnchorStub) })
  await settleTimers()
  await open('note')
  await type(control(root, 'order Whole number'), '7x')

  await select(control<HTMLSelectElement>(root, 'Flow'), 'restock')
  expect(root.textContent).toContain('The field "Input › order" does not show this text now. You had typed:7x')
  expect(reason(root)).toBe('A field of "note" holds what cannot be sent: mend it to save.')

  await open('other')
  await new Promise((resolve) => setTimeout(resolve, 450))
  await settleTimers()
  expect(reason(root)).toBe('A field of "note" holds what cannot be sent: mend it to save.')

  await open('note')
  expect(control(root, 'order Whole number').value).toBe('7x')
  expect(root.textContent).not.toContain('Kept text without a field')
})
