import { afterEach, describe, expect, it, vi } from 'vitest'
import { createApp, h, nextTick, reactive, type App } from 'vue'
import registryFile from '../../../../../tests/fixtures/forms/registry.json?raw'
import type { Graph } from '../../graph/edit'
import { fieldsOf } from '../../registry'
import type { GraphNode, Registry } from '../../types'
import NodeForm from '../NodeForm.vue'

const { get } = vi.hoisted(() => ({ get: vi.fn() }))

vi.mock('../../api', async (original) => ({ ...(await original<typeof import('../../api')>()), get }))

type Config = Record<string, unknown>

const REGISTRY = JSON.parse(registryFile) as Registry

interface FlowFile {
  version: { graph: { nodes: { id: string; type: string; config?: { output?: unknown } }[] } }
}

/** Every agent's structured answer in the package's example flows, each by its file and node. */
const EXAMPLE_ANSWERS: [string, unknown][] = Object.entries(import.meta.glob<string>('../../../../../examples/*.json', { query: '?raw', import: 'default', eager: true })).flatMap(([path, text]) =>
  (JSON.parse(text) as FlowFile).version.graph.nodes
    .filter((node) => node.type === 'agent' && node.config?.output !== undefined)
    .map((node): [string, unknown] => [`examples/${path.split('/').at(-1)!}: ${node.id}`, node.config!.output]),
)

const group = (properties: Record<string, unknown>, extra: Record<string, unknown> = {}) => ({ type: 'object', properties, ...extra })

/** Stored answers, each by what it stores; `rows` is whether the rows draw it, else it is shown as stored. */
const WRITTEN: { name: string; answer: unknown; rows: boolean }[] = [
  { name: 'required in another order than properties', answer: group({ a: { type: 'string' }, b: { type: 'integer' }, c: { type: 'boolean' } }, { required: ['c', 'a'] }), rows: true },
  { name: 'required: [] at the top', answer: group({ a: { type: 'string' } }, { required: [] }), rows: true },
  { name: 'required: [] inside a group', answer: group({ g: group({ a: { type: 'string' } }, { required: [] }) }, { required: ['g'] }), rows: true },
  { name: 'additionalProperties true', answer: group({ a: { type: 'string' } }, { additionalProperties: true }), rows: true },
  { name: 'additionalProperties false', answer: group({ a: { type: 'string' } }, { additionalProperties: false, required: ['a'] }), rows: true },
  { name: 'an enum of mixed kinds', answer: group({ a: { type: 'string', enum: ['x', 1, null] } }), rows: false },
  { name: 'a description on a property', answer: group({ a: { type: 'string', description: 'The first line.' } }), rows: true },
  { name: 'anyOf on a property', answer: group({ a: { anyOf: [{ type: 'string' }, { type: 'integer' }] } }), rows: false },
  { name: 'a group four levels deep', answer: group({ a: group({ b: group({ c: group({ d: { type: 'string' } }) }) }) }), rows: false },
]

let app: App | null = null

afterEach(() => {
  app?.unmount()
  app = null
  document.body.innerHTML = ''
})

const settle = async (): Promise<void> => {
  for (let i = 0; i < 4; i++) {
    await new Promise((resolve) => setTimeout(resolve, 0))
    await nextTick()
  }
}

function graphNode(id: string, type: string, config: Config, edges: Graph['edges']): GraphNode {
  const known = REGISTRY.nodes.find((one) => one.type === type)

  return {
    id,
    type,
    known: known !== undefined,
    trigger: known?.trigger ?? null,
    calls_model: known?.calls_model ?? null,
    ports: [...new Set(edges.filter((edge) => edge.from === id).map((edge) => edge.port))],
    config,
  }
}

/** The agent's form as the canvas mounts it: each change replaces the node's config, which is what a save would carry. */
async function mounted(config: Config): Promise<{ root: HTMLElement; config: () => Config; changes: Config[]; emitted: string[] }> {
  const edges: Graph['edges'] = []
  const start = graphNode('node', 'agent', structuredClone(config), edges)
  const others = [graphNode('start', 'trigger.chat', {}, edges)]
  const stored: Graph = { nodes: [start, ...others], edges }
  const held = reactive({ node: start })
  const changes: Config[] = []
  const emitted: string[] = []
  const root = document.createElement('div')
  document.body.append(root)

  app = createApp({
    render: () =>
      h(NodeForm, {
        node: held.node,
        slug: 'untouched',
        form: fieldsOf(REGISTRY, 'agent'),
        stored,
        was: start.id,
        versionNumber: 1,
        registry: REGISTRY,
        knowledge: [],
        skills: [],
        heldSkills: [],
        heldKnowledge: [],
        graph: { nodes: [held.node, ...others], edges },
        problems: [],
        onChange: (next: Config) => {
          changes.push(JSON.parse(JSON.stringify(next)) as Config)
          held.node = { ...held.node, config: next }
        },
        onHistory: () => emitted.push('history'),
        onInvalid: (key: string, invalid: boolean) => emitted.push(`invalid ${key} ${String(invalid)}`),
        onSeal: () => emitted.push('seal'),
        onModelAdded: () => emitted.push('modelAdded'),
      }),
  })
  app.component('RouterLink', { render: () => null })
  app.mount(root)
  await settle()

  return { root, config: () => held.node.config, changes, emitted }
}

const ANSWERS: [string, unknown][] = [...EXAMPLE_ANSWERS, ...WRITTEN.map((one): [string, unknown] => [one.name, one.answer])]

describe("an agent's structured answer in the node's form, untouched", () => {
  // Fails without: the glob of the example files finding an agent with a structured answer.
  it('has an answer in the example flows to prove', () => {
    expect(EXAMPLE_ANSWERS.length).toBeGreaterThan(0)
  })

  // Fails without: the form leaving a stored answer as it is until an edit, so that what a save carries is what is stored.
  it.each(ANSWERS)('%s: the form sends nothing and the config a save carries is the stored one', async (_name, answer) => {
    const stored = { instructions: 'Answer.', output: JSON.parse(JSON.stringify(answer)) as unknown }
    const form = await mounted(stored)

    expect(form.changes).toEqual([])
    expect(form.emitted).toEqual([])
    expect(form.config()).toStrictEqual(stored)
  })

  // Fails without: the rows drawing an answer they can hold, and the stored panel one they cannot.
  it.each(WRITTEN)('$name: is drawn as rows or as stored, as the rows can say it', async ({ answer, rows }) => {
    const { root } = await mounted({ instructions: 'Answer.', output: answer as Config })

    expect(root.textContent?.includes('Start with rows')).toBe(!rows)
    expect(root.querySelectorAll('fieldset[data-inner]').length > 0).toBe(rows)
  })
})
