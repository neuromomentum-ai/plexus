/** What a run's output and a turn's input hold, read from the stored value of any shape. */

import { PLAY_RESULT } from './evaluations/names'
import { RUN_STATUS } from './runs/names'
import { emptyQuoted, isObject, sentence } from './plain'
import { count, figure } from './format'
import { prettyJson } from './json'

export interface Field {
  key: string
  value: unknown
}

/** The keys the engine writes beside an output's fields: the text, whose words they are, and where the run ended. */
const RESERVED = ['text', 'fixed', 'ended_at', 'route']

/** An output's fields other than its text and the engine's own keys, in stored order; none when it is not an object. */
export function fieldsOf(output: unknown): Field[] {
  return isObject(output) ? Object.entries(output).filter(([key]) => !RESERVED.includes(key)).map(([key, value]) => ({ key, value })) : []
}

/**
 * The line under a reply's heading. The engine's `fixed` is false whenever the output holds any placeholder, also one
 * filled from the input or a tool, so a model's words are named only when the run called a model; else the line says
 * only that something was filled in.
 */
export function replyHeading(fixed: boolean | null, calledModel: boolean | null): string | null {
  if (fixed === null) {
    return null
  }

  if (fixed) {
    return "All of this is the flow's own words."
  }

  return calledModel === true ? "Some of this is the model's own words." : "Some of this was filled in during the run: it is not all the flow's own words."
}

export interface Reply {
  text: string | null
  fields: Field[]
  /** An output that is neither an object nor text, shown as stored. */
  whole: unknown
  /** What is said in place of the text, when there is none. */
  said: string | null
}

export const holds = (reply: Reply): boolean => reply.text !== null || reply.fields.length > 0 || reply.whole !== null

/** A reply as a page shows it: its text, its other fields, and what to say when either is missing. */
export function replyOf(output: unknown): Reply {
  const plain = sentence(output)

  if (plain !== null) {
    return { text: plain, fields: [], whole: null, said: null }
  }

  if (output !== null && output !== undefined && output !== '' && !isObject(output) && !(Array.isArray(output) && output.length === 0)) {
    return { text: null, fields: [], whole: output, said: null }
  }

  const stored = isObject(output) ? output.text : undefined
  const text = sentence(stored)
  // A text that is not a string is still shown, as a field, so nothing stored is hidden.
  const fields = [...(stored !== undefined && typeof stored !== 'string' ? [{ key: 'text', value: stored }] : []), ...fieldsOf(output)]

  if (text !== null) {
    return { text, fields, whole: null, said: null }
  }

  return { text: null, fields, whole: null, said: fields.length > 0 ? 'The output holds no text.' : 'No reply was recorded.' }
}

/**
 * A stored object's keys in stored order, less those named; nothing for an empty one (a stored empty object arrives
 * as []); anything else is given whole, to be shown as stored.
 */
export function entriesOf(value: unknown, without: string[] = []): { fields: Field[]; whole: unknown } {
  if (isObject(value)) {
    return { fields: Object.entries(value).filter(([key]) => !without.includes(key)).map(([key, one]) => ({ key, value: one })), whole: null }
  }

  if (value === null || value === undefined || (Array.isArray(value) && value.length === 0)) {
    return { fields: [], whole: null }
  }

  return { fields: [], whole: value }
}

/**
 * Each turn with its run, or null when that run is not kept. With fewer runs than turns, pruning took the oldest, so the kept
 * runs are the last turns', unless the play stopped at a run that did not end done: then they are the first turns'. A play
 * that did both cannot be told apart and is read as stopped early.
 */
export function turnsWithRuns<T, R extends { status: string | null }>(turns: T[], runs: R[], result: string): { turn: T; run: R | null }[] {
  const stopped = result === PLAY_RESULT.error && runs.length > 0 && runs[runs.length - 1]!.status !== RUN_STATUS.done
  const missing = runs.length < turns.length && !stopped ? turns.length - runs.length : 0

  return turns.map((turn, index) => ({ turn, run: index < missing ? null : (runs[index - missing] ?? null) }))
}

/** The runs no turn pairs with: every one when the turns cannot be read. They are listed, never dropped. */
export function runsBeyond<R>(turns: unknown[] | null, runs: R[]): R[] {
  return runs.slice(turns?.length ?? 0)
}

/** A play's own run when its thread's runs are not known: its id, and nothing more. */
export interface LoneRun {
  id: number
  status: null
  ended_at: null
}

/**
 * A play's turns with their runs, the runs listed after them under no turn, and what a turn without a run says. A
 * play whose own run is kept on no thread: nothing is known of its other turns' runs. That run played the last turn,
 * unless the play ended in an error, when which turn it played is not known and it is listed under none.
 */
export function playTurns<T, R extends { status: string | null }>(
  turns: T[] | null,
  runs: R[],
  runId: number | null,
  result: string,
): { pairs: { turn: T; run: R | LoneRun | null }[]; beyond: (R | LoneRun)[]; none: string } {
  if (runs.length === 0 && runId !== null) {
    const lone: LoneRun = { id: runId, status: null, ended_at: null }
    const none = "No run is linked to this turn: the play's run is on no thread."

    if (result === PLAY_RESULT.error || turns === null || turns.length === 0) {
      return { pairs: (turns ?? []).map((turn) => ({ turn, run: null })), beyond: [lone], none }
    }

    // Under the last turn, whatever the result's rule for runs that are not done: this one's status is not known.
    return { pairs: turns.map((turn, index) => ({ turn, run: index === turns.length - 1 ? lone : null })), beyond: [], none }
  }

  return { pairs: turnsWithRuns(turns ?? [], runs, result), beyond: runsBeyond(turns, runs), none: 'No run is kept for this turn.' }
}

/** Where a run sits in its thread; null when the thread holds it alone, it is on none, or the thread does not name it. */
export function placeInThread(
  thread: { id: string; runs: { id: number }[] } | null,
  id: number,
): { turn: number; of: number; before: number | null; after: number | null } | null {
  if (thread === null || thread.runs.length < 2) {
    return null
  }

  const index = thread.runs.findIndex((one) => one.id === id)

  if (index === -1) {
    return null
  }

  return {
    turn: index + 1,
    of: thread.runs.length,
    before: thread.runs[index - 1]?.id ?? null,
    after: thread.runs[index + 1]?.id ?? null,
  }
}

export function progress(results: number, due: number | null): string {
  if (due === null) {
    return `${count(results, 'play')} so far`
  }

  return `${figure(results)} of ${count(due, 'play')}`
}

/** A text longer than this is not laid out: it stays the text it is. */
const LAY_OUT_MAX = 100_000

/** A text with more levels of brackets than this is not read into fields, and a stored value is read no deeper. */
const DEPTH_MAX = 100

/** One piece of a JSON text's stored characters: a bracket, a comma, a colon, a text with its quotes, or a bare word. */
export type JsonPiece = { kind: 'open' | 'close' | 'comma' | 'colon'; mark: string } | { kind: 'text' | 'bare'; raw: string }

/** The text trimmed where it is an object or a list with something in it and not over 100,000 characters; else null. */
export function jsonTextOf(text: string): string | null {
  const raw = text.trim()

  if (raw.length > LAY_OUT_MAX || (raw[0] !== '{' && raw[0] !== '[')) {
    return null
  }

  let parsed: unknown

  try {
    parsed = JSON.parse(raw)
  } catch {
    return null
  }

  return parsed === null || typeof parsed !== 'object' || Object.keys(parsed).length === 0 ? null : raw
}

const MARKS: Record<string, 'open' | 'close' | 'comma' | 'colon'> = { '{': 'open', '[': 'open', '}': 'close', ']': 'close', ',': 'comma', ':': 'colon' }

/** A text with its quotes and escapes, a mark, or a bare word; the white space between them matches nothing. */
const PIECE = /"[^"\\]*(?:\\.[^"\\]*)*"|[{}[\],:]|[^\s{}[\],:"]+/g

/** The pieces of a JSON text in order, white space left out: the one walk of `laidOut` and `readValue`. */
export function jsonPieces(raw: string): JsonPiece[] {
  return Array.from(raw.match(PIECE) ?? [], (found): JsonPiece => {
    const kind = MARKS[found]

    return kind === undefined ? { kind: found.startsWith('"') ? 'text' : 'bare', raw: found } : { kind, mark: found }
  })
}

/**
 * A reply text that is JSON, laid out two spaces to a level; null where `jsonTextOf` gives null, or where the layout
 * is longer than a string can be. It is made from the stored characters, never from a parse written out again, so
 * `1.0`, a whole number past 2^53 and a repeated key stay as they were stored.
 */
export function laidOut(text: string): string | null {
  const raw = jsonTextOf(text)

  if (raw === null) {
    return null
  }

  const pieces = jsonPieces(raw)
  const indent = (depth: number) => '\n' + '  '.repeat(depth)
  let depth = 0

  const laid = pieces.map((piece, at) => {
    switch (piece.kind) {
      case 'open':
        // An empty object or list stays on one line.
        return pieces[at + 1]?.kind === 'close' ? piece.mark : piece.mark + indent(++depth)
      case 'close':
        return pieces[at - 1]?.kind === 'open' ? piece.mark : indent(--depth) + piece.mark
      case 'comma':
        return ',' + indent(depth)
      case 'colon':
        return ': '
      default:
        return piece.raw
    }
  })

  try {
    return laid.join('')
  } catch {
    // Brackets nested tens of thousands deep: the indents alone are longer than a string can be.
    return null
  }
}

/**
 * A stored value read for the fields view. `opened` marks what was read out of a text that is JSON. A `text` is a text
 * that was not opened, or what a stored value holds past 100 levels of brackets, laid out.
 */
export type ValueRead =
  | { kind: 'text'; text: string }
  | { kind: 'word'; word: string }
  | { kind: 'fields'; rows: { name: string; value: ValueRead }[]; opened: boolean }
  | { kind: 'items'; items: ValueRead[]; opened: boolean }

/** The viewer's words. */
export const VALUE = {
  fields: 'Fields',
  json: 'JSON',
  copy: 'Copy',
  textIsJson: 'The text is JSON. Shown by its fields.',
  asStored: 'Shown as it is stored, laid out.',
  someHoldJson: 'Some of its texts hold JSON. Shown by their fields.',
  yes: 'yes',
  no: 'no',
  nothing: 'nothing',
  empty: 'empty',
  holdsJson: (name: string): string => `${name} is a text that holds JSON.`,
  items: (n: number): string => count(n, 'item'),
  showAllItems: (n: number): string => `Show all ${figure(n)} items`,
  showAllLines: (n: number): string => `Show all ${figure(n)} lines`,
  shownAs: (label: string): string => `${label}, shown as`,
}

/** A list shows this many items until the rest are asked for. */
export const ITEMS_SHOWN = 50
/** A value whose fields view would draw more rows and items than this has none. */
const ROWS_MAX = 2_000

/** Whether the rows and items the fields view would draw at first are over the limit; `whole` lists hold none back. */
export function drawsTooMany(read: ValueRead, whole: boolean): boolean {
  let left = ROWS_MAX
  const over = (one: ValueRead): boolean => {
    const drawn = one.kind === 'items' ? (whole ? one.items : one.items.slice(0, ITEMS_SHOWN)) : one.kind === 'fields' ? one.rows.map((row) => row.value) : []
    left -= drawn.length

    return left < 0 || drawn.some(over)
  }

  return over(read)
}

/** The deepest level at which a text that is JSON is opened: the value is level 0, its fields and items level 1. */
const OPENED_TO = 1

const BARE_WORDS: Record<string, string> = { true: VALUE.yes, false: VALUE.no, null: VALUE.nothing }

const wordRead = (stored: string): ValueRead => ({ kind: 'word', word: BARE_WORDS[stored] ?? stored })

function tooDeep(pieces: JsonPiece[]): boolean {
  let depth = 0

  return pieces.some((piece) => {
    depth += piece.kind === 'open' ? 1 : piece.kind === 'close' ? -1 : 0

    return depth > DEPTH_MAX
  })
}

/** A text at a level: opened into what it holds where it is JSON and not too deep. Opening it adds no level. */
function textRead(text: string, level: number): ValueRead {
  const raw = level > OPENED_TO ? null : jsonTextOf(text)

  const pieces = raw === null ? [] : jsonPieces(raw)

  if (pieces.length === 0 || tooDeep(pieces)) {
    return { kind: 'text', text }
  }

  let at = 0
  const next = (): JsonPiece => pieces[at++]!

  return piecesRead(next(), next, level)
}

/** The value that begins with `first`, read from the pieces of an opened text. */
function piecesRead(first: JsonPiece, next: () => JsonPiece, level: number): ValueRead {
  switch (first.kind) {
    case 'text':
      return textRead(JSON.parse(first.raw) as string, level)
    case 'bare':
      return wordRead(first.raw)
    default:
      return (first as { mark: string }).mark === '{' ? objectRead(next, level) : listRead(next, level)
  }
}

/** An object's rows up to its closing bracket; a name stored twice gives two. */
function objectRead(next: () => JsonPiece, level: number): ValueRead {
  const rows: { name: string; value: ValueRead }[] = []

  for (let piece = next(); piece.kind !== 'close'; piece = next()) {
    if (piece.kind === 'text') {
      next()
      rows.push({ name: JSON.parse(piece.raw) as string, value: piecesRead(next(), next, level + 1) })
    }
  }

  return { kind: 'fields', rows, opened: true }
}

function listRead(next: () => JsonPiece, level: number): ValueRead {
  const items: ValueRead[] = []

  for (let piece = next(); piece.kind !== 'close'; piece = next()) {
    if (piece.kind !== 'comma') {
      items.push(piecesRead(piece, next, level + 1))
    }
  }

  return { kind: 'items', items, opened: true }
}

function storedRead(value: unknown, level: number): ValueRead {
  if (typeof value === 'string') {
    return textRead(value, level)
  }

  // What the value holds deeper than the reader goes is shown as it is stored.
  if (level >= DEPTH_MAX && (Array.isArray(value) || isObject(value))) {
    return { kind: 'text', text: prettyJson(value) }
  }

  if (Array.isArray(value)) {
    return { kind: 'items', items: value.map((item) => storedRead(item, level + 1)), opened: false }
  }

  if (isObject(value)) {
    const rows = Object.entries(value).map(([name, field]) => ({ name, value: storedRead(field, level + 1) }))

    return { kind: 'fields', rows, opened: false }
  }

  return wordRead(String(value ?? null))
}

/** A stored value read: a text that is JSON is opened where it is the value itself or a field or an item of it. */
export function readValue(value: unknown): ValueRead {
  return storedRead(value, 0)
}

/** Whether it is an object with no field or a list with no item. */
export const holdsNothing = (read: ValueRead): boolean => (read.kind === 'fields' && read.rows.length === 0) || (read.kind === 'items' && read.items.length === 0)

const wasOpened = (read: ValueRead): boolean => (read.kind === 'fields' || read.kind === 'items') && read.opened

/** The line over a value's fields that says a text was opened; null where none was. */
export function openedLine(read: ValueRead): string | null {
  if (wasOpened(read)) {
    return VALUE.textIsJson
  }

  if (read.kind === 'items') {
    return read.items.some(wasOpened) ? VALUE.someHoldJson : null
  }

  const held = read.kind === 'fields' ? read.rows.filter((row) => wasOpened(row.value)) : []

  if (held.length === 0) {
    return null
  }

  return held.length === 1 ? VALUE.holdsJson(emptyQuoted(held[0]!.name)) : VALUE.someHoldJson
}

export function foldLines(text: string, lines: number): { shown: string; total: number; folded: boolean } {
  const all = text.split('\n')

  return { shown: all.slice(0, lines).join('\n'), total: all.length, folded: all.length > lines }
}
