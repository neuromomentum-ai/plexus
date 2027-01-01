/** What the node's panel says of editing the graph's shape, and the rows of its port choices: pure, so each is tested alone. */
import type { GraphEdge } from '../types'
import { nodeRead } from './reads'
import { compare } from '../plain'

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

/**
 * Said after a rename, until another node is chosen: `from` is the id the node had just before, `changed` the settings
 * rewritten, `cases` how many of the flow's cases name `from`, `judge` the path the cases' judge is shown.
 */
export function renamedWords(from: string, to: string, changed: number, cases: number, judge: string | null): string {
  const settings = changed === 0 ? [] : [changed === 1 ? `1 setting that reads ${from} now reads ${to}.` : `${changed} settings that read ${from} now read ${to}.`]
  const named = cases === 0 ? [] : [cases === 1 ? `1 case names ${from}; it is not changed.` : `${cases} cases name ${from}; they are not changed.`]
  const shown = judge !== null && nodeRead(judge) === from ? [`The cases' judge is shown ${judge}, and the graph has no node ${from}.`] : []

  return [`Renamed from ${from}.`, ...settings, ...named, ...shown].join(' ')
}

/** Who reads a node, or the nodes of a group: up to three by id, and past three their number with the first three; empty for none. */
export function readersWords(readers: readonly string[], what: 'it' | 'them' = 'it'): string {
  const [a, b, c] = readers

  switch (readers.length) {
    case 0:
      return ''
    case 1:
      return `The node ${a} reads ${what}.`
    case 2:
      return `The nodes ${a} and ${b} read ${what}.`
    case 3:
      return `The nodes ${a}, ${b} and ${c} read ${what}.`
    default:
      return `${readers.length} nodes read ${what}: ${a}, ${b}, ${c} and ${readers.length - 3} more.`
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
 * it does not list (by name); none for a port with no name. `to` is where the first connection leaving that port leads,
 * '' when none does.
 */
export function portRows(node: { id: string; ports: readonly string[] }, edges: readonly GraphEdge[]): { port: string; to: string }[] {
  const leaving = edges.filter((edge) => edge.from === node.id)
  const extra = [...new Set(leaving.map((edge) => edge.port))].filter((port) => !node.ports.includes(port)).sort(compare)

  return [...node.ports, ...extra].filter((port) => port !== '').map((port) => ({ port, to: leaving.find((edge) => edge.port === port)?.to ?? '' }))
}

/** What is said of a port no connection leaves. */
export const LEADS_NOWHERE = 'leads nowhere'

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
