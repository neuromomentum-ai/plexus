/** The editor of a text with values: its document is the stored text, and each placeholder is drawn as one piece. */
import {
  Annotation,
  Compartment,
  EditorSelection,
  EditorState,
  StateEffect,
  StateField,
  type ChangeSet,
  type SelectionRange,
  type Text,
  type TransactionSpec,
} from '@codemirror/state'
import {
  Decoration,
  EditorView,
  MatchDecorator,
  ViewPlugin,
  WidgetType,
  keymap,
  type Command,
  type DecorationSet,
  type KeyBinding,
  type ViewUpdate,
} from '@codemirror/view'
import { PLACEHOLDER } from '../graph/reads'
import { drawable, piecesOf, placeholder, type Piece } from './path'

/** How a piece is drawn: its path in words, and its state as the server answers it (null where it says none). */
export interface PieceLook {
  words: string
  state: 'known' | 'unsaid' | 'gone' | null
}

export interface TextRange {
  from: number
  to: number
}

/** onChange, onPiece and onAsk for typed braces run inside the view's update listener: none may dispatch to it. */
export interface EditorOptions {
  parent: HTMLElement
  text: string
  labelledBy: string
  describedBy: string
  /** Asked for each piece as it is drawn, and again for every piece at refresh(). */
  look(path: string): PieceLook
  /** The document's text after a change the person made; never after setText(). */
  onChange(text: string): void
  /** Two braces were typed, a piece was pressed, or ask() was called: the range a chosen value takes the place of. */
  onAsk(range: TextRange): void
  onHistory(step: 'undo' | 'redo'): void
  /**
   * A piece put in or taken out. Outside put() it is told by the count of pieces before and after a change, so a piece
   * swapped for another in one change is neither.
   */
  onPiece(change: 'put' | 'taken'): void
}

/** An editor of a text with values. Its view is held as it is, never by a deep reactive ref. */
export interface ValueEditor {
  view: EditorView
  text(): string
  /** Sets the text from outside: no callback answers it. */
  setText(text: string): void
  /** Puts the path's placeholder at the range, else over the selection, with the caret after it. */
  put(path: string, range?: TextRange): void
  /** Gives the selection to onAsk, as the button that puts a value in does. */
  ask(): void
  /** Draws every piece again by its look. */
  refresh(): void
  /** Leaves the two braces before the caret as words: no later ask takes them in, and the next waits for a new pair. */
  keepWords(): void
  /** The ids of what describes the editor, as the lines under it come and go. */
  describe(describedBy: string): void
  focus(): void
  destroy(): void
}

/** A change set from outside the editor, which no callback answers. */
const outside = Annotation.define<boolean>()

/** A change that put a piece in, which put() itself tells. */
const putting = Annotation.define<boolean>()

/** Asks every piece's look again. */
const refreshed = StateEffect.define<null>()

/** Leaves the two braces at the range as words. */
const kept = StateEffect.define<TextRange>()

/** The two braces left as words, which no later ask takes in; dropped once a change goes between or over them. */
const keptBraces = StateField.define<TextRange | null>({
  create: () => null,
  update(value, tr) {
    for (const effect of tr.effects) {
      if (effect.is(kept)) {
        return effect.value
      }
    }

    if (value === null || !tr.docChanged) {
      return value
    }
    const moved = { from: tr.changes.mapPos(value.from, 1), to: tr.changes.mapPos(value.to, -1) }

    return moved.to - moved.from === 2 ? moved : null
  },
})

function typedBrace(changes: ChangeSet): boolean {
  let found = false
  changes.iterChanges((_fromA, _toA, _fromB, _toB, inserted) => {
    found ||= inserted.toString().includes('{')
  })

  return found
}

/** The drawable pieces of one line, at their offsets in the document. */
function piecesOfLine(doc: Text, pos: number): Piece[] {
  const line = doc.lineAt(pos)

  return piecesOf(line.text)
    .filter((piece) => drawable(piece, line.text))
    .map((piece) => ({ from: line.from + piece.from, to: line.from + piece.to, path: piece.path }))
}

/** Each placeholder of the document the editor draws as a piece, in order. */
export function pieceRanges(state: EditorState): Piece[] {
  const text = state.doc.toString()

  return piecesOf(text).filter((piece) => drawable(piece, text))
}

/** The one empty caret of the selection, or null where something is selected. */
function caret(state: EditorState): number | null {
  const { ranges } = state.selection

  return ranges.length === 1 && ranges[0]!.empty ? ranges[0]!.head : null
}

function deletion(piece: Piece | undefined, userEvent: string): TransactionSpec | null {
  if (piece === undefined) {
    return null
  }

  return { changes: { from: piece.from, to: piece.to }, selection: { anchor: piece.from }, scrollIntoView: true, userEvent }
}

/** Deletes what is selected, pieces and all: a browser deletes no selection that ends at a piece. Null for none. */
export function deleteSelection(state: EditorState): TransactionSpec | null {
  if (state.selection.ranges.every((range) => range.empty)) {
    return null
  }

  return { ...state.replaceSelection(''), scrollIntoView: true, userEvent: 'delete.selection' }
}

/** Deletes the whole piece the caret stands right after; null elsewhere, and the view deletes as it does. */
export function deleteBackward(state: EditorState): TransactionSpec | null {
  const head = caret(state)

  return head === null ? null : deletion(piecesOfLine(state.doc, head).find((piece) => piece.to === head), 'delete.backward')
}

/** Deletes the whole piece the caret stands right before; null elsewhere. */
export function deleteForward(state: EditorState): TransactionSpec | null {
  const head = caret(state)

  return head === null ? null : deletion(piecesOfLine(state.doc, head).find((piece) => piece.from === head), 'delete.forward')
}

/** The two braces just before the caret, typed and not yet a placeholder; none of them one left as words. */
export function opened(state: EditorState): TextRange | null {
  const head = caret(state)
  if (head === null || head < 2 || state.sliceDoc(head - 2, head) !== '{{') {
    return null
  }

  const from = head - 2
  const words = state.field(keptBraces, false) ?? null
  if ((words !== null && from < words.to && words.from < head) || piecesOfLine(state.doc, head).some((piece) => piece.from === from)) {
    return null
  }

  return { from, to: head }
}

/** What a screen reader is told of a piece. */
export function said(look: PieceLook): string {
  const state = { known: '', unsaid: ', its source does not say it', gone: ', gone', none: '' }[look.state ?? 'none']

  return `${look.words}, a value of the run${state}`
}

/** What a piece does when it is pressed or its button is. */
interface PieceActions {
  press(range: TextRange): void
  remove(range: TextRange): void
}

/** A placeholder drawn as one piece: its words, and a button that takes it out. */
class PieceWidget extends WidgetType {
  constructor(
    readonly path: string,
    readonly length: number,
    readonly look: PieceLook,
    readonly actions: PieceActions,
  ) {
    super()
  }

  eq(other: PieceWidget): boolean {
    return other.path === this.path && other.length === this.length && other.look.words === this.look.words && other.look.state === this.look.state
  }

  toDOM(view: EditorView): HTMLElement {
    const span = document.createElement('span')
    span.className = this.look.state === null ? 'cm-piece' : `cm-piece cm-piece-${this.look.state}`
    span.dataset.path = this.path

    const words = document.createElement('span')
    words.textContent = this.look.words
    span.append(words)

    const button = document.createElement('button')
    button.type = 'button'
    button.tabIndex = -1
    button.className = 'cm-piece-remove'
    button.setAttribute('aria-label', `Remove ${this.look.words}`)
    button.textContent = '×'
    span.append(button)

    const range = (): TextRange => {
      const from = view.posAtDOM(span)

      return { from, to: from + this.length }
    }

    span.addEventListener('mousedown', (event) => {
      event.preventDefault()
      if (event.target instanceof Node && button.contains(event.target)) {
        return
      }
      this.actions.press(range())
    })
    button.addEventListener('click', () => this.actions.remove(range()))

    return span
  }
}

/** The piece the selection stands beside or holds: the one it moved past where two stand side by side. */
function beside(doc: Text, selection: EditorSelection, forward: boolean): Piece | null {
  const { main } = selection
  const pieces = piecesOfLine(doc, main.head)

  if (!main.empty) {
    return pieces.find((piece) => piece.from === main.from && piece.to === main.to) ?? null
  }

  const before = pieces.find((piece) => piece.to === main.head) ?? null
  const after = pieces.find((piece) => piece.from === main.head) ?? null

  return forward ? (before ?? after) : (after ?? before)
}

/** Where the selection stands to a piece beside it: holding it, after it or before it. */
function sideOf(piece: Piece, selection: EditorSelection): 'held' | 'after' | 'before' {
  if (!selection.main.empty) {
    return 'held'
  }

  return piece.to === selection.main.head ? 'after' : 'before'
}

/** A key's command and, with Shift, the same move that grows the selection. */
function move(how: (view: EditorView, range: SelectionRange) => SelectionRange, collapse?: 'from' | 'to'): Pick<KeyBinding, 'run' | 'shift' | 'preventDefault'> {
  const moved = (view: EditorView, grow: boolean): boolean => {
    const ranges = view.state.selection.ranges.map((range) => {
      if (!grow && collapse !== undefined && !range.empty) {
        return EditorSelection.cursor(range[collapse])
      }
      const to = how(view, range)

      return grow ? EditorSelection.range(range.anchor, to.head, to.goalColumn, to.bidiLevel ?? undefined) : to
    })
    view.dispatch({ selection: EditorSelection.create(ranges, view.state.selection.mainIndex), scrollIntoView: true, userEvent: 'select' })

    return true
  }

  return { run: (view) => moved(view, false), shift: (view) => moved(view, true), preventDefault: true }
}

/**
 * The start or the end of the line of the text, wrapped or not: the line in sight is found by its coordinates, which a
 * piece beside the caret throws off.
 */
function boundary(view: EditorView, range: SelectionRange, forward: boolean): SelectionRange {
  return view.moveToLineBoundary(range, forward, false)
}

/** A line up or down; from the first line up, the start of the text, and from the last down, its end. */
function vertically(view: EditorView, range: SelectionRange, forward: boolean): SelectionRange {
  const moved = view.moveVertically(range, forward)

  return moved.head === range.head ? EditorSelection.cursor(forward ? view.state.doc.length : 0) : moved
}

/** A command of a transaction worked out from the state; false where there is none, and the view does as it does. */
function command(spec: (state: EditorState) => TransactionSpec | null): Command {
  return (view) => {
    const found = spec(view.state)
    if (found === null) {
      return false
    }
    view.dispatch(found)

    return true
  }
}

export function valueEditor(options: EditorOptions): ValueEditor {
  const described = new Compartment()
  const attributes = (describedBy: string) =>
    EditorView.contentAttributes.of({ role: 'textbox', 'aria-multiline': 'true', 'aria-labelledby': options.labelledBy, 'aria-describedby': describedBy })

  const actions: PieceActions = {
    press(range) {
      view.dispatch({ selection: { anchor: range.from, head: range.to }, userEvent: 'select.pointer' })
      view.focus()
      options.onAsk(range)
    },
    remove(range) {
      view.dispatch({ changes: range, selection: { anchor: range.from }, userEvent: 'delete.piece' })
      view.focus()
    },
  }

  const matcher = new MatchDecorator({
    regexp: new RegExp(PLACEHOLDER.source, 'g'),
    decorate(add, from, to, match) {
      const path = match[1]!
      if (!drawable({ from: 0, to: match[0].length, path }, match[0])) {
        return
      }
      add(from, to, Decoration.replace({ widget: new PieceWidget(path, to - from, options.look(path), actions) }))
    },
  })

  const pieces = ViewPlugin.fromClass(
    class {
      decorations: DecorationSet

      constructor(view: EditorView) {
        this.decorations = matcher.createDeco(view)
      }

      update(update: ViewUpdate): void {
        const asked = update.transactions.some((tr) => tr.effects.some((effect) => effect.is(refreshed)))
        this.decorations = asked ? matcher.createDeco(update.view) : matcher.updateDeco(update, this.decorations)
      }
    },
    {
      decorations: (plugin) => plugin.decorations,
      provide: (plugin) => EditorView.atomicRanges.of((view) => view.plugin(plugin)?.decorations ?? Decoration.none),
    },
  )

  const history = (step: 'undo' | 'redo'): Command => () => {
    options.onHistory(step)

    return true
  }

  const keys: KeyBinding[] = [
    { key: 'ArrowLeft', ...move((view, range) => view.moveByChar(range, false), 'from') },
    { key: 'ArrowRight', ...move((view, range) => view.moveByChar(range, true), 'to') },
    { key: 'Mod-ArrowLeft', mac: 'Alt-ArrowLeft', ...move((view, range) => view.moveByGroup(range, false)) },
    { key: 'Mod-ArrowRight', mac: 'Alt-ArrowRight', ...move((view, range) => view.moveByGroup(range, true)) },
    { key: 'ArrowUp', ...move((view, range) => vertically(view, range, false)) },
    { key: 'ArrowDown', ...move((view, range) => vertically(view, range, true)) },
    { key: 'Home', ...move((view, range) => boundary(view, range, false)) },
    { mac: 'Cmd-ArrowLeft', ...move((view, range) => boundary(view, range, false)) },
    { key: 'End', ...move((view, range) => boundary(view, range, true)) },
    { mac: 'Cmd-ArrowRight', ...move((view, range) => boundary(view, range, true)) },
    {
      key: 'Mod-a',
      run: (view) => {
        view.dispatch({ selection: { anchor: 0, head: view.state.doc.length }, userEvent: 'select' })

        return true
      },
    },
    {
      key: 'Enter',
      run: (view) => {
        view.dispatch(view.state.replaceSelection('\n'), { scrollIntoView: true, userEvent: 'input' })

        return true
      },
    },
    { key: 'Backspace', run: command((state) => deleteSelection(state) ?? deleteBackward(state)) },
    { key: 'Delete', run: command((state) => deleteSelection(state) ?? deleteForward(state)) },
    { key: 'Mod-z', run: history('undo'), shift: history('redo'), preventDefault: true },
    { key: 'Mod-y', run: history('redo'), preventDefault: true },
    {
      key: 'Escape',
      run: (view) => {
        if (opened(view.state) === null) {
          return false
        }
        editor.keepWords()

        return true
      },
    },
  ]

  /** The piece the caret comes to stand beside, said by the view's live region in the same transaction. */
  const announce = EditorState.transactionExtender.of((tr) => {
    if ((tr.selection === undefined && !tr.docChanged) || tr.annotation(outside)) {
      return null
    }
    const forward = tr.newSelection.main.head >= tr.changes.mapPos(tr.startState.selection.main.head)
    const now = beside(tr.newDoc, tr.newSelection, forward)
    if (now === null) {
      return null
    }
    const before = beside(tr.startState.doc, tr.startState.selection, forward)
    const stayed =
      before !== null &&
      tr.changes.mapPos(before.from, 1) === now.from &&
      tr.changes.mapPos(before.to, -1) === now.to &&
      sideOf(before, tr.startState.selection) === sideOf(now, tr.newSelection)
    if (stayed) {
      return null
    }

    return { effects: EditorView.announce.of(said(options.look(now.path))) }
  })

  const listener = EditorView.updateListener.of((update) => {
    if (!update.docChanged || update.transactions.some((tr) => tr.annotation(outside))) {
      return
    }
    options.onChange(update.state.doc.toString())

    if (!update.transactions.some((tr) => tr.annotation(putting))) {
      const was = pieceRanges(update.startState).length
      const is = pieceRanges(update.state).length
      if (is !== was) {
        options.onPiece(is > was ? 'put' : 'taken')
      }
    }

    if (update.transactions.some((tr) => tr.isUserEvent('input.type') && typedBrace(tr.changes))) {
      const braces = opened(update.state)
      if (braces !== null) {
        options.onAsk(braces)
      }
    }
  })

  const view = new EditorView({
    parent: options.parent,
    state: EditorState.create({
      doc: options.text,
      extensions: [
        EditorState.lineSeparator.of('\n'),
        EditorView.lineWrapping,
        EditorView.clipboardInputFilter.of((text) => text.replace(/\r\n?/g, '\n')),
        described.of(attributes(options.describedBy)),
        keptBraces,
        pieces,
        keymap.of(keys),
        EditorView.domEventHandlers({
          beforeinput(event) {
            const step = { historyUndo: 'undo', historyRedo: 'redo' }[event.inputType] as 'undo' | 'redo' | undefined
            if (step === undefined) {
              return false
            }
            options.onHistory(step)

            return true
          },
          copy: (_event, view) => view.state.selection.ranges.every((range) => range.empty),
          cut: (_event, view) => view.state.selection.ranges.every((range) => range.empty),
        }),
        announce,
        listener,
      ],
    }),
  })

  const editor: ValueEditor = {
    view,
    text: () => view.state.doc.toString(),
    setText(text) {
      if (text !== view.state.doc.toString()) {
        view.dispatch({ changes: { from: 0, to: view.state.doc.length, insert: text }, annotations: outside.of(true) })
      }
    },
    put(path, range) {
      const { from, to } = range ?? view.state.selection.main
      const insert = placeholder(path)
      view.dispatch({
        changes: { from, to, insert },
        selection: { anchor: from + insert.length },
        scrollIntoView: true,
        userEvent: 'input.piece',
        annotations: putting.of(true),
      })
      options.onPiece('put')
    },
    ask() {
      const { from, to } = view.state.selection.main
      options.onAsk({ from, to })
    },
    refresh() {
      view.dispatch({ effects: refreshed.of(null) })
    },
    keepWords() {
      const braces = opened(view.state)
      if (braces !== null) {
        view.dispatch({ effects: kept.of(braces) })
      }
    },
    describe(describedBy) {
      view.dispatch({ effects: described.reconfigure(attributes(describedBy)) })
    },
    focus: () => view.focus(),
    destroy: () => view.destroy(),
  }

  return editor
}
