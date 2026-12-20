import { describe, expect, it } from 'vitest'
import { keyCommand, keyTargetOf, type KeyEventLike } from './keys'

const press = (key: string, over: Partial<KeyEventLike> = {}): KeyEventLike => ({
  key,
  code: '',
  ctrlKey: false,
  metaKey: false,
  shiftKey: false,
  altKey: false,
  isComposing: false,
  defaultPrevented: false,
  ...over,
})

const here = { field: false, apart: false }
const all = { history: true, edit: true, waiting: false, selection: false }

describe('keyCommand', () => {
  it('deletes on Delete and Backspace', () => {
    // Fails without: the `'delete'` answer of commandOf().
    expect(keyCommand(press('Delete'), here, false, all)).toEqual({ run: 'delete' })
    expect(keyCommand(press('Backspace'), here, false, all)).toEqual({ run: 'delete' })
    expect(keyCommand(press('Backspace'), here, true, all)).toEqual({ run: 'delete' })
  })

  it('undoes on Ctrl+Z and redoes on Ctrl+Shift+Z and Ctrl+Y', () => {
    // Fails without: the `key === 'y'` branch (Ctrl+Y) of commandOf().
    expect(keyCommand(press('z', { ctrlKey: true }), here, false, all)).toEqual({ run: 'undo' })
    expect(keyCommand(press('Z', { ctrlKey: true }), here, false, all)).toEqual({ run: 'undo' })
    expect(keyCommand(press('Z', { ctrlKey: true, shiftKey: true }), here, false, all)).toEqual({ run: 'redo' })
    expect(keyCommand(press('z', { ctrlKey: true, shiftKey: true }), here, false, all)).toEqual({ run: 'redo' })
    expect(keyCommand(press('y', { ctrlKey: true }), here, false, all)).toEqual({ run: 'redo' })
    expect(keyCommand(press('Y', { ctrlKey: true }), here, false, all)).toEqual({ run: 'redo' })
  })

  it('on a layout whose letters are not Latin takes a letter key by its place', () => {
    // Fails without: the `event.code` answer of letterOf().
    expect(keyCommand(press('я', { code: 'KeyZ', ctrlKey: true }), here, false, all)).toEqual({ run: 'undo' })
    expect(keyCommand(press('Я', { code: 'KeyZ', ctrlKey: true, shiftKey: true }), here, false, all)).toEqual({ run: 'redo' })
    expect(keyCommand(press('н', { code: 'KeyY', ctrlKey: true }), here, false, all)).toEqual({ run: 'redo' })
    expect(keyCommand(press('в', { code: 'KeyD', ctrlKey: true }), here, false, all)).toEqual({ run: 'duplicate' })
    expect(keyCommand(press('с', { code: 'KeyC', ctrlKey: true }), here, false, all)).toEqual({ run: 'copy' })
    expect(keyCommand(press('ω', { code: 'KeyV', metaKey: true }), here, true, all)).toEqual({ run: 'paste' })
    // A Thai vowel sign is a mark, not a letter.
    expect(keyCommand(press('ั', { code: 'KeyY', ctrlKey: true }), here, false, all)).toEqual({ run: 'redo' })
  })

  it('on a Latin layout the letter decides, wherever its key is', () => {
    // Fails without: the test for the Latin script before the `event.code` answer of letterOf().
    // QWERTZ: the key in Z's place types y.
    expect(keyCommand(press('y', { code: 'KeyZ', ctrlKey: true }), here, false, all)).toEqual({ run: 'redo' })
    expect(keyCommand(press('z', { code: 'KeyY', ctrlKey: true }), here, false, all)).toEqual({ run: 'undo' })
    // Dvorak: the key in Z's place types a semicolon, which is no letter.
    expect(keyCommand(press(';', { code: 'KeyZ', ctrlKey: true }), here, false, all)).toBeNull()
    // A Latin letter that is none of a to z, in D's place.
    expect(keyCommand(press('å', { code: 'KeyD', ctrlKey: true }), here, false, all)).toBeNull()
  })

  it('with no code the letter decides', () => {
    // A pin: an event that names no key's place is read by its letter.
    expect(keyCommand(press('z', { ctrlKey: true }), here, false, all)).toEqual({ run: 'undo' })
    expect(keyCommand(press('я', { ctrlKey: true }), here, false, all)).toBeNull()
  })

  it('on a Mac takes Cmd+Z and Cmd+Shift+Z, and leaves Ctrl+Z, Ctrl+Y and Cmd+Y alone', () => {
    // Fails without: the Mac's `event.metaKey && !event.ctrlKey` of `modified`.
    expect(keyCommand(press('z', { metaKey: true }), here, true, all)).toEqual({ run: 'undo' })
    expect(keyCommand(press('Z', { metaKey: true, shiftKey: true }), here, true, all)).toEqual({ run: 'redo' })
    expect(keyCommand(press('z', { ctrlKey: true }), here, true, all)).toBeNull()
    expect(keyCommand(press('y', { ctrlKey: true }), here, true, all)).toBeNull()
    expect(keyCommand(press('y', { metaKey: true }), here, true, all)).toBeNull()
  })

  it('off a Mac leaves Cmd+Z alone', () => {
    // Fails without: the `&& !event.metaKey` of the other platforms' `modified`.
    expect(keyCommand(press('z', { metaKey: true }), here, false, all)).toBeNull()
    expect(keyCommand(press('z', { metaKey: true, ctrlKey: true }), here, false, all)).toBeNull()
    expect(keyCommand(press('z', { metaKey: true, ctrlKey: true }), here, true, all)).toBeNull()
  })

  it('leaves a field, a menu or a dialog its keys', () => {
    // Fails without: `target.field` or `target.apart` in the first condition of keyCommand().
    expect(keyCommand(press('Delete'), { field: true, apart: false }, false, all)).toBeNull()
    expect(keyCommand(press('Backspace'), { field: true, apart: false }, false, all)).toBeNull()
    expect(keyCommand(press('z', { ctrlKey: true }), { field: true, apart: false }, false, all)).toBeNull()
    expect(keyCommand(press('Delete'), { field: false, apart: true }, false, all)).toBeNull()
    expect(keyCommand(press('z', { ctrlKey: true }), { field: false, apart: true }, false, all)).toBeNull()
  })

  it('leaves a composition, a key already taken and Alt alone', () => {
    // Fails without: `event.isComposing`, `event.defaultPrevented` or `event.altKey` in the first condition of keyCommand().
    expect(keyCommand(press('Backspace', { isComposing: true }), here, false, all)).toBeNull()
    expect(keyCommand(press('Delete', { defaultPrevented: true }), here, false, all)).toBeNull()
    expect(keyCommand(press('z', { ctrlKey: true, defaultPrevented: true }), here, false, all)).toBeNull()
    expect(keyCommand(press('Delete', { altKey: true }), here, false, all)).toBeNull()
    expect(keyCommand(press('z', { ctrlKey: true, altKey: true }), here, false, all)).toBeNull()
  })

  it('leaves a key outside the table alone', () => {
    // Fails without: the modifiers of Delete in commandOf(), or the `!event.shiftKey` of Ctrl+Y.
    expect(keyCommand(press('Delete', { ctrlKey: true }), here, false, all)).toBeNull()
    expect(keyCommand(press('Delete', { shiftKey: true }), here, false, all)).toBeNull()
    expect(keyCommand(press('a'), here, false, all)).toBeNull()
    expect(keyCommand(press('a', { ctrlKey: true }), here, false, all)).toBeNull()
    expect(keyCommand(press('y', { ctrlKey: true, shiftKey: true }), here, false, all)).toBeNull()
  })

  it('refuses Delete and Undo that are not offered, and says nothing of Redo', () => {
    // Fails without: `offered.delete`'s refusal or the `refuse: 'undo'` answer of keyCommand().
    expect(keyCommand(press('Delete'), here, false, { history: true, edit: false, waiting: false, selection: false })).toEqual({ refuse: 'delete' })
    expect(keyCommand(press('Backspace'), here, false, { history: true, edit: false, waiting: false, selection: false })).toEqual({ refuse: 'delete' })
    expect(keyCommand(press('z', { ctrlKey: true }), here, false, { history: false, edit: true, waiting: false, selection: false })).toEqual({ refuse: 'undo' })
    expect(keyCommand(press('Z', { ctrlKey: true, shiftKey: true }), here, false, { history: false, edit: true, waiting: false, selection: false })).toBeNull()
    expect(keyCommand(press('y', { ctrlKey: true }), here, false, { history: false, edit: true, waiting: false, selection: false })).toBeNull()
  })

  it('still leaves a field alone when nothing is offered', () => {
    // Fails without: `target.field` in the first condition of keyCommand() (the refusal would be said in a field).
    expect(keyCommand(press('Delete'), { field: true, apart: false }, false, { history: false, edit: false, waiting: false, selection: false })).toBeNull()
  })

  it('renames on F2 when editing is offered, and refuses it when not', () => {
    // Fails without: the `'F2'` answer of commandOf() or the `'rename'` branch of keyCommand().
    expect(keyCommand(press('F2'), here, false, all)).toEqual({ run: 'rename' })
    expect(keyCommand(press('F2'), here, true, all)).toEqual({ run: 'rename' })
    expect(keyCommand(press('F2'), here, false, { history: true, edit: false, waiting: false, selection: false })).toEqual({ refuse: 'rename' })
  })

  it('leaves F2 with a modifier alone', () => {
    // Fails without: the modifier test of F2 in commandOf().
    expect(keyCommand(press('F2', { ctrlKey: true }), here, false, all)).toBeNull()
    expect(keyCommand(press('F2', { metaKey: true }), here, true, all)).toBeNull()
    expect(keyCommand(press('F2', { shiftKey: true }), here, false, all)).toBeNull()
  })

  it('duplicates on Ctrl+D, or Cmd+D on a Mac, when editing is offered', () => {
    // Fails without: the `key === 'd'` branch of commandOf().
    expect(keyCommand(press('d', { ctrlKey: true }), here, false, all)).toEqual({ run: 'duplicate' })
    expect(keyCommand(press('D', { ctrlKey: true }), here, false, all)).toEqual({ run: 'duplicate' })
    expect(keyCommand(press('d', { metaKey: true }), here, true, all)).toEqual({ run: 'duplicate' })
  })

  it('leaves Ctrl+D to the browser when editing is not offered, so its bookmark stays', () => {
    // Fails without: the `null` answer for a command not offered, in keyCommand().
    expect(keyCommand(press('d', { ctrlKey: true }), here, false, { history: true, edit: false, waiting: false, selection: false })).toBeNull()
    expect(keyCommand(press('d', { metaKey: true }), here, true, { history: true, edit: false, waiting: false, selection: false })).toBeNull()
  })

  it('refuses Ctrl+D while the node types are read, and leaves it to the browser of one who may not edit', () => {
    // Fails without: the `offered.waiting` answer of the duplicate branch of keyCommand().
    const waiting = { history: true, edit: false, waiting: true, selection: false }

    expect(keyCommand(press('d', { ctrlKey: true }), here, false, waiting)).toEqual({ refuse: 'duplicate' })
    expect(keyCommand(press('d', { ctrlKey: true }), here, false, { ...waiting, waiting: false })).toBeNull()
    expect(keyCommand(press('Delete'), here, false, waiting)).toEqual({ refuse: 'delete' })
  })

  it('leaves Ctrl+D on a Mac, Cmd+D off one and Ctrl+Shift+D alone', () => {
    // Fails without: the `modified` rule or the `!event.shiftKey` of D in commandOf().
    expect(keyCommand(press('d', { ctrlKey: true }), here, true, all)).toBeNull()
    expect(keyCommand(press('d', { metaKey: true }), here, false, all)).toBeNull()
    expect(keyCommand(press('D', { ctrlKey: true, shiftKey: true }), here, false, all)).toBeNull()
    expect(keyCommand(press('D', { metaKey: true, shiftKey: true }), here, true, all)).toBeNull()
    expect(keyCommand(press('d'), here, false, all)).toBeNull()
  })

  it('leaves F2 and Ctrl+D alone in a field, apart, composing, taken or with Alt', () => {
    // Fails without: any condition of the first `if` of keyCommand().
    const edit = { history: true, edit: true, waiting: false, selection: false }
    const keys = [press('F2'), press('d', { ctrlKey: true })]

    for (const key of keys) {
      expect(keyCommand(key, { field: true, apart: false }, false, edit)).toBeNull()
      expect(keyCommand(key, { field: false, apart: true }, false, edit)).toBeNull()
    }

    expect(keyCommand(press('F2', { isComposing: true }), here, false, edit)).toBeNull()
    expect(keyCommand(press('d', { ctrlKey: true, isComposing: true }), here, false, edit)).toBeNull()
    expect(keyCommand(press('F2', { defaultPrevented: true }), here, false, edit)).toBeNull()
    expect(keyCommand(press('d', { ctrlKey: true, defaultPrevented: true }), here, false, edit)).toBeNull()
    expect(keyCommand(press('F2', { altKey: true }), here, false, edit)).toBeNull()
    expect(keyCommand(press('d', { ctrlKey: true, altKey: true }), here, false, edit)).toBeNull()
  })

  it('says nothing of F2 in a field when nothing is offered', () => {
    // Fails without: `target.field` in the first condition of keyCommand() (a refusal would be said in a field).
    expect(keyCommand(press('F2'), { field: true, apart: false }, false, { history: false, edit: false, waiting: false, selection: false })).toBeNull()
  })
})

describe('keyCommand, Ctrl+C', () => {
  const editor = { history: true, edit: true, waiting: false, selection: false }
  const arranger = { history: true, edit: false, waiting: false, selection: false }
  const viewer = { history: false, edit: false, waiting: false, selection: false }

  it('copies for every reader, who may edit, arrange or only view', () => {
    // Fails without: the `key === 'c'` branch of commandOf().
    for (const offered of [editor, arranger, viewer]) {
      expect(keyCommand(press('c', { ctrlKey: true }), here, false, offered)).toEqual({ run: 'copy' })
      expect(keyCommand(press('C', { ctrlKey: true }), here, false, offered)).toEqual({ run: 'copy' })
    }
  })

  it('leaves Ctrl+C to the browser while text of the page is selected', () => {
    // Fails without: the `offered.selection` answer of keyCommand() for `copy`.
    for (const offered of [editor, arranger, viewer]) {
      expect(keyCommand(press('c', { ctrlKey: true }), here, false, { ...offered, selection: true })).toBeNull()
    }
  })

  it('leaves Ctrl+C to a field, a menu or a dialog', () => {
    // Fails without: `target.field` or `target.apart` in the first condition of keyCommand().
    expect(keyCommand(press('c', { ctrlKey: true }), { field: true, apart: false }, false, editor)).toBeNull()
    expect(keyCommand(press('c', { ctrlKey: true }), { field: false, apart: true }, false, viewer)).toBeNull()
  })

  it('leaves Ctrl+Shift+C, Alt, a composition and a key already taken alone', () => {
    // Fails without: the `!event.shiftKey` of C in commandOf().
    expect(keyCommand(press('C', { ctrlKey: true, shiftKey: true }), here, false, editor)).toBeNull()
    expect(keyCommand(press('C', { metaKey: true, shiftKey: true }), here, true, editor)).toBeNull()
    expect(keyCommand(press('c', { ctrlKey: true, altKey: true }), here, false, editor)).toBeNull()
    expect(keyCommand(press('c', { ctrlKey: true, isComposing: true }), here, false, editor)).toBeNull()
    expect(keyCommand(press('c', { ctrlKey: true, defaultPrevented: true }), here, false, editor)).toBeNull()
  })

  it('takes Cmd+C on a Mac and leaves Ctrl+C there alone, and leaves Cmd+C off a Mac', () => {
    // Fails without: the `modified` rule of commandOf() asked before C.
    expect(keyCommand(press('c', { metaKey: true }), here, true, viewer)).toEqual({ run: 'copy' })
    expect(keyCommand(press('c', { ctrlKey: true }), here, true, viewer)).toBeNull()
    expect(keyCommand(press('c', { metaKey: true }), here, false, viewer)).toBeNull()
    expect(keyCommand(press('c'), here, false, viewer)).toBeNull()
  })
})

describe('keyCommand, Ctrl+V', () => {
  const editor = { history: true, edit: true, waiting: false, selection: false }
  const arranger = { history: true, edit: false, waiting: false, selection: false }
  const viewer = { history: false, edit: false, waiting: false, selection: false }

  it('pastes for one who may edit, with text of the page selected or not', () => {
    // Fails without: the `key === 'v'` branch of commandOf().
    expect(keyCommand(press('v', { ctrlKey: true }), here, false, editor)).toEqual({ run: 'paste' })
    expect(keyCommand(press('V', { ctrlKey: true }), here, false, editor)).toEqual({ run: 'paste' })
    expect(keyCommand(press('v', { ctrlKey: true }), here, false, { ...editor, selection: true })).toEqual({ run: 'paste' })
  })

  it('refuses Ctrl+V for one who may only arrange or view, to say why (6.9)', () => {
    // Fails without: the `refuse: 'paste'` answer of keyCommand() for one who may not edit.
    expect(keyCommand(press('v', { ctrlKey: true }), here, false, arranger)).toEqual({ refuse: 'paste' })
    expect(keyCommand(press('v', { ctrlKey: true }), here, false, viewer)).toEqual({ refuse: 'paste' })
    expect(keyCommand(press('v', { metaKey: true }), here, true, viewer)).toEqual({ refuse: 'paste' })
  })

  it('leaves Ctrl+V to a field, a menu or a dialog, for every reader', () => {
    // Fails without: `target.field` or `target.apart` in the first condition of keyCommand().
    for (const offered of [editor, arranger, viewer]) {
      expect(keyCommand(press('v', { ctrlKey: true }), { field: true, apart: false }, false, offered)).toBeNull()
      expect(keyCommand(press('v', { ctrlKey: true }), { field: false, apart: true }, false, offered)).toBeNull()
    }
  })

  it('leaves Ctrl+Shift+V, Alt, a composition and a key already taken alone', () => {
    // Fails without: the `!event.shiftKey` of V in commandOf().
    expect(keyCommand(press('V', { ctrlKey: true, shiftKey: true }), here, false, editor)).toBeNull()
    expect(keyCommand(press('V', { metaKey: true, shiftKey: true }), here, true, editor)).toBeNull()
    expect(keyCommand(press('V', { ctrlKey: true, shiftKey: true }), here, false, viewer)).toBeNull()
    expect(keyCommand(press('v', { ctrlKey: true, altKey: true }), here, false, editor)).toBeNull()
    expect(keyCommand(press('v', { ctrlKey: true, isComposing: true }), here, false, editor)).toBeNull()
    expect(keyCommand(press('v', { ctrlKey: true, defaultPrevented: true }), here, false, editor)).toBeNull()
  })

  it('takes Cmd+V on a Mac and leaves Ctrl+V there alone, and leaves Cmd+V off a Mac and V alone', () => {
    // Fails without: the `modified` rule of commandOf() asked before V.
    expect(keyCommand(press('v', { metaKey: true }), here, true, editor)).toEqual({ run: 'paste' })
    expect(keyCommand(press('v', { ctrlKey: true }), here, true, editor)).toBeNull()
    expect(keyCommand(press('v', { metaKey: true }), here, false, editor)).toBeNull()
    expect(keyCommand(press('v'), here, false, editor)).toBeNull()
  })
})

describe('keyTargetOf', () => {
  const made = (html: string): Element => {
    const host = document.createElement('div')
    host.innerHTML = html

    return host.querySelector('#t') as Element
  }

  it('is a field for an input, a textarea and a select', () => {
    // Fails without: the `input, textarea, select` selector of keyTargetOf().
    expect(keyTargetOf(made('<input id="t">'))).toEqual({ field: true, apart: false })
    expect(keyTargetOf(made('<textarea id="t"></textarea>'))).toEqual({ field: true, apart: false })
    expect(keyTargetOf(made('<select id="t"></select>'))).toEqual({ field: true, apart: false })
  })

  it('is a field for editable content and what lies inside it', () => {
    // Fails without: the `contenteditable` tests of keyTargetOf().
    expect(keyTargetOf(made('<div id="t" contenteditable="true"></div>')).field).toBe(true)
    expect(keyTargetOf(made('<div contenteditable=""><b id="t"></b></div>')).field).toBe(true)
    expect(keyTargetOf(made('<div contenteditable="false"><b id="t"></b></div>')).field).toBe(false)
  })

  it("is a field on a piece's button, which is not editable itself but stands inside an editor", () => {
    // Fails without: keyTargetOf() looking for an editable ancestor past the piece's own `contenteditable="false"`.
    const piece = '<div contenteditable="true"><span contenteditable="false"><button id="t"></button></span></div>'

    expect(keyTargetOf(made(piece))).toEqual({ field: true, apart: false })
  })

  it('is apart inside a menu, a menubar, a dialog and an element with the role dialog', () => {
    // Fails without: any of the four selectors of `apart` in keyTargetOf().
    expect(keyTargetOf(made('<div role="menu"><button id="t"></button></div>')).apart).toBe(true)
    expect(keyTargetOf(made('<div role="menubar"><button id="t"></button></div>')).apart).toBe(true)
    expect(keyTargetOf(made('<dialog><button id="t"></button></dialog>')).apart).toBe(true)
    expect(keyTargetOf(made('<div role="dialog"><button id="t"></button></div>')).apart).toBe(true)
  })

  it('is neither on a button, a listbox or nothing', () => {
    // Fails without: the `instanceof Element` guard of keyTargetOf().
    expect(keyTargetOf(made('<button id="t"></button>'))).toEqual({ field: false, apart: false })
    expect(keyTargetOf(made('<div role="listbox" id="t"></div>'))).toEqual({ field: false, apart: false })
    expect(keyTargetOf(null)).toEqual({ field: false, apart: false })
    expect(keyTargetOf(window)).toEqual({ field: false, apart: false })
  })
})
