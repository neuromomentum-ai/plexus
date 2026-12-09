import type { ClipSource } from './clipboard'
import type { Pasted } from './paste'
import { readersWords } from './panelWords'

const nodes = (ids: readonly string[]): string => `${ids.length} nodes`

/** What each kind of edit is called, as the history keeps it and Undo, Redo and the status line say it. */
export const label = {
  add: (id: string): string => `add node ${id}`,
  delete: (ids: readonly string[]): string => (ids.length === 1 ? `delete node ${ids[0]}` : `delete ${nodes(ids)}`),
  rename: (from: string, to: string): string => `rename ${from} to ${to}`,
  connect: (port: string, to: string): string => `connect ${port} to ${to}`,
  disconnect: (port: string): string => `disconnect ${port}`,
  settings: (id: string): string => `change the settings of ${id}`,
  move: (ids: readonly string[]): string => (ids.length === 1 ? `move ${ids[0]}` : `move ${nodes(ids)}`),
  tidy: 'tidy up',
  duplicate: (ids: readonly string[]): string => (ids.length === 1 ? `duplicate ${ids[0]}` : `duplicate ${nodes(ids)}`),
  paste: (ids: readonly string[]): string => (ids.length === 1 ? `paste ${ids[0]}` : `paste ${nodes(ids)}`),
  disconnectAll: (ids: readonly string[]): string => (ids.length === 1 ? `disconnect all of ${ids[0]}` : `disconnect all of ${nodes(ids)}`),
}

/** Said where Rename is asked of several chosen nodes (6.11). */
export const RENAME_ONE = 'Rename one node at a time.'

/** What Delete, Duplicate or Copy is called on the bar: the word, and with several chosen their number. */
export function barName(word: 'Delete' | 'Duplicate' | 'Copy', count: number): string {
  return count === 1 ? word : `${word} ${count} nodes`
}

const SPELLED = ['', '', 'two', 'three', 'four', 'five', 'six', 'seven', 'eight', 'nine', 'ten']

/** The hint of a drag of several: their number is a word from two to ten, and digits above (E4). */
export function spareWords(count: number): string {
  return `Drag any of the ${count >= 2 && count <= 10 ? SPELLED[count] : count} to move them together.`
}

/** Who reads the nodes of a deleted group, from outside it: up to three by id, and past three their number with the first three. */
function readersOfMany(readers: readonly string[]): string {
  const [a, b, c] = readers

  switch (readers.length) {
    case 0:
      return ''
    case 1:
      return `The node ${a} reads them.`
    case 2:
      return `The nodes ${a} and ${b} read them.`
    case 3:
      return `The nodes ${a}, ${b} and ${c} read them.`
    default:
      return `${readers.length} nodes read them: ${a}, ${b}, ${c} and ${readers.length - 3} more.`
  }
}

/**
 * The status line after a delete of several (6.11): their number and their connections, who reads them from outside the
 * group, and the key that brings them back; with none of those, that they are deleted and nothing is chosen.
 */
export function deletedManyWords(count: number, connections: number, readers: readonly string[], undoKey: string): string {
  if (connections === 0 && readers.length === 0) {
    return `Deleted ${count} nodes. Nothing chosen.`
  }

  const went = connections === 0 ? '' : connections === 1 ? ' and their connection' : ` and their ${connections} connections`

  return [`Deleted ${count} nodes${went}.`, readersOfMany(readers), `${undoKey} brings them back.`].filter((part) => part !== '').join(' ')
}

/** The status line after Disconnect all of several: how many connections went, or that the nodes had none. */
export function disconnectedManyWords(count: number, connections: number): string {
  return connections === 0 ? `The ${count} nodes have no connections.` : `Disconnected ${count} nodes: ${plural(connections, 'connection', 'connections')}.`
}

export interface KeyWords {
  /** As drawn on the buttons and in the tooltips. */
  undo: string
  redo: string
  delete: string
  duplicate: string
  rename: string
  copy: string
  paste: string
  /** As said to the browser and to assistive technology (`aria-keyshortcuts`). */
  said: { undo: string; redo: string; delete: string; duplicate: string; rename: string; copy: string; paste: string }
}

/** The keys of Undo, Redo, Delete, Duplicate, Rename, Copy and Paste, drawn and said, for a Mac or not. */
export function keyWords(mac: boolean): KeyWords {
  return mac
    ? {
        undo: '⌘Z',
        redo: '⇧⌘Z',
        delete: 'Delete',
        duplicate: '⌘D',
        rename: 'F2',
        copy: '⌘C',
        paste: '⌘V',
        said: { undo: 'Meta+Z', redo: 'Meta+Shift+Z', delete: 'Delete Backspace', duplicate: 'Meta+D', rename: 'F2', copy: 'Meta+C', paste: 'Meta+V' },
      }
    : {
        undo: 'Ctrl+Z',
        redo: 'Ctrl+Shift+Z',
        delete: 'Delete',
        duplicate: 'Ctrl+D',
        rename: 'F2',
        copy: 'Ctrl+C',
        paste: 'Ctrl+V',
        said: { undo: 'Control+Z', redo: 'Control+Shift+Z Control+Y', delete: 'Delete', duplicate: 'Control+D', rename: 'F2', copy: 'Control+C', paste: 'Control+V' },
      }
}

const plural = (count: number, one: string, many: string): string => `${count} ${count === 1 ? one : many}`

/**
 * The tooltip of Undo or Redo: what it does (`what`, the label of the edit it reaches, or that there is nothing) and how
 * far it reaches (`reach`, null with nothing to do). One who may only arrange counts moves; once the bound has dropped
 * an edit Undo says so.
 */
export function tipWords(way: 'undo' | 'redo', label: string | null, count: number, reader: 'edit' | 'arrange', dropped: boolean): { what: string; reach: string | null } {
  const name = way === 'undo' ? 'Undo' : 'Redo'

  if (label === null) {
    return { what: `Nothing to ${way}.`, reach: null }
  }

  const what = `${name}: ${label}`
  const counted = reader === 'arrange' ? plural(count, 'move', 'moves') : plural(count, 'edit', 'edits')

  if (way === 'redo') {
    return { what, reach: `${counted} can be redone.` }
  }

  if (dropped) {
    return { what, reach: `${counted} can be undone; older ones are not kept.` }
  }

  return { what, reach: reader === 'arrange' ? `${counted} can be undone.` : `${counted} can be undone, back to the last save.` }
}

/** The status line after an Undo or a Redo. */
export function doneWords(way: 'undo' | 'redo', label: string): string {
  return `${way === 'undo' ? 'Undone' : 'Redone'}: ${label}.`
}

/** The status line's words for the choice. */
export function choiceWords(ids: readonly string[]): string {
  if (ids.length === 0) {
    return 'Nothing chosen.'
  }

  return ids.length === 1 ? `${ids[0]} chosen` : `${nodes(ids)} chosen`
}

/**
 * The status line after a delete: with nothing that went with the node, that it is deleted and nothing is chosen;
 * otherwise its connections, who read it and the key that brings it back (`undoKey`, as drawn).
 */
export function deletedWords(id: string, connections: number, readers: readonly string[], undoKey: string): string {
  if (connections === 0 && readers.length === 0) {
    return `Deleted ${id}. Nothing chosen.`
  }

  const went = connections === 0 ? '' : connections === 1 ? ' and its connection' : ` and its ${connections} connections`
  const read = readersWords(readers)

  return [`Deleted ${id}${went}.`, read, `${undoKey} brings it back.`].filter((part) => part !== '').join(' ')
}

/** Said where an action on the chosen node finds none chosen: Delete's and Duplicate's tooltips, and F2. */
export const CHOOSE_FIRST = 'Choose a node first.'

/** The tooltip of Delete: the node it takes, or that one is to be chosen. */
export function deleteTip(id: string | null): string {
  return id === null ? CHOOSE_FIRST : `Delete ${id}`
}

/** The ids joined by commas and a final "and". */
function listed(ids: readonly string[]): string {
  return ids.length < 2 ? (ids[0] ?? '') : `${ids.slice(0, -1).join(', ')} and ${ids[ids.length - 1]}`
}

/** An id list as a sentence holds it: up to three listed, and past three the first three and the number of the rest. */
function bounded(ids: readonly string[]): string {
  return ids.length > 3 ? `${ids.slice(0, 3).join(', ')} and ${ids.length - 3} more` : listed(ids)
}

/**
 * The status line after a duplicate: a node and the id its copy has, or the number of nodes and their new ids (6.11); each
 * trigger left out is then said not to be copied.
 */
export function duplicatedWords(pairs: readonly (readonly [string, string])[], triggers: readonly string[] = []): string {
  const copied =
    pairs.length === 0 ? '' : pairs.length === 1 ? `Duplicated ${pairs[0]![0]} as ${pairs[0]![1]}.` : `Duplicated ${pairs.length} nodes as ${bounded(pairs.map(([, to]) => to))}.`

  return [copied, ...triggers.map(triggerWords)].filter((part) => part !== '').join(' ')
}

/** The tooltip of Copy: the node it takes, or that one is to be chosen. */
export function copyTip(id: string | null): string {
  return id === null ? CHOOSE_FIRST : `Copy ${id}`
}

/**
 * Where a clip comes from, as the words of a paste say it: null for the open version itself (`here.version` is its id),
 * the version's number for another version of the open flow, and the flow's name with it for another flow.
 */
export function sourceWords(source: ClipSource, here: { slug: string; version: number }): string | null {
  if (source.flow.slug === here.slug && source.version.id === here.version) {
    return null
  }

  return source.flow.slug === here.slug ? `version ${source.version.number}` : `${source.flow.name}, version ${source.version.number}`
}

/** The status line after a copy: the node, or their number, and the version they come from when it is not the open one (6.11). */
export function copiedWords(ids: readonly string[], source: ClipSource): string {
  return ids.length === 1 ? `${ids[0]} copied.` : `${nodes(ids)} copied from version ${source.version.number}.`
}

/** What Paste is called on the canvas's menu and in the bar's tooltip: the nodes it brings, up to three by id, and where they come from. */
export function pasteName(ids: readonly string[], from: string | null): string {
  const named = ids.length === 1 ? ids[0]! : `${nodes(ids)} ${bounded(ids)}`

  return `Paste ${named}${from === null ? '' : `, from ${from}`}`
}

/** What a stale reading says: a pasted node that still reads the id a copied node had before the paste renamed it. */
function staleWords(reads: Pasted['stale']): string[] {
  const said = reads.slice(0, 3).map(({ node, reads: was, now }) => `${node} still reads ${was}, not ${now}.`)
  const more = reads.length - 3

  return more <= 0 ? said : [...said, more === 1 ? '1 more reading still names a copied id.' : `${more} more readings still name the copied ids.`]
}

/**
 * The status line after a paste: the nodes pasted, where they come from (`from`, as `sourceWords` says it) and the ids
 * they were given where those are not the ones they had; then each reading that still names a renamed id, and each trigger
 * left out. With nothing pasted it is the triggers' sentences alone.
 */
export function pastedWords(made: Pick<Pasted, 'pairs' | 'triggers' | 'stale'>, from: string | null): string {
  const { pairs } = made
  const after = [...staleWords(made.stale), ...made.triggers.map((id) => `${id} was not pasted: a graph has one trigger.`)]

  if (pairs.length === 0) {
    return after.join(' ')
  }

  const renamed = pairs.filter(([was, now]) => was !== now)
  const source = from === null ? '' : ` from ${from}`
  // Every node renamed (one node too) says the new ids; some renamed say each as what; none renamed say no ids.
  const given =
    renamed.length === 0
      ? ''
      : renamed.length === pairs.length
        ? ` as ${bounded(renamed.map(([, now]) => now))}`
        : `, ${bounded(renamed.map(([was, now]) => `${was} as ${now}`))}`

  return [`Pasted ${pairs.length === 1 ? pairs[0]![0] : `${pairs.length} nodes`}${source}${given}.`, ...after].join(' ')
}

/** Said where Paste finds nothing copied (6.11). */
export const NOTHING_COPIED = 'Nothing is copied yet.'

/** Said where Paste finds nothing copied and the reader is shown how to copy (6.11). */
export function nothingCopiedKey(keys: KeyWords): string {
  return `Nothing is copied yet: copy nodes with ${keys.copy} or Copy first.`
}

/** The status line after Disconnect all: how many connections went, or that there were none. */
export function disconnectedWords(id: string, count: number): string {
  return count === 0 ? `${id} has no connections.` : `Disconnected ${id}: ${plural(count, 'connection', 'connections')}.`
}

/** What is said when a trigger is to be duplicated. */
export function triggerWords(id: string): string {
  return `${id} was not duplicated: a graph has one trigger.`
}

/** The tooltip of Duplicate: the node it copies, that one is to be chosen, or why a trigger is not. */
export function duplicateTip(id: string | null, trigger: boolean): string {
  if (id === null) {
    return CHOOSE_FIRST
  }

  return trigger ? triggerWords(id) : `Duplicate ${id}`
}

/** What a refused shortcut says, in the status line. */
export const REFUSED = {
  view: 'You may not edit this version.',
  unreadable: 'This version cannot be edited here: this application cannot run it.',
  reading: 'The node types are still being read: try again in a moment.',
  unread: 'The node types could not be read, so nothing can be edited here.',
}

/** What the pointer shows and the status line says while a port is dragged, and where a choice is made without dragging. */
export const CONNECTING = {
  hint: 'Drop on an input port to connect. Escape stops.',
  none: 'Nothing was connected.',
  choosing: 'Choosing here connects a port without dragging.',
}

/** What the line says at its end over a card that takes the connection. */
export function connectOver(port: string, to: string): string {
  return `Connect ${port} to ${to}`
}

/** What a card that takes no connection says, and why: a trigger takes no input, and a port does not lead to its own node. */
export function refusedTarget(drop: 'trigger' | 'own', id: string): string {
  const why = drop === 'trigger' ? 'is a trigger and takes no input' : "is this port's own node"

  return `${id} ${why}. Letting go here connects nothing.`
}

/** The status line after a port is connected; `was` is where it led before, or empty where it led nowhere. */
export function connectedWords(port: string, to: string, was: string): string {
  return `${port} now leads to ${to}${was === '' ? '' : `, not ${was}`}.`
}

/** What the line says at its end over the card the port already leads to. */
export function alreadyOver(port: string, to: string): string {
  return `${port} already leads to ${to}`
}

/** The status line after a port is let go on the card it already leads to: the line's words, as a sentence. */
export function alreadyWords(port: string, to: string): string {
  return `${alreadyOver(port, to)}.`
}

/** The panel's words with nothing chosen. */
export const EMPTY_PANEL = {
  heading: 'Nothing chosen',
  choose: 'Choose a node to see its id, its ports and its settings.',
  add: 'To add a node, drag it in from Add a node, or right-click the canvas where it should go.',
  edit: 'Undo and Redo reach every edit since the last save: adding, deleting, renaming, connecting, settings and moves. Saving starts the list again.',
  arrange: 'Undo and Redo reach the moves and tidying since this version was opened.',
}
