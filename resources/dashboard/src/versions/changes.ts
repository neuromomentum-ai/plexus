/** The words of "What changed" on a flow's versions page, apart from the page so each is tested alone. */
import { edgeKey } from '../graph/shape'
import type { Comparison, SettingChange, SkillChange } from '../types'

const figure = (n: number) => n.toLocaleString('en-US')

/** The last value of an address's name, as the runs page reads it; '' when there is none. */
function given(query: Record<string, unknown>, name: string): string {
  const value = query[name]
  const last = Array.isArray(value) ? value[value.length - 1] : value

  return typeof last === 'string' ? last : ''
}

/**
 * The two versions to compare: those the address names by number (`?from=1&to=2`) when both exist and differ, else
 * the newest and the one before it; null when the flow has fewer than two.
 */
export function pair<V extends { number: number }>(versions: readonly V[], query: Record<string, unknown>): { from: V; to: V } | null {
  if (versions.length < 2) {
    return null
  }

  const byNumber = (wanted: string) => versions.find((version) => String(version.number) === wanted)
  const from = byNumber(given(query, 'from'))
  const to = byNumber(given(query, 'to'))

  if (from !== undefined && to !== undefined && from !== to) {
    return { from, to }
  }

  const [newest, before] = [...versions].sort((a, b) => b.number - a.number) as [V, V]

  return { from: before, to: newest }
}

/**
 * Documents added, removed and changed, counted together: a base on one side only comes as one entry of its own and
 * one a document, so it counts by its documents, and as one when it holds none. A base on both sides whose own entry
 * is among the changed (its driver, another key, or its documents' order) is one thing that changed, whatever else did.
 */
export function documentsChanged(knowledge: Comparison['knowledge']): number {
  let n = knowledge.changed.length

  for (const entries of [knowledge.added, knowledge.removed]) {
    const named = new Set(entries.filter((entry) => entry.document !== null).map((entry) => entry.base))

    n += entries.filter((entry) => entry.document !== null || !named.has(entry.base)).length
  }

  return n
}

/** "a", "a and b", "a, b and c". */
function listed(parts: string[]): string {
  return parts.length < 2 ? (parts[0] ?? '') : `${parts.slice(0, -1).join(', ')} and ${parts[parts.length - 1]}`
}

const capital = (text: string) => text.charAt(0).toUpperCase() + text.slice(1)

/** "2 nodes added, 1 changed": the noun on the first part of a kind only, singular when its count is 1. */
function kind(one: string, many: string, parts: [number, string][]): string[] {
  return parts
    .filter(([n]) => n > 0)
    .map(([n, what], i) => (i === 0 ? `${figure(n)} ${n === 1 ? one : many} ${what}` : `${figure(n)} ${what}`))
}

/** What is left the same of a kind: "all 64 connections", "the other 47 nodes"; nothing when none is left. */
function same(n: number, differs: boolean, one: string, many: string): { text: string; plural: boolean } | null {
  if (n === 0) {
    return null
  }

  if (n === 1) {
    return { text: `the ${differs ? 'other' : 'one'} ${one}`, plural: false }
  }

  return { text: `${differs ? 'the other' : 'all'} ${figure(n)} ${many}`, plural: true }
}

const components = (n: number) => `${figure(n)} ${n === 1 ? 'component' : 'components'} of this application changed version`

/**
 * The form's status line: what a reader of a screen hears where focus stays after "Compare". A refusal of the form is
 * said nowhere else, so it is shown; "Reading…" and the first sentence of the summary are shown by the panel itself,
 * so the line says them for a screen reader only and the eye reads them once.
 */
export function formStatus(refusal: string, state: string, sentences: readonly string[]): { text: string; hidden: boolean } {
  if (refusal !== '') {
    return { text: refusal, hidden: false }
  }

  return { text: state === 'loading' ? 'Reading…' : (sentences[0] ?? ''), hidden: true }
}

/** The sentences at the head of "What changed". */
export function summary(comparison: Comparison): string[] {
  const { nodes, edges, knowledge } = comparison
  const documents = documentsChanged(knowledge)
  const skills = comparison.skills.length
  const nodesDiffer = nodes.added.length + nodes.removed.length + nodes.changed.length > 0
  const edgesDiffer = edges.added.length + edges.removed.length > 0
  const componentCount = comparison.components.length

  if (!nodesDiffer && !edgesDiffer && documents === 0 && skills === 0) {
    if (componentCount > 0) {
      return [`The graphs and the documents are the same; ${components(componentCount)}.`]
    }

    // Two versions are one content only when their hashes are: short of that, the page never says nothing differs.
    return comparison.same && comparison.identical
      ? [`Nothing differs between version ${comparison.from.number} and version ${comparison.to.number}.`]
      : [`Nothing this comparison reads differs, yet version ${comparison.from.number} and version ${comparison.to.number} are not the same content.`]
  }

  const differs = [
    ...kind('node', 'nodes', [
      [nodes.added.length, 'added'],
      [nodes.removed.length, 'removed'],
      [nodes.changed.length, 'changed'],
    ]),
    ...kind('connection', 'connections', [
      [edges.added.length, 'added'],
      [edges.removed.length, 'removed'],
    ]),
    ...kind('document', 'documents', [[documents, 'changed']]),
    ...kind('skill', 'skills', [[skills, 'changed']]),
  ]
  const sentences = [`${listed(differs).replace(/^1 /, 'One ')}.`]

  const kept = [
    same(nodes.unchanged, nodesDiffer, 'node', 'nodes'),
    same(edges.unchanged, edgesDiffer, 'connection', 'connections'),
    documents === 0 && knowledge.unchanged > 0 ? { text: 'the documents', plural: true } : null,
  ].filter((part) => part !== null)

  if (kept.length > 0) {
    const verb = kept.length === 1 && kept[0]?.plural === false ? 'is' : 'are'
    sentences.push(`${capital(listed(kept.map((part) => part.text)))} ${verb} the same.`)
  }

  if (componentCount > 0) {
    sentences.push(`${capital(components(componentCount)).replace(/^1 /, 'One ')}.`)
  }

  return sentences
}

/** The keys down to a setting, as one name; a key that holds a dot stays one segment. */
export function settingName(path: readonly string[]): string {
  return path.join(' › ')
}

/** Under a changed node's name: how many of its settings changed. */
export function settingCount(n: number): string {
  if (n === 0) {
    return 'No setting changed: its type did.'
  }

  return `${figure(n)} ${n === 1 ? 'setting' : 'settings'} changed`
}

/** What the map of the version compared to marks: nodes changed or added, connections added. What was removed is not on it. */
export function marked(comparison: Comparison): { nodes: Set<string>; edges: Set<string> } {
  return {
    nodes: new Set([...comparison.nodes.changed, ...comparison.nodes.added].map((node) => node.id)),
    edges: new Set(comparison.edges.added.map(edgeKey)),
  }
}

export function documentLine(entry: { base: string; document: string | null }, how: 'added' | 'removed' | 'changed'): string {
  return entry.document === null ? `${entry.base}: ${how}` : `${entry.document} in ${entry.base}: ${how}`
}

const SKILL_PARTS: Record<string, string> = { text: 'its text changed', tools: 'its tools changed', description: 'its description changed' }

/** A skill's line under "Skills": added, removed, or each part of its copy that changed. */
export function skillLine(skill: Pick<SkillChange, 'name' | 'change' | 'parts'>): string {
  if (skill.change !== 'changed') {
    return `${skill.name}: ${skill.change}`
  }

  const parts = skill.parts.map((part) => SKILL_PARTS[part] ?? `its ${part} changed`)

  return `${skill.name}: ${parts.length > 0 ? parts.join(', ') : 'changed'}`
}

/** A component's declared version in version {a} and in version {b}; a side may declare none (a type not versioned yet). */
export function componentLine(component: Comparison['components'][number], a: number, b: number): string {
  const was = component.was === null ? 'none declared' : `version ${component.was}`
  const now = component.now === null ? 'none declared' : component.was === null ? `version ${component.now}` : component.now

  return `${component.name}: ${was} in version ${a}, ${now} in version ${b}`
}

/** Under the map, always: it shows the version compared to, which need not be the newer. */
export function mapLine(b: number): string {
  return `The map shows version ${b}.`
}

/** After mapLine, when nodes were removed: they are not on the map of the version compared to. */
export function removedLine(n: number): string {
  return n === 1 ? '1 removed node is not on it.' : `${figure(n)} removed nodes are not on it.`
}

/** A string longer than this is folded: an agent's instructions run to thousands of characters. */
export const FOLD = 200

export function folded(text: string): boolean {
  return text.length > FOLD
}

export function showAll(text: string): string {
  return `Show all ${figure(text.length)} characters`
}

/**
 * Whether two values read as one here although the API told them apart: parsing JSON reads 1.0 as 1, so a setting
 * changed from 1 to 1.0 would show two identical values. Keys in another order are alike, a list in another order not.
 */
export function readAlike(a: unknown, b: unknown): boolean {
  if (Array.isArray(a) || Array.isArray(b)) {
    return Array.isArray(a) && Array.isArray(b) && a.length === b.length && a.every((item, i) => readAlike(item, b[i]))
  }

  if (typeof a === 'object' && a !== null && typeof b === 'object' && b !== null) {
    const was = a as Record<string, unknown>
    const now = b as Record<string, unknown>
    const keys = Object.keys(was)

    return keys.length === Object.keys(now).length && keys.every((key) => Object.hasOwn(now, key) && readAlike(was[key], now[key]))
  }

  return a === b
}

/** How a scalar's JSON kind is worded. */
function kindOf(value: unknown): string | null {
  if (value === null) {
    return 'nothing'
  }

  switch (typeof value) {
    case 'string':
      return 'text'
    case 'number':
      return 'a number'
    case 'boolean':
      return 'true or false'
    default:
      return null
  }
}

/** What a side shows as plain text; null for what is shown otherwise (nothing is shown as a JSON block). */
function printed(value: unknown): string | null {
  return typeof value === 'string' ? value : typeof value === 'number' || typeof value === 'boolean' ? String(value) : null
}

/**
 * The note under a changed setting whose two sides would look the same: read alike once parsed (1 and 1.0), or two
 * scalars of different kinds that print alike (the text "1" and the number 1). Null when the two look different.
 */
export function settingNote(setting: SettingChange, a: number, b: number): string | null {
  if (!setting.was_set || !setting.now_set) {
    return null
  }

  if (readAlike(setting.was, setting.now)) {
    return 'Stored in another form (such as 1 and 1.0); read as the same value.'
  }

  const was = kindOf(setting.was)
  const now = kindOf(setting.now)

  if (was === null || now === null || was === now || printed(setting.was) === null || printed(setting.was) !== printed(setting.now)) {
    return null
  }

  return `Stored as ${was} in version ${a} and as ${now} in version ${b}.`
}
