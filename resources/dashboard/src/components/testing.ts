import { h, type VNode } from 'vue'
import registryFile from '../../../../tests/fixtures/forms/registry.json?raw'
import newsFile from '../../../../tests/fixtures/forms/news-answer.json?raw'
import type { Graph } from '../graph/edit'
import { stepNode } from '../graph/testing'
import { fieldsOf, sectionsOf } from '../registry'
import { words } from '../testing'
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
    key: node.id, node, slug: 'f', form: [], sections: sectionsOf(REGISTRY, node.type), stored: { nodes: [], edges: [] },
    was: null, versionNumber: 1, registry: null, knowledge: [], skills: [], heldSkills: [], heldKnowledge: [],
    graph: { nodes: [node], edges: [] }, problems: [], unsent, ...more,
  })

/** An agent's form drawn alone with the package's registry: its fields, its groups and its two fields of failing. */
export const agentForm = (config: Config, more: Record<string, unknown> = {}): VNode =>
  nodeForm(stepNode('agent', config), undefined, { form: fieldsOf(REGISTRY, 'agent'), registry: REGISTRY, ...more })

const headButtons = (root: ParentNode): HTMLButtonElement[] =>
  [...root.querySelectorAll<HTMLButtonElement>('h3 > button[aria-expanded]')]
const titleOf = (button: HTMLElement): string => words(button.firstElementChild)

/** Each head that folds a group, in the order of the page. */
export const heads = (root: ParentNode): { title: string; open: boolean }[] =>
  headButtons(root).map((one) => ({ title: titleOf(one), open: one.getAttribute('aria-expanded') === 'true' }))

/** The button of the head with this title, whose text may hold a line and a count too. */
export function head(root: ParentNode, title: string): HTMLButtonElement {
  const found = headButtons(root).find((one) => titleOf(one) === title)

  if (found === undefined) {
    throw new Error(`No head that folds is titled "${title}".`)
  }

  return found
}

/** The whole text of a head. */
export const headOf = (root: ParentNode, title: string): string => words(head(root, title))

/** What a closed head says of its group beside the title and the count of problems; empty where it says nothing. */
export const lineOf = (root: ParentNode, title: string): string =>
  words(head(root, title).querySelector(':scope > span:not(:first-child):not(.ml-auto)'))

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
