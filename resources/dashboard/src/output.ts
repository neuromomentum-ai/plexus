/** What a run's output and a turn's input hold, read from the stored value of any shape. */

import { PLAY_RESULT } from './evaluations/names'
import { RUN_STATUS } from './runs/names'

export interface Field {
  key: string
  value: unknown
}

/** The keys the engine writes beside an output's fields: the text, whose words they are, and where the run ended. */
const RESERVED = ['text', 'fixed', 'ended_at', 'route']

const isRecord = (value: unknown): value is Record<string, unknown> =>
  value !== null && typeof value === 'object' && !Array.isArray(value)

/** An output's fields other than its text and the engine's own keys, in stored order; none when it is not an object. */
export function fieldsOf(output: unknown): Field[] {
  return isRecord(output) ? Object.entries(output).filter(([key]) => !RESERVED.includes(key)).map(([key, value]) => ({ key, value })) : []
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

/** Whether a reply holds anything to read, so whose words they are is worth saying. */
export const holds = (reply: Reply): boolean => reply.text !== null || reply.fields.length > 0 || reply.whole !== null

/** A reply as a page shows it: its text, its other fields, and what to say when either is missing. */
export function replyOf(output: unknown): Reply {
  if (typeof output === 'string' && output !== '') {
    return { text: output, fields: [], whole: null, said: null }
  }

  if (output !== null && output !== undefined && output !== '' && !isRecord(output) && !(Array.isArray(output) && output.length === 0)) {
    return { text: null, fields: [], whole: output, said: null }
  }

  const stored = isRecord(output) ? output.text : undefined
  const text = typeof stored === 'string' && stored !== '' ? stored : null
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
  if (isRecord(value)) {
    return { fields: Object.entries(value).filter(([key]) => !without.includes(key)).map(([key, one]) => ({ key, value: one })), whole: null }
  }

  if (value === null || value === undefined || (Array.isArray(value) && value.length === 0)) {
    return { fields: [], whole: null }
  }

  return { fields: [], whole: value }
}

/**
 * Each turn with its run, or null when that run is not kept. With a run for every turn, or more, by order. With fewer,
 * a play that played every turn lost its oldest runs (pruning takes the oldest first), so the kept runs are the last
 * turns'. Every turn was played unless the play stopped at a run that did not end done: the engine then stores the
 * play as an error, and the kept runs are the first turns'. An error whose last kept run is done came after every
 * turn ran (the judge gave no opinion). One state cannot be told apart: a play that stopped at a run and whose earlier
 * runs were pruned as well keeps the same kind of runs as one that only stopped early, the play's own run last in
 * both, so it is read as having stopped early, the far likelier of the two.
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

const number = (n: number) => n.toLocaleString('en-US')

/** How far a running evaluation is: of the plays due when they are known, else how many are in. */
export function progress(results: number, due: number | null): string {
  if (due === null) {
    return `${number(results)} ${results === 1 ? 'play' : 'plays'} so far`
  }

  return `${number(results)} of ${number(due)} ${due === 1 ? 'play' : 'plays'}`
}

/** A text longer than this is not laid out: it stays the text it is. */
const LAY_OUT_MAX = 100_000

/**
 * A reply text that is JSON, laid out two spaces to a level; null when it is not a non-empty object or list, or is
 * over 100,000 characters. The layout is made from the stored characters, never from a parse written out again, so
 * `1.0`, a whole number past 2^53 and a repeated key stay as they were stored.
 */
export function laidOut(text: string): string | null {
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

  if (parsed === null || typeof parsed !== 'object' || Object.keys(parsed).length === 0) {
    return null
  }

  const indent = (depth: number) => '\n' + '  '.repeat(depth)
  let out = ''
  let depth = 0
  let i = 0

  while (i < raw.length) {
    const c = raw[i] as string

    if (c === '"') {
      let end = i + 1

      while (raw[end] !== '"') {
        end += raw[end] === '\\' ? 2 : 1
      }

      out += raw.slice(i, end + 1)
      i = end + 1
    } else if (c === '{' || c === '[') {
      let next = i + 1

      while (/\s/.test(raw[next] ?? '')) {
        next++
      }

      if (raw[next] === (c === '{' ? '}' : ']')) {
        out += c + raw[next]
        i = next + 1
      } else {
        depth++
        out += c + indent(depth)
        i++
      }
    } else if (c === '}' || c === ']') {
      depth--
      out += indent(depth) + c
      i++
    } else if (c === ',') {
      out += ',' + indent(depth)
      i++
    } else if (c === ':') {
      out += ': '
      i++
    } else if (/\s/.test(c)) {
      i++
    } else {
      out += c
      i++
    }
  }

  return out
}

/** The first `lines` lines of a text, how many it has, and whether it has more than are shown. */
export function foldLines(text: string, lines: number): { shown: string; total: number; folded: boolean } {
  const all = text.split('\n')

  return { shown: all.slice(0, lines).join('\n'), total: all.length, folded: all.length > lines }
}
