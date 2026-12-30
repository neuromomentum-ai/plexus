import { computed, shallowRef } from 'vue'
import type { Field, GraphEdge, GraphNode } from '../types'
import type { FormOf } from './readers'
import type { Positions } from './shape'
import { connected, disconnected, idProblem, nextId, renamed, sameGraph, withConfig, withNode, withNodes, withoutConnections, withoutNode, withoutNodes, withPortsMoved } from './shapeEdit'
import { has, isObject, replacedAt, without } from '../plain'

type Config = Record<string, unknown>

export interface Graph {
  nodes: GraphNode[]
  edges: GraphEdge[]
}

/** A graph as the server reads it from the interface. */
export interface GraphToSend {
  schema: 1
  nodes: { id: string; type: string; config: Record<string, unknown>; position?: { x: number; y: number } }[]
  edges: GraphEdge[]
}

/** What a field left empty means: no value at all, so the key is not in the config. Nought and false are values. */
export function empty(value: unknown): boolean {
  return (
    value === '' ||
    value === null ||
    value === undefined ||
    (Array.isArray(value) && value.length === 0) ||
    (isObject(value) && Object.keys(value).length === 0)
  )
}

/**
 * The config with `key` set to `value`, as a new object: a key that is there keeps its place and a new one comes last.
 * An empty value takes the key out, so the type's default applies and a version edited back to what it was is the same one.
 */
export function withSetting(config: Config, key: string, value: unknown): Config {
  if (empty(value)) {
    return without(config, [key])
  }

  return { ...config, [key]: value }
}

/**
 * The config without the key at the path and without each parent that removal leaves empty, as a new object; the same
 * object when nothing is at the path (a parent that is absent or no object is left as it is).
 */
export function withoutAt(config: Config, path: readonly string[]): Config {
  const [key, ...rest] = path

  if (key === undefined || !has(config, key)) {
    return config
  }

  if (rest.length === 0) {
    return without(config, [key])
  }

  const child = config[key]

  if (!isObject(child)) {
    return config
  }

  const next = withoutAt(child, rest)

  if (next === child) {
    return config
  }

  return Object.keys(next).length === 0
    ? without(config, [key])
    : replacedAt(config, key, next)
}

/** The entries of the config that no field of the form names, in the config's order, and not the key a field of its own holds at the `held` path. */
export function otherSettings(config: Config, form: Field[], held: readonly string[] | null = null): Config {
  const others = without(config, form.map((field) => field.key))

  return held === null ? others : withoutAt(others, held)
}

/**
 * Whether two configs say the same thing to the engine: the order of an object's keys does not matter, the order of a
 * list's items does, and an empty list and an empty object are one thing (PHP decodes both to an empty array).
 */
export function sameConfig(a: unknown, b: unknown): boolean {
  if (empty(a) && empty(b) && typeof a === 'object' && typeof b === 'object' && a !== null && b !== null) {
    return true
  }

  if (Array.isArray(a) && Array.isArray(b)) {
    return a.length === b.length && a.every((item, index) => sameConfig(item, b[index]))
  }

  if (isObject(a) && isObject(b)) {
    const keys = Object.keys(a)

    return keys.length === Object.keys(b).length && keys.every((key) => has(b, key) && sameConfig(a[key], b[key]))
  }

  return Object.is(a, b)
}

/** Whether the stored graph's node has the key in its config, and what it holds. */
export function fieldWas(stored: Graph, id: string, key: string): { set: boolean; value: unknown } {
  const config = stored.nodes.find((node) => node.id === id)?.config

  return config !== undefined && has(config, key) ? { set: true, value: config[key] } : { set: false, value: undefined }
}

/** The graph as the server reads it: a node's id, type, config and, when it has a finite one, its position in whole numbers. */
export function graphToSend(graph: Graph, positions: Positions): GraphToSend {
  return {
    schema: 1,
    nodes: graph.nodes.map((node) => {
      const at = has(positions, node.id) ? positions[node.id] : undefined
      const sent: GraphToSend['nodes'][number] = { id: node.id, type: node.type, config: node.config }

      if (at !== undefined && Number.isFinite(at.x) && Number.isFinite(at.y)) {
        sent.position = { x: Math.round(at.x), y: Math.round(at.y) }
      }

      return sent
    }),
    edges: graph.edges.map((edge) => ({ from: edge.from, port: edge.port, to: edge.to })),
  }
}

interface Copy {
  /** The stored graph this copy was made from. */
  of: Graph
  graph: Graph
  /** For each node of the copy, the id it has in the stored graph; null for a node that was added. */
  origins: ReadonlyMap<string, string | null>
}

/** The copy as `useEditedGraph` holds it: handed out by `snapshot()` and put back by `restore()`. */
export type EditedCopy = Copy

/**
 * An edited copy of the stored graph, which is never changed. `graph` is the stored graph itself until something is changed,
 * and again when the copy says what it says; otherwise a new object per edit. When the stored graph is another one, the edits go.
 */
export function useEditedGraph(stored: () => Graph | null, formOf: FormOf) {
  const held = shallowRef<Copy | null>(null)

  /** The copy, when it was made from the stored graph there is now. */
  function copy(): Copy | null {
    const base = stored()

    return base !== null && held.value !== null && held.value.of === base ? held.value : null
  }

  const graph = computed((): Graph | null => {
    const base = stored()

    return base === null ? null : (copy()?.graph ?? base)
  })

  const isEdited = computed(() => graph.value !== stored())

  /** The stored id of the node `id` of the copy; null for an added node and for an id the copy lacks. */
  function origin(id: string): string | null {
    const made = copy()

    if (made !== null) {
      return made.origins.get(id) ?? null
    }

    return stored()?.nodes.some((node) => node.id === id) === true ? id : null
  }

  /** What there is to change now: the copy, or the stored graph with every node its own origin. */
  function now(base: Graph): { graph: Graph; origins: Map<string, string | null> } {
    const made = copy()

    return made === null
      ? { graph: base, origins: new Map(base.nodes.map((node) => [node.id, node.id])) }
      : { graph: made.graph, origins: new Map(made.origins) }
  }

  /** Keeps the graph as the copy, unless it says what the stored graph says: then there is no copy. */
  function keep(base: Graph, next: Graph, origins: Map<string, string | null>): void {
    held.value = sameGraph(base, next) ? null : { of: base, graph: next, origins }
  }

  /** Sets the config of a node of the copy, an added one too; one changed back to what is stored is not an edit. */
  function setConfig(id: string, config: Config): void {
    const base = stored()

    if (base === null) {
      return
    }

    const here = now(base)
    const next = withConfig(here.graph, id, config)

    if (next !== here.graph) {
      keep(base, next, here.origins)
    }
  }

  /** Sets the config of a node and moves its edges by `ports` (withPortsMoved), as one change of the copy. */
  function setConfigWithPorts(id: string, config: Config, ports: readonly { from: string; to: string }[]): void {
    const base = stored()

    if (base === null) {
      return
    }

    const here = now(base)
    const next = withPortsMoved(withConfig(here.graph, id, config), id, ports)

    if (next !== here.graph) {
      keep(base, next, here.origins)
    }
  }

  /**
   * Adds a node of the type with the next free id and the starting settings given (none unless given), and answers the
   * id; with nothing stored it does nothing and answers ''.
   */
  function add(type: string, config: Config = {}): string {
    const base = stored()

    if (base === null) {
      return ''
    }

    const here = now(base)
    const id = nextId(here.graph, type)

    here.origins.set(id, null)
    keep(base, withNode(here.graph, type, id, config), here.origins)

    return id
  }

  function remove(id: string): void {
    const base = stored()

    if (base === null) {
      return
    }

    const here = now(base)
    const next = withoutNode(here.graph, id)

    if (next !== here.graph) {
      here.origins.delete(id)
      keep(base, next, here.origins)
    }
  }

  /** Deletes several nodes at once, with every connection from or to any of them. */
  function removeMany(ids: readonly string[]): void {
    const base = stored()

    if (base === null) {
      return
    }

    const here = now(base)
    const next = withoutNodes(here.graph, ids)

    if (next !== here.graph) {
      ids.forEach((id) => here.origins.delete(id))
      keep(base, next, here.origins)
    }
  }

  /** How many settings the last rename rewrote; 0 after one refused or to the same id. */
  let renameChanged = 0

  /**
   * Renames a node, with every setting that reads it; answers the sentence of what is wrong with the new id (and then
   * nothing changes), else null.
   */
  function rename(from: string, to: string): string | null {
    const base = stored()
    const here = base === null ? null : now(base)
    const problem = idProblem(here?.graph ?? { nodes: [], edges: [] }, from, to)
    renameChanged = 0

    if (problem !== null || base === null || here === null) {
      return problem
    }

    const { graph: next, changed } = renamed(here.graph, from, to, formOf)
    renameChanged = changed

    if (next !== here.graph) {
      here.origins.set(to, here.origins.get(from) ?? null)
      here.origins.delete(from)
      keep(base, next, here.origins)
    }

    return null
  }

  function connect(from: string, port: string, to: string): void {
    const base = stored()

    if (base === null) {
      return
    }

    const here = now(base)
    const next = connected(here.graph, from, port, to)

    if (next !== here.graph) {
      keep(base, next, here.origins)
    }
  }

  function disconnect(from: string, port: string): void {
    const base = stored()

    if (base === null) {
      return
    }

    const here = now(base)
    const next = disconnected(here.graph, from, port)

    if (next !== here.graph) {
      keep(base, next, here.origins)
    }
  }

  /** Adds nodes and the edges among them last, each an added node (no origin); nothing to add, or nothing stored, changes nothing. */
  function insert(nodes: readonly GraphNode[], edges: readonly GraphEdge[]): void {
    const base = stored()

    if (base === null || (nodes.length === 0 && edges.length === 0)) {
      return
    }

    const here = now(base)

    nodes.forEach((node) => here.origins.set(node.id, null))
    keep(base, withNodes(here.graph, nodes, edges), here.origins)
  }

  /**
   * Takes every connection from or to each of the nodes away, in one edit: the copy is made once, since keep() compares the
   * whole graph with the stored one. Nodes with none are no edit.
   */
  function disconnectAll(ids: readonly string[]): void {
    const base = stored()

    if (base === null) {
      return
    }

    const here = now(base)
    const next = ids.reduce((graph, id) => withoutConnections(graph, id), here.graph)

    if (next !== here.graph) {
      keep(base, next, here.origins)
    }
  }

  function reset(): void {
    held.value = null
  }

  /** The held copy, when it was made from the stored graph there is now; else null. */
  function snapshot(): EditedCopy | null {
    return copy()
  }

  /** Holds the copy as it is (null: none); a copy of another stored graph is then no copy, as `copy()` says. */
  function restore(made: EditedCopy | null): void {
    held.value = made
  }

  /** Makes a graph built over the stored one the copy; one that says what the stored graph says is none. */
  function resume(made: { graph: Graph; origins: Map<string, string | null> }): void {
    const base = stored()

    if (base !== null) {
      keep(base, made.graph, made.origins)
    }
  }

  return { graph, isEdited, origin, setConfig, setConfigWithPorts, add, remove, removeMany, rename, renameChanged: (): number => renameChanged, connect, disconnect, insert, disconnectAll, reset, snapshot, restore, resume }
}
