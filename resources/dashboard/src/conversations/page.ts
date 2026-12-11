import type { ResourceState } from '../resource'
import type { ConversationAnswer, ConversationTurn, EntryTurn, RunTurn, ThreadHead } from '../types'
import { RUN_STATUS } from '../runs/names'
import {
  ADDED_BY_THE_APPLICATION,
  entryHead,
  failedLine,
  keyShown,
  NO_CONVERSATION,
  NO_MATCH,
  placeWords,
  refusalOwnWords,
  refusedHead,
  refusedLimitLine,
  runAnswerHead,
  runMeta,
  unendedLine,
  userHead,
} from './words'

/** What the pages of a flow's conversations say besides the words of their turns: the box, I2's list and I3's conversation. */
export const CONVERSATIONS = {
  heading: 'Its conversations',
  open: 'All conversations',
  unread: 'Its conversations could not be read.',

  pageHeading: (name: string): string => `The conversations of ${name}`,
  breadcrumb: 'Its conversations',
  lead: 'Each thread of the flow, newest first by its last turn. A conversation holds its runs, its refused turns and what the application added. Times are in UTC.',
  thread: 'Thread',
  keyHint: 'its key',
  refusedOnly: 'Only those with a refused turn',
  from: 'From (UTC)',
  to: 'To (UTC)',
  show: 'Show',
  clear: 'Clear',
  began: 'Began',
  last: 'Last turn',
  turns: 'Turns',
  refused: 'Refused',
  said: 'Last said',
  listHeading: 'The conversations',
  counted: (total: number): string => `${total.toLocaleString('en-US')} conversation${total === 1 ? '' : 's'}`,
  newer: 'Newer conversations',
  pages: 'Pages',

  conversationHeading: (name: string): string => `A conversation with ${name}`,
  aConversation: 'A conversation',
  missing: 'There is no such conversation here.',
  runs: 'Its runs',
  theConversation: 'The conversation',
  noTurn: 'This conversation holds no turn.',
  noText: 'No text was answered.',
  readingEarlier: 'Reading…',
  earlierUnread: 'The earlier turns could not be read.',
} as const

/** The list's filters and page as the address gives them, each as text: the API checks them and says what is wrong. */
export interface ListFilters {
  key: string
  refused: string
  from: string
  to: string
  page: string
}

const NAMES = ['key', 'refused', 'from', 'to', 'page'] as const

/** The last value the address gives a name; empty when none. */
function given(query: Record<string, unknown>, name: string): string {
  const value = query[name]
  const last = Array.isArray(value) ? value[value.length - 1] : value

  return typeof last === 'string' ? last : ''
}

/** What the address holds of the list: these names and nothing else, so a reload or a shared link shows the same list. */
export function listFilters(query: Record<string, unknown>): ListFilters {
  return { key: given(query, 'key'), refused: given(query, 'refused'), from: given(query, 'from'), to: given(query, 'to'), page: given(query, 'page') }
}

/** The API's path of the list the address asks for; the empty ones are left out. */
export function threadsPath(slug: string, filters: ListFilters): string {
  const query = new URLSearchParams()

  for (const name of NAMES) {
    if (filters[name] !== '') {
      query.set(name, filters[name])
    }
  }

  return `flows/${encodeURIComponent(slug)}/threads${query.size === 0 ? '' : `?${query}`}`
}

/**
 * The API's path of the flow, read for its name only while the list could not be read (a value the API refused, a
 * flow that is not there): the list's answer names the flow otherwise. Null reads nothing.
 */
export const flowOfUnreadList = (slug: string, list: ResourceState): string | null =>
  list === 'loading' || list === 'ready' ? null : `flows/${encodeURIComponent(slug)}`

/** What a list with no row says: that the flow has none, when nothing filters it and it holds none; else that none matches. */
export function emptyListSentence(filters: ListFilters, total: number): string {
  const filtered = filters.key !== '' || filters.refused !== '' || filters.from !== '' || filters.to !== ''

  return !filtered && total === 0 ? NO_CONVERSATION : NO_MATCH
}

/** The address of what the form says, back on the first page; a filter left empty is left out. */
export function filterQuery(form: { key: string; refused: boolean; from: string; to: string }): Record<string, string> {
  const query: Record<string, string> = {}
  const key = form.key.trim()

  if (key !== '') {
    query.key = key
  }
  if (form.refused) {
    query.refused = '1'
  }
  if (form.from !== '') {
    query.from = form.from
  }
  if (form.to !== '') {
    query.to = form.to
  }

  return query
}

/** The address of another page of the same list: the first one names no page. */
export function pageQuery(filters: ListFilters, page: number): Record<string, string> {
  const query: Record<string, string> = {}

  for (const name of NAMES) {
    if (name !== 'page' && filters[name] !== '') {
      query[name] = filters[name]
    }
  }

  return page > 1 ? { ...query, page: String(page) } : query
}

/** The API's path of a conversation, or of the turns before one of its turns. */
export const conversationPath = (id: string, before: string | null = null): string =>
  `threads/${encodeURIComponent(id)}${before === null ? '' : `?before=${encodeURIComponent(before)}`}`

/** The runs list, filtered by the thread. */
export const runsOfThread = (id: string) => ({ name: 'runs', query: { thread: id } })

/** A run's place in its conversation in the run page's words, the conversation's name apart, which the page links. */
export function placeLine(place: { turn: number; of: number }, thread: { id: string; key?: string | null }): { said: string; key: string } {
  // An answer of an older application gives no key: the thread is named by its id.
  const named = { id: thread.id, key: thread.key ?? null }
  const key = keyShown(named.key, named.id)
  const words = placeWords(place, named)

  return { said: words.slice(0, words.length - key.length), key }
}

/**
 * Where a run stands in its conversation, as its page says it: for every run on a thread, a run alone on it too
 * ("Run 1 of 1 in the conversation …"). Null for a run on no thread, or one its thread's runs do not list.
 */
export function conversationPlace(thread: { id: string; key?: string | null; runs: { id: number }[] } | null, id: number): { said: string; key: string } | null {
  const index = thread === null ? -1 : thread.runs.findIndex((one) => one.id === id)

  return thread === null || index === -1 ? null : placeLine({ turn: index + 1, of: thread.runs.length }, thread)
}

/** The document's title of a conversation, once it is read: the thread, then the flow. */
export const conversationTitle = (thread: Pick<ThreadHead, 'id' | 'key' | 'flow'>): string => `${keyShown(thread.key, thread.id)}, a conversation with ${thread.flow.name} · Plexus`

/**
 * One bubble of a conversation: what the user said on the left; on the right a run's answer, a failed run, a refusal
 * (the warning's look) or what the application added (dashed). `run` is the run an answer links to, with what is said
 * after it; `foot` the muted line under the texts.
 */
export interface Bubble {
  key: string
  side: 'left' | 'right'
  look: 'user' | 'answer' | 'failed' | 'refused' | 'application'
  head: string
  texts: string[]
  run: { id: number; label: string; rest: string } | null
  foot: string | null
}

const said = (text: string | null): text is string => text !== null && text !== ''

function asked(turn: ConversationTurn): Bubble[] {
  return said(turn.asked) ? [{ key: `${turn.key}:asked`, side: 'left', look: 'user', head: userHead(turn), texts: [turn.asked], run: null, foot: null }] : []
}

function ofRun(turn: RunTurn): Bubble[] {
  const failed = turn.status === RUN_STATUS.failed
  const meta = runMeta(turn)

  return [
    ...asked(turn),
    {
      key: turn.key,
      side: 'right',
      look: failed ? 'failed' : 'answer',
      head: runAnswerHead(turn),
      texts: [failed ? failedLine(turn.failure) : said(turn.answered) ? turn.answered : (unendedLine(turn.status) ?? CONVERSATIONS.noText)],
      run: { id: turn.run_id, ...meta },
      foot: null,
    },
  ]
}

function ofEntry(turn: EntryTurn): Bubble[] {
  if (turn.kind === 'refused') {
    return [
      ...asked(turn),
      { key: turn.key, side: 'right', look: 'refused', head: refusedHead(turn), texts: [refusalOwnWords(turn.answered)], run: null, foot: refusedLimitLine(turn.data) },
    ]
  }

  return [{ key: turn.key, side: 'right', look: 'application', head: entryHead(turn), texts: [turn.asked, turn.answered].filter(said), run: null, foot: ADDED_BY_THE_APPLICATION }]
}

/** A conversation's turns as the page draws them, in their order: words first. */
export function bubbles(turns: ConversationTurn[]): Bubble[] {
  return turns.flatMap((turn) => (turn.kind === 'run' && 'run_id' in turn ? ofRun(turn as RunTurn) : ofEntry(turn as EntryTurn)))
}

/** The conversation with the turns before those shown put ahead of them, and where the turns before those begin. */
export function withEarlier(before: ConversationAnswer, shown: ConversationAnswer): ConversationAnswer {
  const known = new Set(shown.turns.map((turn) => turn.key))

  return { ...shown, turns: [...before.turns.filter((turn) => !known.has(turn.key)), ...shown.turns], earlier: before.earlier }
}
