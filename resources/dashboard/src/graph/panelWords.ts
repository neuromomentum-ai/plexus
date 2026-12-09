/** What the node's panel says of editing the graph's shape, and the rows of its port choices: pure, so each is tested alone. */
import type { GraphEdge } from '../types'
import { compare } from './shape'

/**
 * What the node is to the stored version, when it is not what that version has; null for a node that is. `origin` is the id
 * it has there, null for a node that is new; `storedHas` whether the stored version holds a node of this id all the same
 * (a new node that took the id of one deleted).
 */
export function originLine(id: string, origin: string | null, version: number, storedHas = false): string | null {
  if (origin === null) {
    if (storedHas) {
      return `New: it replaces the node ${id} of version ${version}.`
    }

    return `New: version ${version} has no node ${id}.`
  }

  return origin === id ? null : `Named ${origin} in version ${version}.`
}

/** Said after a rename, until another node is chosen: `from` is the id the node had just before. */
export function renamedWords(from: string): string {
  return `Renamed from ${from}. Settings of other nodes that read ${from} are not changed: the line under the graph names each one the check knows of.`
}

/** Who reads a node: up to three by id, and past three their number with the first three; empty for none. */
export function readersWords(readers: readonly string[]): string {
  const [a, b, c] = readers

  switch (readers.length) {
    case 0:
      return ''
    case 1:
      return `The node ${a} reads it.`
    case 2:
      return `The nodes ${a} and ${b} read it.`
    case 3:
      return `The nodes ${a}, ${b} and ${c} read it.`
    default:
      return `${readers.length} nodes read it: ${a}, ${b}, ${c} and ${readers.length - 3} more.`
  }
}

/** Said beside a reading of a node that no setting of the reader holds. */
export const CODED = "in the type's code"

/** Said under the readings when one of them is in the type's code. */
export const CODED_HELP = "A reading in the type's code is not changed by a setting: the graph needs a node of that id."

/** Said last among the readings when the edited graph could not be checked: they are as stored, or as the edited copy holds them, and may be out of date. */
export const READS_UNCHECKED = 'May be out of date: your edits could not be checked.'

/** Said beside a reading of a node the graph does not have. */
export function noNodeWords(id: string): string {
  return `The graph has no node ${id}.`
}

/** How many connections leave the node or reach it; one from the node to itself counts once. */
export function connectionsOf(edges: readonly GraphEdge[], id: string): number {
  return edges.filter((edge) => edge.from === id || edge.to === id).length
}

/**
 * The rows of a node's port choices: each port the node lists, in its order, then each port a connection leaves by that
 * it does not list (by name). `to` is where the first connection leaving that port leads, '' when none does.
 */
export function portRows(node: { id: string; ports: readonly string[] }, edges: readonly GraphEdge[]): { port: string; to: string }[] {
  const leaving = edges.filter((edge) => edge.from === node.id)
  const extra = [...new Set(leaving.map((edge) => edge.port))].filter((port) => !node.ports.includes(port)).sort(compare)

  return [...node.ports, ...extra].map((port) => ({ port, to: leaving.find((edge) => edge.port === port)?.to ?? '' }))
}

/** What the button beside a port's choice says: it chooses the node the port leads to. */
export function goToWords(target: string): string {
  return `Go to ${target}`
}

/**
 * The nodes a port can lead to, as the list of nodes has them, without a trigger (which takes no input); the node it leads to
 * now is among them even when it is a trigger, or when the graph lacks it.
 */
export function portTargets(order: readonly string[], to: string, triggers: ReadonlySet<string>): string[] {
  const offered = order.filter((id) => id === to || !triggers.has(id))

  return to === '' || offered.includes(to) ? offered : [...offered, to]
}
