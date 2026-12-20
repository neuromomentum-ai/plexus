/** Which key acts on the canvas, and where it is left alone: pure, so each row of the table is tested alone. */

export type KeyCommand = 'undo' | 'redo' | 'delete' | 'rename' | 'duplicate' | 'copy' | 'paste'

/** What of a keyboard event the table reads. */
export interface KeyEventLike {
  key: string
  code: string
  ctrlKey: boolean
  metaKey: boolean
  shiftKey: boolean
  altKey: boolean
  isComposing: boolean
  defaultPrevented: boolean
}

/** Where a key was pressed: in a field, which keeps its own keys, or inside a menu or a dialog, which keeps them too. */
export function keyTargetOf(element: EventTarget | null): { field: boolean; apart: boolean } {
  if (!(element instanceof Element)) {
    return { field: false, apart: false }
  }

  // A piece in an editor is not editable itself, yet a key on it is the editor's: the editable element is looked for past it.
  const editable = element.closest('[contenteditable]:not([contenteditable="false"])')

  return {
    field: element.closest('input, textarea, select') !== null || editable !== null,
    apart: element.closest('[role="menu"], [role="menubar"], dialog, [role="dialog"]') !== null,
  }
}

/** What a key does on the canvas: a command to run, a command refused (to say why), or nothing (the key is left alone). */
export function keyCommand(
  event: KeyEventLike,
  target: { field: boolean; apart: boolean },
  mac: boolean,
  offered: { history: boolean; edit: boolean; waiting: boolean; selection: boolean },
): { run: KeyCommand } | { refuse: 'undo' | 'delete' | 'rename' | 'paste' | 'duplicate' } | null {
  if (target.field || target.apart || event.isComposing || event.defaultPrevented || event.altKey) {
    return null
  }

  const command = commandOf(event, mac)

  if (command === null) {
    return null
  }

  // Only one who may edit pastes; for any other Ctrl+V says why.
  if (command === 'delete' || command === 'rename' || command === 'paste') {
    return offered.edit ? { run: command } : { refuse: command }
  }

  // `waiting` is set for one who may edit while the node types are not there: still being read, or could not be read. That
  // one is refused, and Ctrl+D is taken from the browser; anyone else leaves it to the browser.
  if (command === 'duplicate') {
    return offered.edit ? { run: 'duplicate' } : offered.waiting ? { refuse: 'duplicate' } : null
  }

  // Everyone who may view copies; with text of the page selected, Ctrl+C is the browser's.
  if (command === 'copy') {
    return offered.selection ? null : { run: 'copy' }
  }

  if (offered.history) {
    return { run: command }
  }

  return command === 'undo' ? { refuse: 'undo' } : null
}

/** The letter a key stands for: what it types, but on a layout whose letters are not Latin the letter of its place on a Latin one. */
function letterOf(event: Pick<KeyEventLike, 'key' | 'code'>): string {
  if (/^[\p{L}\p{M}]$/u.test(event.key) && !/\p{Script=Latin}/u.test(event.key)) {
    const place = /^Key([A-Z])$/.exec(event.code)?.[1]

    if (place !== undefined) {
      return place.toLowerCase()
    }
  }

  return event.key.toLowerCase()
}

function commandOf(event: KeyEventLike, mac: boolean): KeyCommand | null {
  const key = letterOf(event)

  if (event.key === 'F2') {
    return event.ctrlKey || event.metaKey || event.shiftKey ? null : 'rename'
  }

  if (event.key === 'Delete' || event.key === 'Backspace') {
    return event.ctrlKey || event.metaKey || event.shiftKey ? null : 'delete'
  }

  const modified = mac ? event.metaKey && !event.ctrlKey : event.ctrlKey && !event.metaKey

  if (!modified) {
    return null
  }

  if (key === 'z') {
    return event.shiftKey ? 'redo' : 'undo'
  }

  if (key === 'd') {
    return event.shiftKey ? null : 'duplicate'
  }

  if (key === 'c') {
    return event.shiftKey ? null : 'copy'
  }

  if (key === 'v') {
    return event.shiftKey ? null : 'paste'
  }

  return key === 'y' && !mac && !event.shiftKey ? 'redo' : null
}
