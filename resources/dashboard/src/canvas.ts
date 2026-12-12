/** The canvas page's words and first choices, apart from the page so each is tested alone. */
import { overruledWords, STILL_ACTIVE } from './evaluation'
import { EVALUATION_STATUS } from './evaluations/names'
import { count, shortHash, stateWord } from './format'
import type { CheckState } from './graph/check'
import { BUILT_IN_TYPES } from './graph/builtIn'
import { compare, drawable } from './graph/shape'
import type { ResourceState } from './resource'
import { WAIT } from './runs/waits'
import { heldSkillsLines } from './skills/words'
import type { DocumentsAgainst, GraphEdge, GraphNode, HeldSkill } from './types'
import { documentsLines } from './versions/documents'

/** Below this width the page opens as the list, which reads better than a drawing on a phone. */
export const NARROW = '(max-width: 767.98px)'

/** From this width (Tailwind's `lg`) the node's panel stands beside the graph and scrolls on its own. */
export const WIDE = '(min-width: 64rem)'

/**
 * Where the flow stands, from the version's side, and of the active version, when the evaluation its state follows
 * failed (an overrule withdrawn, a new play), that it answers all the same: on its own canvas and on another version's
 * alike, since the flow's card leads to the latest version's canvas, not the active one's. Then, of a version whose
 * evaluation passed with plays a person overruled, how many: the canvas, like the cards, never says a pass without
 * saying what it stands on. The pass is named as this version's, since the sentences before may be of another version.
 * Then, of this version's documents: those behind their source, then those whose source cannot be read here. Last, the
 * skills it holds, and those whose copy has changed in the library since or that it no longer has.
 */
export function standing(
  version: {
    id: number
    flow: { active_version: { id: number; number: number; evaluation?: { status: string } | null } | null }
    evaluation?: { status: string; overruled: number } | null
    documents?: DocumentsAgainst
    held_skills?: HeldSkill[]
  },
  edited = false,
): string {
  const active = version.flow.active_version
  const line = active === null ? 'No version is active yet.' : active.id === version.id ? 'This is the active version.' : `Version ${active.number} is active.`
  const answers = active !== null && active.evaluation?.status === EVALUATION_STATUS.failed ? ` It ${STILL_ACTIVE}` : ''
  const evaluation = version.evaluation ?? null
  const overruled = evaluation !== null && evaluation.status === EVALUATION_STATUS.passed && evaluation.overruled > 0 ? ` This version's evaluation passed, with ${overruledWords(evaluation.overruled)}.` : ''

  const documents = documentsLines(version.documents).map((sentence) => ` ${sentence}`).join('')
  const skills = heldSkillsLines(version.held_skills).map((sentence) => ` ${sentence.text}`).join('')

  return edited ? `Edited, not saved. ${line}${answers}${overruled}${documents}${skills}` : `${line}${answers}${overruled}${documents}${skills}`
}

/**
 * What the page does when a save has been answered: `go` to the new version; `stay` when the graph was edited after it
 * was sent (those edits are not in the version, and must not be dropped by leaving); `none` when no version was made or
 * the reader is no longer on the page.
 */
export function afterSave(saved: { created: boolean; sent: object | null; current: object | null; here: boolean }): 'go' | 'stay' | 'none' {
  if (!saved.created || !saved.here) {
    return 'none'
  }

  return saved.current === saved.sent ? 'go' : 'stay'
}

/**
 * What the note says after a save was answered, given what `afterSave()` chose: empty for `go` (the page opens the
 * version the note was saved with); for `stay` empty only when it still says what was sent, so a note typed since is
 * kept; and as it is for `none`, when no version was made.
 */
export function noteAfterSave(next: 'go' | 'stay' | 'none', sent: string, now: string): string {
  if (next === 'go') {
    return ''
  }

  return next === 'stay' && now === sent ? '' : now
}

/** What a save that made version N says when the graph has been edited since it was sent. */
export function editedSinceWords(number: number): string {
  return `Saved as version ${number}. You have edited since: those edits are not in it.`
}

/** The number a save would get: the flow's highest version number plus one. */
export function nextNumber(versions: readonly { number: number }[]): number {
  return versions.reduce((highest, version) => Math.max(highest, version.number), 0) + 1
}

export interface SaveBar {
  edited: boolean
  saving: boolean
  /** A field holds what cannot be sent. */
  unsendable: boolean
  /** The last check, or the last refusal of a save, found problems in the graph as it is. */
  problems: boolean
  /** The form could not be read ({@see formUnread}): nothing can be edited. */
  unread: boolean
}

/** Why "Save as version N" cannot save now, in a sentence; null when it can. While the check is under way it can: the server judges the graph anyway. */
export function saveReason(bar: SaveBar): string | null {
  if (bar.saving) {
    return 'Saving…'
  }

  // Text that does not parse is not an edit, so the field comes before "Nothing is edited."
  if (bar.unsendable) {
    return 'A field holds what cannot be sent: mend it to save.'
  }

  if (bar.problems) {
    return "Mend the graph's problems to save."
  }

  if (bar.unread) {
    return 'The form could not be read.'
  }

  return bar.edited ? null : 'Nothing is edited.'
}

/**
 * What the read-only panel says of one who may edit when the registry the form is drawn from could not be read (it
 * failed, or was refused); nothing while it is still loading, once it is read, or of one who may not edit.
 */
export function formUnread(mayEdit: boolean, registry: ResourceState): string | null {
  return mayEdit && (registry === 'failed' || registry === 'forbidden') ? 'The form for these settings could not be read: they are shown as stored.' : null
}

/** The refusal of a save while the graph is still the one that was refused (the next edit makes a new graph); else none. */
export function refusalShown<R extends { of: object }>(refusal: R | null, current: object | null): R | null {
  return refusal !== null && refusal.of === current ? refusal : null
}

/** The graph with each node's problems as the map says them (none for a node it does not name); ports and the rest are kept. */
export function withProblems<N extends { id: string }>(graph: { nodes: N[]; edges: GraphEdge[] }, byNode: ReadonlyMap<string, string[]>): { nodes: (N & { problems: string[] })[]; edges: GraphEdge[] } {
  return { nodes: graph.nodes.map((node) => ({ ...node, problems: byNode.get(node.id) ?? [] })), edges: graph.edges }
}

/** The paragraph under the panel's form: what a save makes and leaves, and what it keeps, for the version the panel is on. */
export function panelFoot(foot: { next: number; number: number; knowledge: readonly string[] }): string {
  return [
    `Saving makes version ${foot.next} and leaves version ${foot.number} as it is.`,
    foot.knowledge.length > 0 ? `It keeps version ${foot.number}'s documents, but for the library's bases: one is copied in when a node first names it, and left out when none does.` : null,
    'A version that calls a model can be activated once its evaluation has passed.',
  ]
    .filter((part) => part !== null)
    .join(' ')
}

/** The keys of each node's form that hold what cannot be sent, as a new map: the one given is not changed. */
export function markInvalid(held: ReadonlyMap<string, ReadonlySet<string>>, node: string, key: string, invalid: boolean): Map<string, ReadonlySet<string>> {
  const next = new Map(held)
  const keys = new Set(held.get(node))

  if (invalid) {
    keys.add(key)
  } else {
    keys.delete(key)
  }

  if (keys.size === 0) {
    next.delete(node)
  } else {
    next.set(node, keys)
  }

  return next
}

/** Whether any field of any node holds what cannot be sent. */
export function anyInvalid(held: ReadonlyMap<string, ReadonlySet<string>>): boolean {
  return held.size > 0
}

/** The bottom line: the graph as drawn, counted; whether it is valid is known only when this application can read it. */
export function graphSentence(readable: boolean, graph: { nodes: GraphNode[]; edges: GraphEdge[] }): string {
  const drawn = drawable(graph)
  const counts = `${count(drawn.nodes.length, 'node', 'nodes')}, ${count(drawn.edges.length, 'connection', 'connections')}`

  if (!readable) {
    return `Shown as stored: ${counts}.`
  }

  const callers = drawn.nodes.filter((node) => node.calls_model === true).length
  const calls = callers === 0 ? 'no node calls a model' : callers === 1 ? '1 node calls a model' : `${count(callers, 'node', 'nodes')} call a model`

  return `The graph is valid: ${counts}, ${calls}.`
}

/** What the line under the graph knows of the check; `problemCount` is the nodes' problems and the graph's own together. */
export interface CheckLine {
  edited: boolean
  readable: boolean
  state: CheckState
  problemCount: number
  valid: boolean
  /** The server's own sentence of a graph it refused to read, when it gave one. */
  sentence: string | null
}

/**
 * The bottom line once a graph may be edited: as `graphSentence` says it while nothing is edited, and while edited what
 * the check answered. `graph` is the edited graph as checked.
 */
export function checkSentence(line: CheckLine, graph: { nodes: GraphNode[]; edges: GraphEdge[] }): string {
  if (!line.edited || line.state === 'idle') {
    return graphSentence(line.readable, graph)
  }

  switch (line.state) {
    case 'checking':
      return 'Checking…'
    case 'ended':
      return 'Your session has ended: reload the page to go on editing.'
    case 'refused':
      return 'You may not check a graph.'
    case 'failed':
      return line.sentence ?? 'The graph could not be checked.'
    default:
      return line.problemCount > 0
        ? count(line.problemCount, 'problem', 'problems')
        : line.valid
          ? graphSentence(true, graph)
          : 'The graph is not valid.'
  }
}

export interface CheckProblem {
  /** The node the line leads to when pressed; null for one of the graph's own. */
  node: string | null
  /** The whole line, a node's with its id before it. */
  text: string
}

/** The sentence for a node no connection leads to from the trigger, as the check holds it: in the page's words (graph/words.ts). */
const UNREACHED = 'no connection reaches this node from the trigger'

/** More nodes than this that are not reached are said in one line: cutting one connection leaves every node after it unreached. */
const UNREACHED_APART = 3

/**
 * Each problem the check named, a line each: the nodes' in the order of the graph's nodes, then the graph's own. When
 * more than three nodes are not reached from the trigger they are one line, the first, which leads to the node to mend.
 */
export function checkProblems(graph: { nodes: readonly GraphNode[]; edges: readonly GraphEdge[] }, byNode: ReadonlyMap<string, string[]>, own: readonly string[]): CheckProblem[] {
  const unreached = graph.nodes.filter((node) => (byNode.get(node.id) ?? []).includes(UNREACHED)).map((node) => node.id)
  const together = unreached.length > UNREACHED_APART
  const about = graph.nodes.flatMap((node) =>
    (byNode.get(node.id) ?? []).filter((text) => !(together && text === UNREACHED)).map((text) => ({ node: node.id, text: `${node.id}: ${text}` })),
  )

  return [...(together ? [unreachedLine(unreached, new Set(graph.nodes.map((node) => node.id)), graph.edges)] : []), ...about, ...own.map((text) => ({ node: null, text }))]
}

/**
 * The one line for the nodes that are not reached: their number, and those of them no connection leads to (one from a
 * node to itself, or from a node the graph lacks, aside), which is where a connection was cut or never made; up to two by id, then their number. When a
 * connection leads to each (they go round), the first by id.
 */
function unreachedLine(unreached: readonly string[], ids: ReadonlySet<string>, edges: readonly GraphEdge[]): CheckProblem {
  const led = new Set(edges.filter((edge) => edge.from !== edge.to && ids.has(edge.from)).map((edge) => edge.to))
  const sorted = [...unreached].sort(compare)
  const heads = sorted.filter((id) => !led.has(id))
  const [a, b] = heads
  /** Where the line leads: the first of them no connection leads to, else the first of them all. */
  const node = a ?? sorted[0] ?? null
  const lead = `${unreached.length} nodes are not reached from the trigger`

  switch (heads.length) {
    case 0:
      return { node, text: `${lead}: the first is ${node}.` }
    case 1:
      return { node, text: `${lead}: no connection leads to ${a}.` }
    case 2:
      return { node, text: `${lead}: no connection leads to ${a} or ${b}.` }
    default:
      return { node, text: `${lead}: no connection leads to ${a}, ${b} or ${heads.length - 2} more of them.` }
  }
}

/** Decided once, on arrival; without a way to ask the width, the drawing. */
export function opensAsList(matchMedia: ((query: string) => { matches: boolean }) | undefined): boolean {
  return matchMedia?.(NARROW).matches ?? false
}

/** The node selected on arrival: the trigger (the first by id of several), else the first node by id. */
export function firstSelected(nodes: readonly GraphNode[]): string | null {
  const ids = (list: readonly GraphNode[]) => list.map((node) => node.id).sort(compare)

  return ids(nodes.filter((node) => node.trigger === true))[0] ?? ids(nodes)[0] ?? null
}

/** An option of the version picker. */
export function versionOption(version: { number: number; state: string; hash: string | null }): string {
  const hash = shortHash(version.hash)

  return `Version ${version.number}${hash === '' ? '' : ` (${hash})`}, ${stateWord(version.state).toLowerCase()}`
}

/**
 * The version the address names, or none: only a list that is ready and is the list of the address's flow names one.
 * While another flow's list loads, the one in hand is the flow left, so nothing of a version is read or saved from it.
 */
export function shownVersion<V extends { number: number }>(
  state: ResourceState,
  list: { flow: { slug: string }; versions: V[] } | null,
  slug: string,
  number: string,
): V | null {
  if (state !== 'ready' || list === null || list.flow.slug !== slug) {
    return null
  }

  return list.versions.find((version) => String(version.number) === number) ?? null
}

/** A string longer than this is read in a block of its own: an agent's instructions run to thousands of characters. */
const LONG = 200

export type SettingRow = { key: string; as: 'text' | 'long' | 'empty' | 'json'; text: string; value: unknown }

/** Each top-level setting of a node as stored: plain values as text, an empty string as two quotes, anything else as JSON. */
export function settingRows(config: Record<string, unknown>): SettingRow[] {
  return Object.entries(config).map(([key, value]): SettingRow => {
    if (value === '') {
      return { key, as: 'empty', text: '""', value }
    }

    if (typeof value === 'string') {
      return { key, as: value.length > LONG ? 'long' : 'text', text: value, value }
    }

    if (typeof value === 'number' || typeof value === 'boolean') {
      return { key, as: 'text', text: String(value), value }
    }

    return { key, as: 'json', text: '', value }
  })
}

const WAITING_TYPES = new Set(BUILT_IN_TYPES.filter((row) => row.waits === true).map((row) => row.type))

/** What the canvas says beside the graph's state while a node waits: such a node may not stand in a flow with a chat trigger. Null when none does. */
export function waitsHint(nodes: readonly { type: string }[]): string | null {
  return nodes.some((node) => WAITING_TYPES.has(node.type)) ? WAIT.chatHint : null
}
