import { EditorSelection, EditorState } from '@codemirror/state'
import { afterEach, beforeAll, describe, expect, it, vi } from 'vitest'
import { deleteBackward, deleteForward, opened, pieceRanges, valueEditor, type EditorOptions, type PieceLook, type ValueEditor } from './editor'
import { stubLayout } from './fixture'
import { piecesOf } from './path'

const at = (doc: string, anchor: number, head = anchor): EditorState => EditorState.create({ doc, selection: EditorSelection.single(anchor, head) })

/** The text after the spec is applied to the state, or null where there is none. */
const after = (state: EditorState, spec: ReturnType<typeof deleteBackward>): string | null => (spec === null ? null : state.update(spec).state.doc.toString())

describe('pieceRanges', () => {
  // Fails without: pieceRanges() taking each placeholder of the document, and no braces that are none.
  it('is each placeholder of the document, with its offsets and path', () => {
    expect(pieceRanges(at('Sort {{ nodes.sort.text }} and {{input.text}}, {{ not one }}.', 0))).toEqual([
      { from: 5, to: 26, path: 'nodes.sort.text' },
      { from: 31, to: 45, path: 'input.text' },
    ])
  })

  // Fails without: drawable(), which leaves a placeholder broken across lines as words.
  it('leaves out a placeholder broken across lines, which the engine still reads', () => {
    const text = 'Hello {{\n input.text }}'

    expect(piecesOf(text)).toHaveLength(1)
    expect(pieceRanges(at(text, 0))).toEqual([])
  })
})

describe('deleteBackward', () => {
  // Fails without: deleteBackward() taking the whole piece that ends at the caret.
  it('takes the whole piece the caret stands right after', () => {
    expect(after(at('A {{ a.b }} B', 11), deleteBackward(at('A {{ a.b }} B', 11)))).toBe('A  B')
  })

  // Fails without: deleteBackward() answering null where no piece ends at an empty caret.
  it('is null inside words, and with a selection', () => {
    expect(deleteBackward(at('A {{ a.b }} B', 13))).toBeNull()
    expect(deleteBackward(at('A {{ a.b }} B', 2, 11))).toBeNull()
  })
})

describe('deleteForward', () => {
  // Fails without: deleteForward() taking the whole piece that starts at the caret.
  it('takes the whole piece the caret stands right before, and is null inside words', () => {
    expect(after(at('A {{ a.b }} B', 2), deleteForward(at('A {{ a.b }} B', 2)))).toBe('A  B')
    expect(deleteForward(at('A {{ a.b }} B', 0))).toBeNull()
  })

  // Fails without: each function looking on its own side of the caret.
  it('takes its own piece of two side by side, the caret between them', () => {
    const state = at('{{ a }}{{ b }}', 7)

    expect(after(state, deleteBackward(state))).toBe('{{ b }}')
    expect(after(state, deleteForward(state))).toBe('{{ a }}')
  })
})

describe('opened', () => {
  // Fails without: opened() finding the two braces just typed before the caret, and no whole placeholder.
  it('is the two braces before the caret that are not yet a placeholder', () => {
    expect(opened(at('Hello {{', 8))).toEqual({ from: 6, to: 8 })
    expect(opened(at('Hello {', 7))).toBeNull()
    expect(opened(at('Hello {{ a.b }}', 15))).toBeNull()
    expect(opened(at('Hello {{ a.b }}', 8))).toBeNull()
  })
})

describe('valueEditor', () => {
  let root: HTMLElement
  let editor: ValueEditor

  beforeAll(() => {
    stubLayout()
  })

  afterEach(() => {
    editor.destroy()
    root.remove()
  })

  const looks: Record<string, PieceLook> = {
    'nodes.sort.text': { words: 'sort › text', state: 'known' },
    'input.text': { words: 'input › text', state: 'unsaid' },
  }

  const open = (text: string, over: Partial<EditorOptions> = {}) => {
    root = document.createElement('div')
    document.body.append(root)
    const calls = {
      onChange: vi.fn(),
      onAsk: vi.fn(),
      onHistory: vi.fn(),
      onPiece: vi.fn(),
    }
    editor = valueEditor({
      parent: root,
      text,
      labelledBy: 'prompt-label',
      describedBy: 'prompt-help',
      look: (path) => looks[path] ?? { words: path, state: null },
      ...calls,
      ...over,
    })

    return calls
  }

  const piece = (path: string): HTMLElement => root.querySelector<HTMLElement>(`[data-path="${path}"]`)!

  const key = (init: KeyboardEventInit): boolean =>
    editor.view.contentDOM.dispatchEvent(new KeyboardEvent('keydown', { bubbles: true, cancelable: true, ...init }))

  // Fails without: put() writing the placeholder at the selection and telling the change and the piece once each.
  it('puts a piece in at the selection, its caret after it', () => {
    const calls = open('')

    editor.put('nodes.sort.text')

    expect(editor.text()).toBe('{{ nodes.sort.text }}')
    expect(editor.view.state.selection.main.head).toBe(21)
    expect(calls.onChange).toHaveBeenCalledTimes(1)
    expect(calls.onChange).toHaveBeenCalledWith('{{ nodes.sort.text }}')
    expect(calls.onPiece).toHaveBeenCalledTimes(1)
    expect(calls.onPiece).toHaveBeenCalledWith('put')
  })

  // Fails without: put() taking the range it is given in place of the selection.
  it('puts a piece in at the range it is given', () => {
    open('Hello {{ there')

    editor.put('input.text', { from: 6, to: 8 })

    expect(editor.text()).toBe('Hello {{ input.text }} there')
  })

  // Fails without: setText() marking its change as from outside, which no callback answers.
  it('sets the text from outside with no callback', () => {
    const calls = open('Hello')

    editor.setText('Sort {{ nodes.sort.text }}')

    expect(editor.text()).toBe('Sort {{ nodes.sort.text }}')
    expect(calls.onChange).not.toHaveBeenCalled()
    expect(calls.onPiece).not.toHaveBeenCalled()
  })

  // Fails without: describe(), which sets the ids the editor is described by as the lines under it come and go.
  it('is described by the ids it is given, and again by those describe() gives', () => {
    open('Hello')
    expect(editor.view.contentDOM.getAttribute('aria-describedby')).toBe('prompt-help')

    editor.describe('prompt-help prompt-changed')

    expect(editor.view.contentDOM.getAttribute('aria-describedby')).toBe('prompt-help prompt-changed')
  })

  // Fails without: the line separator "\n", with which the document keeps a "\r" byte for byte.
  it('keeps the stored text byte for byte', () => {
    open('One\r\nTwo\rThree\n')

    expect(editor.text()).toBe('One\r\nTwo\rThree\n')
  })

  // Fails without: the piece's widget, drawn with look()'s words, its path and a class for its state.
  it('draws each piece by its look, and braces that are no placeholder as words', () => {
    open('Sort {{ nodes.sort.text }} by {{ input.text }}, { "a": 1 } and {{ not one }}.')

    expect(piece('nodes.sort.text').textContent).toContain('sort › text')
    expect(piece('nodes.sort.text').classList.contains('cm-piece-known')).toBe(true)
    expect(piece('input.text').classList.contains('cm-piece-unsaid')).toBe(true)
    expect(root.querySelectorAll('[data-path]')).toHaveLength(2)
    expect(editor.view.contentDOM.textContent).toContain('{ "a": 1 } and {{ not one }}.')
  })

  // Fails without: drawable() asked before a piece is drawn: a "\r" inside braces keeps the placeholder as words.
  it('draws no piece of a placeholder that holds a line break', () => {
    open('{{\r input.text }}')

    expect(root.querySelector('[data-path]')).toBeNull()
  })

  // Fails without: refresh(), which asks look() again and draws the piece anew.
  it('draws a piece again by its new look at refresh()', () => {
    let state: PieceLook['state'] = 'known'
    open('{{ nodes.sort.text }}', { look: (path) => ({ words: path, state }) })

    state = 'gone'
    editor.refresh()

    expect(piece('nodes.sort.text').classList.contains('cm-piece-gone')).toBe(true)
  })

  // Fails without: the remove button in the piece, out of the Tab order, which takes the piece out.
  it('takes a piece out by its own button', () => {
    const calls = open('A {{ nodes.sort.text }} B')
    const button = piece('nodes.sort.text').querySelector('button')!

    expect(button.getAttribute('aria-label')).toBe('Remove sort › text')
    expect(button.tabIndex).toBe(-1)
    button.click()

    expect(editor.text()).toBe('A  B')
    expect(calls.onPiece).toHaveBeenCalledWith('taken')
    expect(calls.onChange).toHaveBeenCalledWith('A  B')
  })

  // Fails without: the piece's mousedown, which selects the piece and asks for the value in its place.
  it('selects a pressed piece and asks for a value in its place', () => {
    const calls = open('A {{ nodes.sort.text }} B')

    piece('nodes.sort.text').dispatchEvent(new MouseEvent('mousedown', { bubbles: true, cancelable: true }))

    expect(calls.onAsk).toHaveBeenCalledWith({ from: 2, to: 23 })
    expect(editor.view.state.selection.main).toMatchObject({ from: 2, to: 23 })
  })

  // Fails without: the ask on two typed braces, and Escape keeping them as words.
  it('asks when "{{" is typed, and not again after Escape while words are typed', () => {
    const calls = open('Hello ')
    editor.view.dispatch({ selection: { anchor: 6 } })
    const type = (text: string) => {
      const head = editor.view.state.selection.main.head
      editor.view.dispatch({ changes: { from: head, insert: text }, selection: { anchor: head + text.length }, userEvent: 'input.type' })
    }

    type('{')
    expect(calls.onAsk).not.toHaveBeenCalled()
    type('{')
    expect(calls.onAsk).toHaveBeenCalledWith({ from: 6, to: 8 })

    expect(key({ key: 'Escape' })).toBe(false)
    expect(opened(editor.view.state)).toBeNull()
    type('x')
    expect(calls.onAsk).toHaveBeenCalledTimes(1)

    type('{{')
    expect(calls.onAsk).toHaveBeenLastCalledWith({ from: 9, to: 11 })
  })

  // Fails without: braces kept as words by Escape never counted in a later ask, so the next one waits for a new pair.
  it('asks again after Escape only at a new pair of braces, and a value chosen there leaves the kept ones as words', () => {
    const calls = open('Hello ')
    editor.view.dispatch({ selection: { anchor: 6 } })
    const type = (text: string) => {
      const head = editor.view.state.selection.main.head
      editor.view.dispatch({ changes: { from: head, insert: text }, selection: { anchor: head + text.length }, userEvent: 'input.type' })
    }
    type('{')
    type('{')
    key({ key: 'Escape' })

    type('{')
    expect(calls.onAsk).toHaveBeenCalledTimes(1)
    type('{')
    expect(calls.onAsk).toHaveBeenLastCalledWith({ from: 8, to: 10 })

    editor.put('input.text', calls.onAsk.mock.lastCall![0])
    expect(editor.text()).toBe('Hello {{{{ input.text }}')
    expect(pieceRanges(editor.view.state)).toEqual([{ from: 8, to: 24, path: 'input.text' }])
  })

  // Fails without: ask(), which gives the selection to onAsk.
  it('asks for a value over the selection at the button press', () => {
    const calls = open('Hello there')
    editor.view.dispatch({ selection: { anchor: 6, head: 11 } })

    editor.ask()

    expect(calls.onAsk).toHaveBeenCalledWith({ from: 6, to: 11 })
  })

  // Fails without: the Backspace binding by deleteBackward(), since the view leaves Backspace to the browser.
  it('takes a whole piece by Backspace', () => {
    const calls = open('A {{ nodes.sort.text }}')
    editor.view.dispatch({ selection: { anchor: 23 } })

    expect(key({ key: 'Backspace' })).toBe(false)

    expect(editor.text()).toBe('A ')
    expect(calls.onPiece).toHaveBeenCalledWith('taken')
  })

  // Fails without: deleteSelection() before each of the two, since a browser deletes no selection that ends at a piece.
  it('takes what is selected by Delete and by Backspace, pieces and all', () => {
    open('Hi {{ nodes.gone.x }}')
    editor.view.dispatch({ selection: { anchor: 0, head: 21 } })

    expect(key({ key: 'Delete' })).toBe(false)
    expect(editor.text()).toBe('')

    editor.setText('A {{ a.b }} B')
    editor.view.dispatch({ selection: { anchor: 1, head: 11 } })
    expect(key({ key: 'Backspace' })).toBe(false)
    expect(editor.text()).toBe('A B')
  })

  // Fails without: Mod-z, Mod-y and Mod-Shift-z bound to onHistory(), and the browser's own Undo and Redo stopped.
  it('gives Undo and Redo to the host, by the keys and by the browser', () => {
    const calls = open('Hello')

    key({ key: 'z', ctrlKey: true })
    key({ key: 'y', ctrlKey: true })
    key({ key: 'Z', keyCode: 90, ctrlKey: true, shiftKey: true })
    const menu = new InputEvent('beforeinput', { inputType: 'historyUndo', bubbles: true, cancelable: true })
    editor.view.contentDOM.dispatchEvent(menu)

    expect(calls.onHistory.mock.calls).toEqual([['undo'], ['redo'], ['redo'], ['undo']])
    expect(menu.defaultPrevented).toBe(true)
  })

  // Fails without: the copy and cut handlers, which take nothing where nothing is selected.
  it('copies and cuts nothing where nothing is selected', () => {
    open('One line')
    editor.view.dispatch({ selection: { anchor: 3 } })
    const copy = new Event('copy', { bubbles: true, cancelable: true })
    const cut = new Event('cut', { bubbles: true, cancelable: true })

    editor.view.contentDOM.dispatchEvent(copy)
    editor.view.contentDOM.dispatchEvent(cut)

    expect(copy.defaultPrevented).toBe(true)
    expect(cut.defaultPrevented).toBe(true)
    expect(editor.text()).toBe('One line')
  })

  // Fails without: the content's attributes, which name and describe the text box by the two ids.
  it('is a multi-line text box named and described by the ids it is given', () => {
    open('')
    const content = editor.view.contentDOM

    expect(content.getAttribute('role')).toBe('textbox')
    expect(content.getAttribute('aria-multiline')).toBe('true')
    expect(content.getAttribute('aria-labelledby')).toBe('prompt-label')
    expect(content.getAttribute('aria-describedby')).toBe('prompt-help')
  })

  // Fails without: the piece beside the caret said in the words of the table, by the view's live region.
  it('says the piece the caret comes to stand beside, and its state', () => {
    open('A {{ input.text }} B')

    editor.view.dispatch({ selection: { anchor: 18 } })

    expect(root.querySelector('.cm-announced')?.textContent).toBe('input › text, a value of the run, its source does not say it')
  })

  // Fails without: no word of a piece where the caret stays on its side, or where the text is set from outside.
  it('does not say a piece again while words are typed before it, nor at setText()', () => {
    open('A {{ input.text }}')
    editor.view.dispatch({ selection: { anchor: 2 } })
    const announced = root.querySelector('.cm-announced')!
    announced.textContent = ''

    editor.view.dispatch({ changes: { from: 2, insert: 'x' }, selection: { anchor: 3 }, userEvent: 'input.type' })
    editor.setText('xx {{ input.text }}')

    expect(announced.textContent).toBe('')
  })

  // Fails without: the clipboard's input filter, which puts a pasted "\r\n" or "\r" in as "\n", as a text box does.
  it('pastes line breaks as "\\n"', () => {
    open('')
    const paste = new Event('paste', { bubbles: true, cancelable: true })
    Object.defineProperty(paste, 'clipboardData', { value: { getData: (type: string) => (type === 'text/plain' ? 'One\r\nTwo\rThree' : '') } })

    editor.view.contentDOM.dispatchEvent(paste)

    expect(editor.text()).toBe('One\nTwo\nThree')
  })

  // Fails without: stubLayout(), since the view measures its caret with layout calls jsdom does not have.
  it('measures in jsdom with the layout stub', async () => {
    open('A {{ input.text }} B')

    editor.focus()
    editor.view.dispatch({ selection: { anchor: 2 }, scrollIntoView: true })
    await new Promise((resolve) => setTimeout(resolve, 50))

    expect(editor.view.state.selection.main.head).toBe(2)
  })
})
