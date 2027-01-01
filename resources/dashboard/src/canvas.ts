/** The canvas page's words and first choices, apart from the page so each is tested alone. */
import { endedWords } from './api'
import { heldBackWords, MODEL_WORDS, settingsOf, unnamed } from './components/fields/model'
import { drawsModelBlock, EMPTY_LIST, effortOf, FAILURE_LABEL, failureSaid, takesTemperature, valueAt, wordsOf } from './components/fields/values'
import { overruledWords, STILL_ACTIVE } from './evaluation'
import { EVALUATION_STATUS } from './evaluations/names'
import { count, pathWords, shortHash, stateWord } from './format'
import { lineJson } from './json'
import type { CheckState } from './graph/check'
import { BUILT_IN_TYPES } from './graph/builtIn'
import { drawable, NOT_SET, nodeIds } from './graph/shape'
import { UNREACHED_HERE } from './graph/words'
import type { ResourceState } from './resource'
import { WAIT } from './runs/waits'
import { heldSkillsLines } from './skills/words'
import type { DocumentsAgainst, Field, GraphEdge, GraphNode, HeldSkill, Registry } from './types'
import { documentsLines } from './versions/documents'
import { compare, emptyQuoted, isObject, isStrings, sentence } from './plain'
import { ofNode } from './components/fields/unsent'

/** Below this width the page opens as the list, which reads better than a drawing on a phone. */
export const NARROW = '(max-width: 767.98px)'

/** From this width (Tailwind's `lg`) the node's panel stands beside the graph and scrolls on its own. */
export const WIDE = '(min-width: 64rem)'

/**
 * Where the flow stands from the version's side: the active version's failed evaluation, the overrules a pass stands
 * on (a pass is never said without them), then this version's documents behind or unreadable and its skills whose
 * copy has changed in the library or is gone from it.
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
 * the reader has left the page.
 */
export function afterSave(saved: { created: boolean; sent: object | null; current: object | null; here: boolean }): 'go' | 'stay' | 'none' {
  if (!saved.created || !saved.here) {
    return 'none'
  }

  return saved.current === saved.sent ? 'go' : 'stay'
}

/**
 * What the note says after a save was answered, given what `afterSave()` chose: empty where a version was made and it
 * still says what was sent, so a note typed since is kept; and as it is for `none`, when no version was made.
 */
export function noteAfterSave(next: 'go' | 'stay' | 'none', sent: string, now: string): string {
  return next !== 'none' && now === sent ? '' : now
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
  /** A field of the chosen node holds what cannot be sent. */
  unsendable: boolean
  /** The texts kept that cannot be sent, of the chosen node and of the others. */
  unsent: ReadonlyMap<string, string>
  /** The graph's nodes, in its order. */
  nodes: readonly { id: string }[]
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

  const held = [...bar.unsent.keys()]
  const elsewhere = bar.nodes.find((node) => held.some((key) => ofNode(key, node.id)))

  if (elsewhere !== undefined) {
    return `A field of "${elsewhere.id}" holds what cannot be sent: mend it to save.`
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

/**
 * Whether the canvas reads the registry: for a version this application can run, by one who may edit and by one who
 * may only view, whose panel then draws pieces and what a run is given; never by one who may arrange and not edit.
 */
export function readsRegistry(version: { can: { edit: boolean; change: boolean }; readable: boolean } | null): boolean {
  return version !== null && version.readable && (version.can.edit || !version.can.change)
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

export function anyInvalid(held: ReadonlyMap<string, ReadonlySet<string>>): boolean {
  return held.size > 0
}

/** The bottom line: the graph as drawn, counted; whether it is valid is known only when this application can read it. */
export function graphSentence(readable: boolean, graph: { nodes: GraphNode[]; edges: GraphEdge[] }): string {
  const drawn = drawable(graph)
  const counts = `${count(drawn.nodes.length, 'node')}, ${count(drawn.edges.length, 'connection')}`

  if (!readable) {
    return `Shown as stored: ${counts}.`
  }

  const callers = drawn.nodes.filter((node) => node.calls_model === true).length
  const calls = callers === 0 ? 'no node calls a model' : callers === 1 ? '1 node calls a model' : `${count(callers, 'node')} call a model`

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
      return endedWords('go on editing')
    case 'refused':
      return 'You may not check a graph.'
    case 'failed':
      return line.sentence ?? 'The graph could not be checked.'
    default:
      return line.problemCount > 0
        ? count(line.problemCount, 'problem')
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
  /** What the check says of the node, without its id; null for the graph's own and for the line of several nodes. */
  sentence: string | null
}

/** More nodes than this that are not reached are said in one line: cutting one connection leaves every node after it unreached. */
const UNREACHED_APART = 3

/**
 * Each problem the check named, a line each: the nodes' in the order of the graph's nodes, then the graph's own. When
 * more than three nodes are not reached from the trigger they are one line, the first, which leads to the node to mend.
 */
export function checkProblems(graph: { nodes: readonly GraphNode[]; edges: readonly GraphEdge[] }, byNode: ReadonlyMap<string, string[]>, own: readonly string[]): CheckProblem[] {
  const unreached = graph.nodes.filter((node) => (byNode.get(node.id) ?? []).includes(UNREACHED_HERE)).map((node) => node.id)
  const together = unreached.length > UNREACHED_APART
  const about = graph.nodes.flatMap((node) =>
    (byNode.get(node.id) ?? [])
      .filter((text) => !(together && text === UNREACHED_HERE))
      .map((text) => ({ node: node.id, text: `${node.id}: ${text}`, sentence: text })),
  )

  const first = together ? [{ ...unreachedLine(unreached, nodeIds(graph.nodes), graph.edges), sentence: null }] : []

  return [...first, ...about, ...own.map((text) => ({ node: null, text, sentence: null }))]
}

/**
 * The one line for the nodes that are not reached: their number, and those of them no connection leads to (one from a
 * node to itself, or from a node the graph lacks, aside), which is where a connection was cut or never made; up to two by id, then their number. When a
 * connection leads to each (they go round), the first by id.
 */
function unreachedLine(
  unreached: readonly string[],
  ids: ReadonlySet<string>,
  edges: readonly GraphEdge[],
): Omit<CheckProblem, 'sentence'> {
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

/**
 * A word of a group or of an item of rows: a field's label, or a key no field names (`named` false), and its value in
 * words, or as stored where it has none.
 */
export type SettingWord = { label: string; named: boolean; as: 'text' | 'json'; text: string; value: unknown }

/** An item of rows, or a group: its words, or null where it is no object and is shown as stored. */
export type SettingItem = { words: SettingWord[] | null; value: unknown }

export type SettingRow = {
  key: string
  as: 'text' | 'long' | 'empty' | 'json' | 'lines' | 'words' | 'answer'
  text: string
  value: unknown
  /** Only as `lines`: a list's texts. */
  lines?: string[]
  /** Only as `words`: the group, or each item of rows. */
  items?: SettingItem[]
  /** A sentence said under the value: why a stored temperature is not sent, with no model chosen or beside a thinking that is on. */
  note?: string
  /** The key is a label in words, set in their face and not in that of a setting's key. */
  named?: true
}

/** A value in words: not set for none, an empty list said so; as stored where it has no words. */
function wordOf(label: string, named: boolean, value: unknown): SettingWord {
  const text = value === undefined ? NOT_SET : Array.isArray(value) && value.length === 0 ? EMPTY_LIST : wordsOf(value)

  return text === null ? { label, named, as: 'json', text: '', value } : { label, named, as: 'text', text, value }
}

/** An object's words: every field of it in the fields' order, then each key no field names. Null for what is no object. */
function itemOf(fields: readonly Field[], value: unknown): SettingItem {
  if (!isObject(value)) {
    return { words: null, value }
  }

  const named = fields.map((field) => wordOf(field.label, true, value[field.key]))
  const others = Object.keys(value)
    .filter((key) => !fields.some((field) => field.key === key))
    .map((key) => wordOf(key, false, value[key]))

  return { words: [...named, ...others], value }
}

/** A setting a field of the form draws in lines or words: a list of texts, the ticked fields of a flow, a group that is an object, rows that are a list. */
function drawnRow(key: string, value: unknown, field: Field | undefined): SettingRow | null {
  if ((field?.kind === 'list' || field?.kind === 'returns') && isStrings(value)) {
    return { key, as: 'lines', text: '', value, lines: value }
  }

  if (field?.kind === 'schema') {
    return { key, as: 'answer', text: '', value }
  }

  const fields = field?.fields ?? []

  if (field?.kind === 'group' && isObject(value)) {
    return { key, as: 'words', text: '', value, items: [itemOf(fields, value)] }
  }

  if (field?.kind === 'rows' && Array.isArray(value)) {
    return { key, as: 'words', text: '', value, items: value.map((item) => itemOf(fields, item)) }
  }

  return null
}

/**
 * A model's options in words, where the form chooses its model among the models and names no `options` of its own: the
 * effort and each setting named for the model that is stored, by their labels, then each other key by its path.
 */
function modelRow(config: Record<string, unknown>, fields: readonly Field[], models: ModelsRead): SettingRow | null {
  const options = config.options

  if (!isObject(options) || !drawsModelBlock(fields)) {
    return null
  }

  const effort = effortOf(config, models?.model_efforts ?? [])
  const named = [...(effort === null ? [] : [{ label: 'Effort', path: effort.path }]), ...settingsOf(config.model, models).map((setting) => ({ label: setting.label, path: setting.path }))]
  const stored = named.filter((one) => valueAt(options, one.path) !== undefined).map((one) => wordOf(one.label, true, valueAt(options, one.path)))
  const others = unnamed(options, named.map((one) => one.path)).map((entry) => wordOf(pathWords(entry.path), false, entry.value))

  return { key: 'options', as: 'words', text: '', value: options, items: [{ words: [...stored, ...others], value: options }] }
}

/**
 * The sentence under a stored temperature: on a type that takes one with no model chosen, that it is not sent; beside a
 * thinking that holds it back on a model the registry lists, the thinking's; null for any other.
 */
function temperatureNote(config: Record<string, unknown>, fields: readonly Field[], models: ModelsRead, type: string): string | null {
  if (takesTemperature(type, fields) && sentence(config.model) === null) {
    return MODEL_WORDS.noModel
  }

  return drawsModelBlock(fields) ? (heldBackWords(config.temperature, config.model, models?.model_details ?? [], valueAt(config, ['options', 'thinking'])) ?? null) : null
}

/** What the registry says of the models that a stored model's options are read by. */
type ModelsRead = Pick<Registry, 'model_efforts' | 'model_settings' | 'model_details'> | null

/**
 * Each top-level setting of a node as stored: plain values as text, an empty string as two quotes, a list, a group and
 * rows the form names in lines and words, a structured answer in its fields' words, a model's options in the words of
 * its block, anything else as JSON. The settings of a failed step that `failure` draws stand last, as one group.
 */
export function settingRows(config: Record<string, unknown>, fields: readonly Field[], models: ModelsRead = null, type = '', failure: readonly Field[] = []): SettingRow[] {
  const grouped = new Set(failure.map((field) => field.key))
  const rows = Object.entries(config).filter(([key]) => !grouped.has(key)).map(([key, value]): SettingRow => {
    const drawn = (key === 'options' ? modelRow(config, fields, models) : null) ?? drawnRow(key, value, fields.find((field) => field.key === key))

    if (drawn !== null) {
      return drawn
    }

    const row = storedRow(key, value)
    const note = key === 'temperature' ? temperatureNote(config, fields, models, type) : null

    return note === null ? row : { ...row, note }
  })
  const group = failureRow(config, failure)

  return group === null ? rows : [...rows, group]
}

/** The stored settings of a failed step as a group under its label, each in the words of its choice; null with none. */
function failureRow(config: Record<string, unknown>, failure: readonly Field[]): SettingRow | null {
  const words = failure
    .filter((field) => config[field.key] !== undefined)
    .map((field) => wordOf(field.label, true, failureSaid(field, config)))

  return words.length === 0 ? null : { key: FAILURE_LABEL, named: true, as: 'words', text: '', value: config, items: [{ words, value: config }] }
}

/** A setting no field draws in lines or words, as stored: an empty string as two quotes, a short value as text, else JSON. */
function storedRow(key: string, value: unknown): SettingRow {
  if (value === '') {
    return { key, as: 'empty', text: emptyQuoted(value), value }
  }

  if (typeof value === 'string') {
    return { key, as: value.length > LONG ? 'long' : 'text', text: value, value }
  }

  if (typeof value === 'number' || typeof value === 'boolean') {
    return { key, as: 'text', text: String(value), value }
  }

  return { key, as: 'json', text: '', value }
}

/** The keys of a node's config the model's block draws. */
const MODEL_BLOCK_KEYS = ['model', 'provider', 'max_tokens', 'timeout', 'temperature', 'options']

/** A line of a stored panel's model card: a key and its value, JSON on one line where it is no text. */
export type CardLine = { key: string; text: string; json: boolean; note?: string }

/**
 * The model's keys among a node's settings as stored, a line each in their order, the options by their labels or their
 * paths. Null where the form draws no model's block, or the config holds none of its keys.
 */
export function modelCard(rows: readonly SettingRow[], fields: readonly Field[]): CardLine[] | null {
  if (!drawsModelBlock(fields)) {
    return null
  }

  const lines = rows
    .filter((row) => MODEL_BLOCK_KEYS.includes(row.key))
    .flatMap((row): CardLine[] => {
      const words = row.as === 'words' ? (row.items?.[0]?.words ?? []) : []
      if (row.as === 'words' && words.length === 0) {
        return [{ key: row.key, text: lineJson(row.value), json: true }]
      }
      if (row.as === 'words') {
        return words.map((word) => ({
          key: word.named ? word.label : `${row.key} › ${word.label}`,
          text: word.as === 'text' ? word.text : lineJson(word.value),
          json: word.as !== 'text',
        }))
      }

      const line: CardLine = { key: row.key, text: row.as === 'json' ? lineJson(row.value) : row.text, json: row.as === 'json' || row.as === 'empty' }

      return [row.note === undefined ? line : { ...line, note: row.note }]
    })

  return lines.length === 0 ? null : lines
}

/** Whether a setting is drawn in the model's card in the place of its own row. */
export const inModelCard = (key: string): boolean => MODEL_BLOCK_KEYS.includes(key)

const WAITING_TYPES = new Set(BUILT_IN_TYPES.filter((row) => row.waits === true).map((row) => row.type))

/** What the canvas says beside the graph's state while a node waits: such a node may not stand in a flow with a chat trigger. Null when none does. */
export function waitsHint(nodes: readonly { type: string }[]): string | null {
  return nodes.some((node) => WAITING_TYPES.has(node.type)) ? WAIT.chatHint : null
}

/**
 * A holder of what belongs to the open node's panel and outlives a redraw of its form: the same object while that node
 * stays open, a new one once the panel closes (null) or another node is opened.
 */
export function panelHolder<T>(make: () => T): (open: string | null) => T {
  let held: { open: string | null; value: T } | null = null

  return (open) => {
    if (held === null || held.open !== open) {
      held = { open, value: make() }
    }

    return held.value
  }
}
