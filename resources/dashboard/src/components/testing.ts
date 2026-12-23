import { h, type VNode } from 'vue'
import registryFile from '../../../../tests/fixtures/forms/registry.json?raw'
import newsFile from '../../../../tests/fixtures/forms/news-answer.json?raw'
import type { Graph } from '../graph/edit'
import type { GraphNode, GuardDetail, Registry } from '../types'
import type { Unsent } from './fields/unsent'
import NodeForm from './NodeForm.vue'

type Config = Record<string, unknown>

/** What api/registry answers for the package's types, guards and a small catalog (tests/Feature/Dashboard/FormsRegistryHeldTest.php). */
export const REGISTRY = JSON.parse(registryFile) as Registry

export function graphNode(id: string, type: string, config: Config, edges: Graph['edges']): GraphNode {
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

/** A node's form drawn alone, the texts of its boxes held in `unsent`; `more` gives it its fields, a registry and its listeners. */
export const nodeForm = (node: GraphNode, unsent: Unsent | undefined, more: Record<string, unknown>): VNode =>
  h(NodeForm, {
    key: node.id, node, slug: 'f', form: [], stored: { nodes: [], edges: [] }, was: null, versionNumber: 1, registry: null, knowledge: [], skills: [], heldSkills: [], heldKnowledge: [],
    graph: { nodes: [node], edges: [] }, problems: [], unsent, ...more,
  })

/** The news answer: a list of groups, each holding a link and two groups of a title and a text. */
export const news = JSON.parse(newsFile) as { schema: Record<string, unknown>; lines: { path: string; words: string }[] }

export const WITHHOLD: GuardDetail = {
  name: 'withhold',
  requires: ['pattern', 'fallback'],
  fields: [
    { key: 'pattern', label: 'Pattern', kind: 'pattern' },
    { key: 'fallback', label: 'Fallback', kind: 'long_text' },
  ],
  validates: true,
}

export const GUARD_LIMIT: GuardDetail = { name: 'limit', requires: [], fields: [{ key: 'most', label: 'Most', kind: 'number' }], validates: false }

export const classBox = (root: HTMLElement, at: number): HTMLElement => root.querySelectorAll<HTMLElement>('fieldset')[at]!

export const menus = () => [...document.querySelectorAll('[role="menu"]')]

export const entries = () => [...document.querySelectorAll<HTMLElement>('[role="menuitem"]')]

export const focusedLabel = () => document.activeElement?.getAttribute('aria-label')

export const groupOf = (root: HTMLElement): HTMLElement => root.querySelector('[role="group"]')!
