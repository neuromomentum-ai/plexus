/** What a menu offers, by who is reading, and how it is walked and placed: pure, so each rule is tested alone. */
import { barName, disconnectedManyWords, disconnectedWords, NOTHING_COPIED, triggerWords, type KeyWords } from './editWords'

export type Reader = 'edit' | 'arrange' | 'view'
export type NodeAction = 'open' | 'rename' | 'copy' | 'paste' | 'duplicate' | 'disconnect' | 'delete'
export type CanvasAction = 'paste' | 'fit' | 'tidy'
/** What a right-click, Shift+F10 or the Menu key asks of the page: a node's menu, or the canvas's at a point of the drawing. */
export type MenuRequest =
  | { kind: 'node'; id: string; at: { x: number; y: number } }
  | { kind: 'canvas'; at: { x: number; y: number }; point: { x: number; y: number } }
/** How a menu closed: Escape, Tab, a press outside it, or what it stands by moved (a wheel, PageUp, PageDown, a resize). */
export type CloseHow = 'escape' | 'tab' | 'outside' | 'moved'

export interface MenuItem<A extends string> {
  action: A
  words: string
  /** Drawn beside the item for the eye (E1); null for none. */
  key: string | null
  /** Its aria-keyshortcuts; null for none. */
  said: string | null
  /** Why it cannot act now (aria-disabled, its description); null when it can. */
  reason: string | null
  /** Drawn in the failing ink (Delete). */
  danger: boolean
  /** Items of another group stand after a separator. */
  group: number
}

const item = <A extends string>(action: A, words: string, group: number, over: Partial<MenuItem<A>> = {}): MenuItem<A> => ({
  action,
  words,
  key: null,
  said: null,
  reason: null,
  danger: false,
  group,
  ...over,
})

/**
 * The items of a menu opened on the chosen nodes (`ids`, `triggers` of them triggers, `connections` the connections they
 * have, counted once each). Everyone who may view copies (6.1). For one node: one who may only look or arrange is offered
 * Open settings, then Copy in a group of its own; one who may edit has Copy first in the group of Duplicate, then Paste
 * (6.5). For several: one who may edit is offered Copy, Paste, Duplicate, Disconnect all and Delete of the group (6.5; no
 * Open settings, no Rename), and one who may not is offered Copy of the group alone. Paste is only for one who may edit, and
 * with nothing `copied` it is inert and says so.
 */
export function nodeMenu(node: { ids: readonly string[]; triggers: number; connections: number }, reader: Reader, copied: boolean, keys: KeyWords): MenuItem<NodeAction>[] {
  const count = node.ids.length
  const copy = item<NodeAction>('copy', barName('Copy', count), 1, { key: keys.copy, said: keys.said.copy })
  const paste = item<NodeAction>('paste', 'Paste', 1, { key: keys.paste, said: keys.said.paste, reason: copied ? null : NOTHING_COPIED })

  if (count > 1) {
    return reader !== 'edit'
      ? [copy]
      : [
          copy,
          paste,
          item<NodeAction>('duplicate', barName('Duplicate', count), 1, { key: keys.duplicate, said: keys.said.duplicate, reason: node.triggers === count ? triggerWords(node.ids[0]!) : null }),
          item<NodeAction>('disconnect', `Disconnect all ${count} nodes`, 2, { reason: node.connections === 0 ? disconnectedManyWords(count, 0) : null }),
          item<NodeAction>('delete', barName('Delete', count), 2, { key: keys.delete, said: keys.said.delete, danger: true }),
        ]
  }

  const id = node.ids[0] ?? ''
  const open = item<NodeAction>('open', 'Open settings', 0)

  if (reader !== 'edit') {
    return [open, copy]
  }

  return [
    open,
    item<NodeAction>('rename', 'Rename', 0, { key: keys.rename, said: keys.said.rename }),
    copy,
    paste,
    item<NodeAction>('duplicate', 'Duplicate', 1, { key: keys.duplicate, said: keys.said.duplicate, reason: node.triggers > 0 ? triggerWords(id) : null }),
    item<NodeAction>('disconnect', 'Disconnect all', 2, { reason: node.connections === 0 ? disconnectedWords(id, 0) : null }),
    item<NodeAction>('delete', 'Delete', 2, { key: keys.delete, said: keys.said.delete, danger: true }),
  ]
}

/**
 * The items of the canvas's menu; its search for a node to add is the component's, for the editor only. For one who may edit,
 * `paste` puts Paste first, with its key: its `words` name what it would paste (`pasteName`), or are `Paste` with the
 * `reason` it cannot act when nothing is copied; null leaves it out. Then Fit to view, and Tidy up for who may arrange
 * (`mayArrange`).
 */
export function canvasMenu(reader: Reader, mayArrange: boolean, paste: { words: string; reason: string | null } | null, keys: KeyWords): MenuItem<CanvasAction>[] {
  const fit = item<CanvasAction>('fit', 'Fit to view', 0)
  const pasted = reader === 'edit' && paste !== null ? [item<CanvasAction>('paste', paste.words, 0, { key: keys.paste, said: keys.said.paste, reason: paste.reason })] : []

  return mayArrange ? [...pasted, fit, item<CanvasAction>('tidy', 'Tidy up', 0)] : [...pasted, fit]
}

/** The name a menu is given for assistive technology. */
export function menuName(of: { node: string } | { nodes: number } | 'canvas'): string {
  return of === 'canvas' ? 'Canvas' : 'node' in of ? `Node ${of.node}` : `${of.nodes} nodes`
}

/** Where the focus lands on opening: the first item that can act, else the first. */
export function firstActive(items: readonly MenuItem<string>[]): number {
  const found = items.findIndex((entry) => entry.reason === null)

  return found === -1 ? 0 : found
}

/** The item a key moves to, over every item (an inert one keeps its place), or null when the key is not the menu's to move by. */
export function menuStep(items: readonly MenuItem<string>[], at: number, key: string): number | null {
  const count = items.length

  if (count === 0) {
    return null
  }

  if (key === 'ArrowDown') {
    return (at + 1) % count
  }

  if (key === 'ArrowUp') {
    return (at - 1 + count) % count
  }

  if (key === 'Home') {
    return 0
  }

  if (key === 'End') {
    return count - 1
  }

  if ([...key].length !== 1 || key === ' ') {
    return null
  }

  const letter = key.toLowerCase()

  for (let step = 1; step <= count; step++) {
    const index = (at + step) % count

    if (items[index]?.words.toLowerCase().startsWith(letter)) {
      return index
    }
  }

  return null
}

const EDGE = 8

/** The menu's top-left: at the anchor, moved left and up so that it stands inside the view with 8 px on every side, in whole pixels. */
export function menuPlace(
  anchor: { x: number; y: number },
  size: { width: number; height: number },
  view: { width: number; height: number },
): { x: number; y: number } {
  const within = (at: number, extent: number, room: number): number => Math.round(Math.max(EDGE, Math.min(at, room - extent - EDGE)))

  return { x: within(anchor.x, size.width, view.width), y: within(anchor.y, size.height, view.height) }
}
