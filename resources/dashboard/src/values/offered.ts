/** What can be chosen at a node: the run's input, each node that can have run before it and the step before, by the graph alone. */
import { CHAT_TRIGGER } from '../components/fields/inputFields'
import { ON_FAILURE } from '../components/fields/values'
import { FOR_EACH } from '../graph/builtIn'
import type { Graph } from '../graph/edit'
import { EACH_PORT, FAILURE_PORT, nodeIds, typeWords } from '../graph/shape'
import type { Given, GraphNode, TypedName } from '../types'
import { sourceOf, unlisted } from './path'

/** Whether a path a node reads is known, not said or gone. */
export type PieceState = 'known' | 'unsaid' | 'gone'

/** What the server says of a path a node reads, else that it is known when the choices offer it, else nothing. */
export const pieceState = (node: Pick<GraphNode, 'states'> | null | undefined, path: string, offered: boolean): PieceState | null => node?.states?.[path] ?? (offered ? 'known' : null)

/**
 * One value that can be chosen: its whole path, its key in words, its type as the node gives it, whether it is a list,
 * and `fields`, those of one item of a list of groups.
 */
export interface Offered {
  path: string
  words: string
  type: string
  list: boolean
  fields?: Given[]
}

/** What one source offers, under its heading; `byHand` asks for a key the source cannot name, and what the key follows. */
export interface Source {
  key: string
  heading: string
  rows: Offered[]
  byHand: { sentence: string; prefix: string } | null
  mayNotRun: boolean
}

const SAYS_NOTHING = 'This type does not say what it gives.'

const NAMES_NO_FIELD = "This flow's trigger names no field."

const NOTHING_NAMES_FIELDS = 'Nothing names the fields of this event.'

/** A node's type as a thing, `an agent`, `a judge`; a type with no words of its own as it is named. */
function aType(type: string): string {
  const words = typeWords(type)

  if (words === type) {
    return type
  }

  return `${/^[aeiou]/i.test(words) ? 'an' : 'a'} ${words.toLowerCase()}`
}

/** The trigger whose input the run is given: the first node that starts a run, as the server picks it. */
function triggerOf(graph: Graph): GraphNode | null {
  return graph.nodes.find((node) => node.trigger === true) ?? null
}

/** What a node gives; null where its type says nothing or the check has not answered yet. */
export const givenOf = (node: GraphNode | undefined): Given[] | null => node?.gives ?? null

/** What a step left by its failure gives the step after it. */
const FAILURE: Given[] = [
  { path: 'failure', type: 'string' },
  { path: 'error', type: 'string' },
]

/** Whether a failed run of the node goes on by its port `error`: it is set so and has the port. */
const leaves = (node: GraphNode | undefined): boolean => node !== undefined && node.config[ON_FAILURE] === FAILURE_PORT && node.ports.includes(FAILURE_PORT)

/** What a node gives by every port but the failure's. */
function ownOf(node: GraphNode | undefined): Given[] | null {
  return givenOf(node)?.filter((row) => row.added !== true) ?? null
}

/** Of what a loop gives, the rows for the steps it repeats, or those for the steps after its last item; all where it marks none. */
function sideOf(given: Given[] | null, inside: boolean): Given[] | null {
  return given?.some((row) => row.inside === true) ? given.filter((row) => (row.inside === true) === inside) : given
}

/** The ids each id can be reached from in one step, or reaches in one step, in the edges' order. */
function neighbours(graph: Graph, back: boolean): Map<string, string[]> {
  const next = new Map<string, string[]>()

  for (const edge of graph.edges) {
    const [from, to] = back ? [edge.to, edge.from] : [edge.from, edge.to]
    next.set(from, [...(next.get(from) ?? []), to])
  }

  return next
}

/** Every id reached from `start` in one step or more, never through `without`. */
function reached(next: Map<string, string[]>, start: string, without: string | null = null): Set<string> {
  const seen = new Set<string>()
  const walk = [...(next.get(start) ?? [])]

  while (walk.length > 0) {
    const id = walk.shift()!

    if (id === without || seen.has(id)) {
      continue
    }

    seen.add(id)
    walk.push(...(next.get(id) ?? []))
  }

  return seen
}

/** The graph without the edges by which a loop's own steps go back to it: an item starts with nothing that they gave. */
function withoutReturns(graph: Graph): Graph {
  const loops = new Map(graph.nodes.map((node) => [node.id, node.loop]))

  return { ...graph, edges: graph.edges.filter((edge) => loops.get(edge.from) !== edge.to) }
}

/** Every node that `id` can be reached from within one item, `id` itself where a way leads back to it, in the graph's order. */
export function ranBefore(graph: Graph, id: string): string[] {
  const before = reached(neighbours(withoutReturns(graph), true), id)

  return [...nodeIds(graph.nodes)].filter((node) => before.has(node))
}

/** Whether `id` cannot be reached from the trigger once `node` is taken out; true where no trigger stands. */
export function onEveryWay(graph: Graph, node: string, id: string): boolean {
  const trigger = triggerOf(graph)

  if (trigger === null || trigger.id === node) {
    return true
  }

  return !reached(neighbours(graph, false), trigger.id, node).has(id)
}

/** Whether an item can pass `id` round on its way from the loop's port `each` back to the loop. */
function passedRound(graph: Graph, loop: string, id: string): boolean {
  const edges = graph.edges.filter((edge) => edge.from !== loop || edge.port === EACH_PORT)

  return reached(neighbours({ ...graph, edges }, false), loop, id).has(loop)
}

/** A node the step before stops at, the port it is left by, and whether that is its failure. */
export interface Stop {
  id: string
  failed: boolean
  port: string
}

/** What a node gives the step after it by the port it is left by; null where its type says nothing. */
function givenBy(node: GraphNode | undefined, stop: Stop): Given[] | null {
  if (stop.failed) {
    return FAILURE
  }

  return node?.type === FOR_EACH ? sideOf(ownOf(node), stop.port === EACH_PORT) : ownOf(node)
}

/**
 * The nodes the step before stops at: walking back, a node that gives nothing is passed through, each node once for each
 * side. A loop is walked back from by what leads to it, never by its own steps.
 */
export function stepBefore(graph: Graph, id: string): Stop[] {
  const nodes = new Map(graph.nodes.map((node) => [node.id, node]))
  const { edges } = withoutReturns(graph)
  const into = (at: string) => edges.filter((edge) => edge.to === at)
  const passed = new Set<string>()
  const stops: Stop[] = []
  const walk = into(id)

  while (walk.length > 0) {
    const edge = walk.shift()!
    const node = nodes.get(edge.from)
    const failed = edge.port === FAILURE_PORT && leaves(node)
    const stop = { id: edge.from, failed, port: edge.port }
    const side = `${edge.from} ${node?.type === FOR_EACH ? edge.port : failed}`

    if (passed.has(side)) {
      continue
    }

    passed.add(side)

    if (givenBy(node, stop)?.length === 0) {
      walk.push(...into(edge.from))
    } else {
      stops.push(stop)
    }
  }

  return stops
}

/** The rows of what a source gives under `at`, none past a list. */
export function rowsOf(given: readonly Given[], at: string): Offered[] {
  return unlisted(given)
    .map((row) => ({
      path: `${at}${row.path}`,
      words: row.path.split('.').join(' › '),
      type: row.type,
      list: row.list === true,
      ...(row.fields === undefined ? {} : { fields: row.fields }),
    }))
}

/** What the run is given: the trigger's rows, a chat's text and the event's kept fields where nothing names them. */
function inputOf(trigger: GraphNode, kept: readonly TypedName[]): Source {
  const source = { key: 'input', heading: 'What this run is given', mayNotRun: false }
  const given = givenOf(trigger)

  if (given === null) {
    const text: Given[] = trigger.type === CHAT_TRIGGER ? [{ path: 'text', type: 'string' }] : []

    return { ...source, rows: rowsOf(text, 'input.'), byHand: { sentence: NAMES_NO_FIELD, prefix: 'input.' } }
  }

  if (trigger.type === 'trigger.event' && !given.some((row) => row.path.startsWith('fields.'))) {
    const fields: Given[] = kept.map((field) => ({ path: `fields.${field.name}`, type: field.type, ...(field.list ? { list: true as const } : {}) }))

    return { ...source, rows: rowsOf([...given, ...fields], 'input.'), byHand: { sentence: NOTHING_NAMES_FIELDS, prefix: 'input.fields.' } }
  }

  return { ...source, rows: rowsOf(given, 'input.'), byHand: null }
}

/**
 * What the nodes the step before stops at all give, typed where they agree; nothing where one says nothing. Null where
 * the walk back finds no node.
 */
function lastOf(graph: Graph, id: string, trigger: GraphNode | null): Source | null {
  const source = { key: 'last', heading: 'The step before', mayNotRun: false }
  const nodes = new Map(graph.nodes.map((node) => [node.id, node]))
  const stops = stepBefore(graph, id)
  const givenAt = (stop: Stop): Given[] | null => givenBy(nodes.get(stop.id), stop)
  const silent = stops.find((stop) => givenAt(stop) === null)

  if (stops.length === 0) {
    return null
  }

  if (silent !== undefined) {
    const sentence = silent.id === trigger?.id ? NAMES_NO_FIELD : SAYS_NOTHING

    return { ...source, rows: [], byHand: { sentence, prefix: 'last.' } }
  }

  const [first, ...others] = stops.map((stop) => unlisted(givenAt(stop)!))
  const rows = first!.flatMap((row): Given[] => {
    const same = others.map((given) => given.find((other) => other.path === row.path))

    if (same.some((other) => other === undefined)) {
      return []
    }

    const agree = same.every((other) => other!.type === row.type && (other!.list === true) === (row.list === true))

    // Two steps may name different fields for one list.
    const { fields, ...bare } = row

    return [agree ? (others.length > 0 ? bare : row) : { path: row.path, type: 'any' }]
  })

  return { ...source, rows: rowsOf(rows, 'last.'), byHand: null }
}

/** What `node` offers of `given`, under its id and its type; none where it gives nothing. */
function nodeSource(node: GraphNode, given: Given[] | null, mayNotRun: boolean): Source[] {
  if (given?.length === 0) {
    return []
  }

  const prefix = `nodes.${node.id}.`

  // A type that says nothing still gives its failure; one that says it has the two rows from the check.
  const rows = given ?? (leaves(node) ? FAILURE : [])

  return [
    {
      key: node.id,
      heading: `${node.id}, ${aType(node.type)}`,
      rows: rowsOf(rows, prefix),
      byHand: given === null ? { sentence: SAYS_NOTHING, prefix } : null,
      mayNotRun,
    },
  ]
}

/** What `node` gives the step `reader`: of a loop, what its side of the loop is given; none of a step in another loop. */
function givenTo(node: GraphNode, reader: GraphNode | undefined): Given[] | null {
  const elsewhere = node.loop !== undefined && node.loop !== reader?.loop

  if (elsewhere || (node.type === FOR_EACH && node.id === reader?.id)) {
    return []
  }

  return node.type === FOR_EACH ? sideOf(givenOf(node), reader?.loop === node.id) : givenOf(node)
}

/** What each item of the loop `id` can give: what the loop gives an item, then each of its steps in the graph's order. */
function sourcesInside(graph: Graph, id: string): Source[] {
  const loop = graph.nodes.find((node) => node.id === id)
  const steps = graph.nodes.filter((node) => node.loop === id)

  return [
    ...(loop === undefined ? [] : nodeSource(loop, sideOf(ownOf(loop), true), false)),
    ...steps.flatMap((step) => nodeSource(step, givenOf(step), passedRound(graph, id, step.id))),
  ]
}

/**
 * What can be chosen at node `id`: what the run is given where a trigger stands, each node that can have run before it
 * that gives something, then the step before where a node stands before it. `kept` is what the flow's newest kept
 * start of an event names. From `loop`, what the loop `id` and its steps give an item, and nothing else.
 */
export function sourcesFor(graph: Graph, id: string, kept: readonly TypedName[] = [], from: 'run' | 'loop' = 'run'): Source[] {
  if (from === 'loop') {
    return sourcesInside(graph, id)
  }

  const trigger = triggerOf(graph)
  const nodes = new Map(graph.nodes.map((node) => [node.id, node]))
  const before = ranBefore(graph, id)
    .filter((at) => at !== trigger?.id)
    .flatMap((at) => nodeSource(nodes.get(at)!, givenTo(nodes.get(at)!, nodes.get(id)), at === id || !onEveryWay(graph, at, id)))
  const last = lastOf(graph, id, trigger)

  return [...(trigger === null ? [] : [inputOf(trigger, kept)]), ...before, ...(last === null ? [] : [last])]
}

/** Every row the sources offer, by its path; the first of two rows of one path. */
export function offeredByPath(sources: readonly Source[]): Map<string, Offered> {
  const offered = new Map<string, Offered>()

  for (const row of sources.flatMap((source) => source.rows)) {
    if (!offered.has(row.path)) {
      offered.set(row.path, row)
    }
  }

  return offered
}

/** The node a path reads, where the sources say that it may not have run; else null. */
export function mayNotRunAt(sources: readonly Source[], path: string): string | null {
  const { kind, id } = sourceOf(path)

  return kind === 'node' && sources.some((source) => source.key === id && source.mayNotRun) ? id : null
}

/** What a field says under a value of the node `id`, which may not have run before the field's own. */
export const mayNotRunWords = (id: string): string =>
  `Not every run passes ${id} before this node; where it has not run, this is empty.`
