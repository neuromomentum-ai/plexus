import type { ConversationTurn, EntryTurn, ThreadHead, ThreadRow, ThreadsBox } from '../types'
import { tagShown } from '../fences/words'
import { count, date, duration, money, refusalWords, unendedWords } from '../format'
import { failureWords } from '../runs/failures'

/** What the dashboard says of a flow's conversations and of the turns of one, in words: the flow's box, the list and a conversation's page. */

export const NO_CONVERSATION = 'This flow has no conversation yet.'
export const NO_MATCH = 'No conversation of this flow matches.'
export const OLDER_CONVERSATIONS = 'Older conversations'
export const EARLIER_TURNS = 'Earlier turns'
export const ADDED_BY_THE_APPLICATION = 'Added by the application: no model was called.'

const plural = (n: number, one: string): string => count(n, one, `${one}s`)

/** The start of a thread's id that names it when it has no key: its first eight characters. */
const ID_START = 8

/** A thread as the pages name it: by its key, else by the start of its id. */
export const keyShown = (key: string | null, id: string): string => (key === null || key === '' ? id.slice(0, ID_START) : key)

/** The box's line: `128 threads; 14 had a turn refused. The newest:`. */
export function boxLine(box: Pick<ThreadsBox, 'count' | 'refused'>): string {
  const refused = box.refused === 0 ? 'none' : box.refused.toLocaleString('en-US')

  return `${plural(box.count, 'thread')}; ${refused} had a turn refused. The newest:`
}

/** An instant as a row says it, in UTC through the dashboard's own date: `7 Dec, 14:09`; empty when it is none. */
export function rowWhen(iso: string | null): string {
  return date(iso).replace(/ \d{4}, /, ', ').replace(/ UTC$/, '')
}

/** A row's second line: when, the turns and, when there are any, the refused ones. */
export function rowMeta(row: Pick<ThreadRow, 'last' | 'turns' | 'refused'>): string {
  const turns = row.refused === 0 ? plural(row.turns, 'turn') : `${plural(row.turns, 'turn')}, ${row.refused.toLocaleString('en-US')} refused`

  return `${rowWhen(row.last)} · ${turns}`
}

/** What was last said, in quotation marks; nothing when nothing was. */
export const quoted = (said: string | null): string => (said === null || said === '' ? '' : `“${said}”`)

/** The list's "Began": `7 Dec 2026, 14:02`; the zone is said once, by the page. */
export const listBegan = (iso: string | null): string => date(iso).replace(/ UTC$/, '')

const dayOf = (iso: string | null): string => date(iso).replace(/, \d{2}:\d{2} UTC$/, '')
const clock = (iso: string | null): string => /(\d{2}:\d{2}) UTC$/.exec(date(iso))?.[1] ?? ''

/** The list's "Last turn": the time alone when it is on the day the thread began, else with its day. */
export const listLast = (row: Pick<ThreadRow, 'began' | 'last'>): string => (row.last === null ? '' : dayOf(row.last) === dayOf(row.began) ? clock(row.last) : rowWhen(row.last))

/** The span of a conversation: `from 7 Dec 2026, 14:02 to 14:09 UTC`, the end with its day when it is another one. */
export function headSpan(thread: Pick<ThreadHead, 'began' | 'last'>): string {
  const from = listBegan(thread.began)
  const to = thread.last === null ? '' : dayOf(thread.last) === dayOf(thread.began) ? clock(thread.last) : listBegan(thread.last)

  return `from ${from}${to === '' ? '' : ` to ${to}`} UTC`
}

/** The head's sentence, after the key: the span, the counts (those that are none are left out) and the cost. */
export function headWords(thread: ThreadHead): string {
  const parts = [
    plural(thread.runs, 'run'),
    thread.refused > 0 ? `${thread.refused.toLocaleString('en-US')} refused` : null,
    thread.entries > 0 ? `${count(thread.entries, 'entry', 'entries')} of the application` : null,
    thread.cost_usd === null ? null : money(thread.cost_usd),
  ].filter((part) => part !== null)

  return `${headSpan(thread)}: ${parts.join(', ')}.`
}

/** What the head says of the housekeeping; null when no retention is set. */
export const retentionLine = (days: number | null): string | null => (days === null ? null : `Turns older than ${plural(days, 'day')} are removed by the housekeeping.`)

const at = (turn: ConversationTurn): string => clock(turn.at)
const head = (...parts: string[]): string => parts.filter((part) => part !== '').join(' · ')

/** What the user said, headed by its time. */
export const userHead = (turn: ConversationTurn): string => head('The user', at(turn))

/** A run's answer, headed by its time and how long it took. */
export function runAnswerHead(turn: Extract<ConversationTurn, { kind: 'run' }>): string {
  const took = duration(turn.duration_ms ?? null)

  return head('The answer', `${at(turn)}${at(turn) !== '' && took !== '' ? ', ' : ''}${took}`)
}

/** What is said under a run's answer: the run (the page links it) and, after it, its version, end, tag and cost. */
export function runMeta(turn: Extract<ConversationTurn, { kind: 'run' }>): { label: string; rest: string } {
  const rest = [
    turn.version === null || turn.version === undefined ? '' : `version ${turn.version}`,
    turn.ended_at === null || turn.ended_at === undefined ? '' : `ended at ${turn.ended_at}`,
    turn.tag === null || turn.tag === undefined ? '' : `tag ${turn.tag}`,
    turn.cost_usd === null || turn.cost_usd === undefined ? '' : money(turn.cost_usd),
  ]

  return { label: `Run ${turn.run_id}`, rest: head(...rest) }
}

/**
 * What a run that failed says in the place of an answer, with its failure in words (`failureWords`); a code the dashboard
 * does not know is said as stored.
 */
export function failedLine(failure: string | null | undefined): string {
  return failure === null || failure === undefined || failure === '' ? 'No answer: the run failed.' : `No answer: the run failed (${failureWords(failure)}).`
}

/** What a run that has not ended says in the place of an answer, in its page's words; null for one that has ended. */
export const unendedLine = (status: string): string | null => unendedWords(status)

/** An entry of the application, headed by its time and its kind. */
export const entryHead = (turn: ConversationTurn): string => head('The application', at(turn), turn.kind)

/** A refused turn, headed by its time and its reason in words. */
export function refusedHead(turn: EntryTurn): string {
  const reason = turn.data?.reason

  return head('Refused', at(turn), typeof reason === 'string' ? failureWords(reason) : '')
}

/** The flow's words for a refusal, as the page shows them; the sentence of a run's page when it gave none. */
export const refusalOwnWords = (text: string | null): string => (text === null || text === '' ? refusalWords() : `The flow's refusal: ${text}`)

const NOTHING_CALLED = 'no model was called, nothing was paid.'

/** The line under a refusal, naming what refused it by the entry's reason and period. */
export function refusedLimitLine(data: Record<string, unknown>): string {
  const reason = typeof data.reason === 'string' ? data.reason : null
  const period = data.period === 'day' || data.period === 'month' ? data.period : null
  // Who asked, as a limit counts them: the caller and the tag (an entry holds them, not the limit's name).
  const who = [
    typeof data.caller === 'string' && data.caller !== '' ? `the caller ${data.caller}` : null,
    typeof data.tag === 'string' && data.tag !== '' ? `the tag ${tagShown(data.tag)}` : null,
  ]
    .filter((part) => part !== null)
    .join(' and ')
  const turnOf = who === '' ? '' : ` (the turn of ${who})`

  const said =
    reason === 'rate'
      ? who === ''
        ? 'A limit of the flow was reached'
        : `A limit for ${who} was reached`
      : reason === 'budget'
        ? `The flow's budget${period === null ? '' : ` for the ${period}`} was spent${turnOf}`
        : reason === 'resting'
          ? `The flow was resting after repeated failures of its provider${turnOf}`
          : reason === 'unpriced'
            ? `A model the flow calls has no price${turnOf}`
            : `The flow refused the turn${reason === null ? '' : ` (${reason})`}${turnOf}`

  return `${said}: ${NOTHING_CALLED}`
}

/** A run's page says where it stands: `Run 2 of 4 in the conversation user-42`. */
export const placeWords = (place: { turn: number; of: number }, thread: { id: string; key: string | null }): string =>
  `Run ${place.turn} of ${place.of} in the conversation ${keyShown(thread.key, thread.id)}`
