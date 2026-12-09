import { shallowRef, type ShallowRef } from 'vue'
import type { GraphEdge, GraphNode } from '../types'
import { copied } from './duplicate'
import type { Graph } from './edit'
import type { Positions } from './shape'
import { isId } from './shapeEdit'

export const CLIP_KEY = 'plexus:clipboard'

export interface ClipSource {
  flow: { slug: string; name: string }
  version: { id: number; number: number }
}

export interface ClipNode extends Omit<GraphNode, 'problems'> {
  at: { x: number; y: number }
}

export interface Clip {
  plexus: 'nodes'
  v: 1
  source: ClipSource
  nodes: ClipNode[]
  edges: GraphEdge[]
}

export function clipOf(graph: Graph, ids: readonly string[], places: Positions, source: ClipSource): Clip | null {
  const chosen = ids.flatMap((id) => graph.nodes.filter((node) => node.id === id).slice(0, 1)).filter((node, at, all) => all.findIndex((other) => other.id === node.id) === at)

  if (chosen.length === 0) {
    return null
  }

  const found = new Map(chosen.map((node) => [node.id, placeOf(places, node.id)]))
  const placed = [...found.values()].filter((place) => place !== null)
  const left = Math.min(...placed.map((place) => place.x))
  const top = Math.min(...placed.map((place) => place.y))

  return {
    plexus: 'nodes',
    v: 1,
    source: { flow: { slug: source.flow.slug, name: source.flow.name }, version: { id: source.version.id, number: source.version.number } },
    nodes: chosen.map((node) => {
      const { problems: _problems, ...kept } = node
      const place = found.get(node.id)

      return {
        ...kept,
        ports: [...node.ports],
        config: copied(node.config),
        ...(node.reads === undefined ? {} : { reads: [...node.reads] }),
        at: place === null || place === undefined ? { x: 0, y: 0 } : { x: place.x - left, y: place.y - top },
      }
    }),
    edges: graph.edges.filter((edge) => found.has(edge.from) && found.has(edge.to)).map((edge) => ({ from: edge.from, port: edge.port, to: edge.to })),
  }
}

/** A place counts only with two finite numbers, as the node's own property of `places` (an id may be `__proto__`). */
function placeOf(places: Positions, id: string): { x: number; y: number } | null {
  const place: { x?: unknown; y?: unknown } | undefined = Object.hasOwn(places, id) ? places[id] : undefined

  return typeof place?.x === 'number' && typeof place.y === 'number' && Number.isFinite(place.x) && Number.isFinite(place.y) ? { x: place.x, y: place.y } : null
}

const isRecord = (value: unknown): value is Record<string, unknown> => typeof value === 'object' && value !== null && !Array.isArray(value)

const isStrings = (value: unknown): value is string[] => Array.isArray(value) && value.every((one) => typeof one === 'string')

const orNull = (value: unknown): value is boolean | null => typeof value === 'boolean' || value === null

/** The node a value holds, built from the fields read; null for a value that is not one. */
function nodeFrom(value: unknown): ClipNode | null {
  if (!isRecord(value)) {
    return null
  }

  const { id, type, known, trigger, calls_model: callsModel, ports, reads, config, at } = value

  if (typeof id !== 'string' || !isId(id) || typeof type !== 'string' || typeof known !== 'boolean' || !orNull(trigger) || !orNull(callsModel) || !isStrings(ports)) {
    return null
  }

  if ((reads !== undefined && !isStrings(reads)) || !isRecord(config) || !isRecord(at)) {
    return null
  }

  const { x, y } = at

  if (typeof x !== 'number' || typeof y !== 'number' || !Number.isFinite(x) || !Number.isFinite(y)) {
    return null
  }

  return { id, type, known, trigger, calls_model: callsModel, ports: [...ports], ...(reads === undefined ? {} : { reads: [...reads] }), config: copied(config), at: { x, y } }
}

/**
 * The clip a value holds, or null when it is not one. A value read back from a storage is untrusted: this is the one
 * place that turns it into a clip, and what it answers is built from the fields read, never the value itself.
 */
export function clipFrom(value: unknown): Clip | null {
  if (!isRecord(value) || value.plexus !== 'nodes' || value.v !== 1 || !isRecord(value.source) || !Array.isArray(value.nodes) || !Array.isArray(value.edges)) {
    return null
  }

  const { flow, version } = value.source

  if (!isRecord(flow) || !isRecord(version) || typeof flow.slug !== 'string' || typeof flow.name !== 'string' || !Number.isInteger(version.id) || !Number.isInteger(version.number)) {
    return null
  }

  const nodes: ClipNode[] = []
  const ids = new Set<string>()

  for (const one of value.nodes) {
    const read = nodeFrom(one)

    if (read === null || ids.has(read.id)) {
      return null
    }

    ids.add(read.id)
    nodes.push(read)
  }

  const edges: GraphEdge[] = []

  for (const one of value.edges) {
    if (!isRecord(one) || typeof one.from !== 'string' || typeof one.port !== 'string' || typeof one.to !== 'string' || !ids.has(one.from) || !ids.has(one.to)) {
      return null
    }

    edges.push({ from: one.from, port: one.port, to: one.to })
  }

  if (nodes.length === 0) {
    return null
  }

  return { plexus: 'nodes', v: 1, source: { flow: { slug: flow.slug, name: flow.name }, version: { id: version.id as number, number: version.number as number } }, nodes, edges }
}

/** What was copied in this page, kept for when the storage refuses: it lives as long as the page. */
let memory: Clip | null = null

/** What the storage holds as a clip; null for nothing, for what is not a clip, and for a storage that cannot be read. */
function stored(storage: () => Storage): Clip | null {
  try {
    const text = storage().getItem(CLIP_KEY)

    return text === null ? null : clipFrom(JSON.parse(text))
  } catch {
    return null
  }
}

/**
 * The clipboard of nodes: in the tab's `sessionStorage` under one key, and in the page's memory when the storage
 * refuses. It is never written anywhere else, and never sent. `clip` is what the storage held at setup when that is a
 * clip, else the memory.
 */
export function useClipboard(storage: () => Storage = () => window.sessionStorage): { clip: Readonly<ShallowRef<Clip | null>>; copy(clip: Clip): void } {
  const clip = shallowRef<Clip | null>(stored(storage) ?? memory)

  function copy(taken: Clip): void {
    clip.value = taken
    memory = taken

    try {
      storage().setItem(CLIP_KEY, JSON.stringify(taken))
    } catch {
      // A storage that is full or blocked: the clip stays in memory, and nothing is said. An older clip it still holds
      // is taken out, so that the next reading does not prefer it to this one.
      try {
        storage().removeItem(CLIP_KEY)
      } catch {
        // The storage refuses this too: the memory is all there is.
      }
    }
  }

  return { clip, copy }
}
