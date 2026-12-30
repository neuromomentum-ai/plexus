import type { Graph } from '../graph/edit'
import { FAILURE_PORT } from '../graph/shape'
import { compare, isObject } from '../plain'
import type { GraphNode } from '../types'
import { givenOf, rowsOf as rowsGiven, type Source } from '../values/offered'

export function nodesOf(graph: Graph | null): { outputs: string[]; others: string[] } {
  const nodes = graph?.nodes ?? []
  const ids = (outputs: boolean) => nodes.filter((node) => (node.type === 'output') === outputs).map((node) => node.id).sort(compare)

  return { outputs: ids(true), others: ids(false) }
}

/** Whether a node is stored and none of the nodes listed. */
export const lacksNode = (nodes: { outputs: string[]; others: string[] } | string[], node: string): boolean =>
  node !== '' && !(Array.isArray(nodes) ? nodes : [...nodes.outputs, ...nodes.others]).includes(node)

/** Whether the node is a step of a loop that skips a failed item: a step that failed there left by the port `error`. */
function maySkip(graph: Graph, { loop }: GraphNode): boolean {
  return loop !== undefined && graph.nodes.some(({ id, config }) => id === loop && config.item_fails === 'skip')
}

/** The ports a run may have left the node by; none of a node that ends a run. */
export function portsOf(graph: Graph | null, node: string): string[] {
  const found = graph?.nodes.find((candidate) => candidate.id === node)

  if (graph === null || found === undefined || found.ports.length === 0) {
    return []
  }

  return maySkip(graph, found) ? [...new Set([...found.ports, FAILURE_PORT])] : found.ports
}

/** The names the output node `ended` names in its data; with none, or one that is no output, those of every output node. */
export function dataNames(graph: Graph | null, ended: string | null): string[] {
  const outputs = (graph?.nodes ?? []).filter((node) => node.type === 'output')
  const chosen = outputs.filter((node) => node.id === ended)
  const names = (chosen.length > 0 ? chosen : outputs).flatMap((node) => {
    const data = node.config.data

    return isObject(data) ? Object.keys(data) : []
  })

  return [...new Set(names)].sort(compare)
}

/** What every node gives that is a text and no list, by node, as `nodes.<id>.<key>`; a node that says nothing takes its key by hand. */
export function textsGiven(graph: Graph | null): Source[] {
  return (graph?.nodes ?? []).flatMap((node): Source[] => {
    const given = givenOf(node)

    if (given !== null && given.length === 0) {
      return []
    }

    const prefix = `nodes.${node.id}.`
    const source = { key: node.id, heading: node.id, mayNotRun: false }

    if (given === null) {
      return [{ ...source, rows: [], byHand: { sentence: 'This type does not say what it gives.', prefix } }]
    }

    return [{ ...source, rows: rowsGiven(given, prefix).filter((row) => row.type === 'string' && !row.list), byHand: null }]
  })
}

export function versionLine(number: number | null): string {
  return number === null ? 'This flow has no version yet.' : `The nodes and ports are those of version ${number}, the newest version of the flow.`
}
