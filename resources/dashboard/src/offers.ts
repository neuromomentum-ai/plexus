import { gotNoAnswer, FLOW_GONE, type LostWords, outcomeOfSend, post, problemsIn, put, SESSION_ENDED, writeRefusal } from './api'
import type { AskWords } from './components/AskFirst.vue'
import { CHAT_TRIGGER, type InputField, newField } from './components/fields/inputFields'
import type { Said } from './fences/words'
import { andList, count, day } from './format'
import type { LinePart } from './lineParts'
import type { Outcome } from './pageWrites'
import { isObject, sentences } from './plain'
import { rowsOfTakes } from './startFields'
import { settingsRefusal } from './triggerWrite'
import { givenText, type ListedToken, madeOutcome, type MadeOutcome, TOKEN, tokensFoot } from './tokens'
import { tokenWords } from './trigger'
import type { InputTakes } from './types'
import { READ_AGAIN } from './writing'

/** The flows offered as tools to agents outside the application: the words, the answers and the changes of an offer. */

/** What an outside agent sees of a flow. */
export interface ToolSays {
  name: string
  text: string
}

/** What `GET flows/{slug}` says of the flow as a tool. */
export interface ToolRead {
  /** Null while the flow is not offered. */
  offer: (ToolSays & { since: string; by: string | null }) | null
  stamp: string
  /** The calls of the last 24 hours; null while the outside agents' tables are not there. */
  calls: number | null
  /** Whether agents are shown the tool: the flow has an active version. */
  shown: boolean
  /** Why no address answers on this host; null where one does. */
  off: string | null
  /** How many seconds a call waits for its run to end. */
  wait: number
  /** What the active version takes, or the newest where none is active; null with no version. */
  takes: InputTakes | null
}

/** A token of an outside agent, with the tools it may call: null for every flow offered. */
export interface AgentToken extends ListedToken {
  flows: string[] | null
}

/** What `GET triggers` says of the outside agents. */
export interface AgentsRead {
  address: string | null
  /** Why no address answers on this host; null where one does. */
  off: string | null
  /** The flows offered: the tool's name, the calls of the last 24 hours, and whether agents are shown it. */
  offered: { name: string; flow: { slug: string; name: string }; calls: number; shown: boolean }[]
  tokens: AgentToken[]
}

export const TOOL = {
  heading: 'As a tool for outside agents',
  lead: "An agent outside this application, such as an assistant in an editor, can be given this flow as a tool over MCP. A call is a run like any other: the flow's fences hold for it, and it stands on the page Runs.",
  notOffered: 'This flow is not offered.',
  onceActive: 'It can be offered once a version of it is active.',
  offer: 'Offer as a tool',
  edit: 'Edit',
  stop: 'Stop offering',
  notShown: 'Not shown to agents now: the flow has no active version.',
  readOnly: 'You may read this; offering a flow and making or deleting a token are for one the triggerPlexus gate allows.',

  offerHeading: (flow: string): string => `Offer ${flow} as a tool`,
  editHeading: (flow: string): string => `The tool of ${flow}`,
  windowLead: 'The outside agent sees the name and the text below, and decides by them when to call the flow.',
  name: "The tool's name",
  nameHelp: 'Small letters, digits and underscores. No other flow is offered by this name.',
  text: 'What it does',
  textHelp: 'Say what the flow does and what it gives back, as you would tell a colleague.',
  takes: 'What it takes',
  takesHelp: (active: boolean): string =>
    `What the form of Run now asks for, by the flow's ${active ? 'active version.' : 'newest version. No version is active now.'}`,
  gives: 'What it gives',
  givesText: 'What the run returns, as a text.',
  cancel: 'Cancel',
  offerButton: 'Offer the flow',
  save: 'Save',
  readAgain: READ_AGAIN,

  saved: 'The tool is saved.',
  stopped: 'The flow is no longer offered.',
} as const

/** The words of the box of the outside agents on the page Triggers, and of the window that makes a token of theirs. */
export const AGENTS = {
  heading: 'Outside agents',
  lead: 'The flows offered as tools are reached at one address, over MCP. An agent shows a token and sees only the flows its token may call.',
  address: 'Give it to the agent as the address of a remote MCP server, and a token as its bearer token.',
  noTables: ['Outside agents need tables that are not in this database yet. Run ', { code: 'php artisan migrate' }, '.'] as readonly LinePart[],
  offered: 'Flows offered',
  noneOffered: 'No flow is offered yet. A flow is offered on its own page, in the box As a tool for outside agents.',

  makeHeading: TOKEN.nameHeading('an outside agent'),
  nameHelp: 'Whose token it is. A run it starts names it.',
  mayCall: 'It may call',
  every: 'Every flow that is offered',
  chosen: 'Only the flows chosen here',
  shown: givenText('the agent that will call the flows'),
  notAllowed: 'You may not make or delete the tokens of outside agents.',
} as const

/** The calls of a flow offered, in a row of the list. */
export const calledWords = (calls: number): string => `${calls === 0 ? 'No call' : count(calls, 'call')} in the last 24 hours`

function mayCallWords(flows: string[] | null): string {
  if (flows === null) {
    return 'May call every flow that is offered.'
  }

  return flows.length === 0 ? 'May call no flow now: none of those chosen for it is offered.' : `May call ${andList(flows)}.`
}

/** The line under a token's name: what it may call, who made it, and when it was last used. */
export const agentTokenWords = (token: AgentToken): string => `${mayCallWords(token.flows)} ${tokenWords(token)}`

/** The line under the list of tokens, by whether the reader may make and delete them. */
export const agentTokensFoot = (may: boolean): string => tokensFoot(may, TOOL.readOnly)

/** Makes a token for the flows of these slugs, or for every flow offered where they are null. */
export const makeAgentToken = (name: string, flows: string[] | null): Promise<MadeOutcome> =>
  outcomeOfSend(
    () => post<unknown>('agent-tokens', { name, flows }),
    (status, body) => madeOutcome(status, body, { forbidden: AGENTS.notAllowed }),
    201,
  )

/** Where an agent reaches the tool, the page Triggers a link. */
export const REACHED: readonly LinePart[] = ['An agent reaches it at the address on the page ', { text: 'Triggers', to: '/triggers' }, ', with a token made there.']

const FAILED = 'The tool could not be saved.'
/** Of a save, whose window has the button that reads the tool again. */
const STALE = 'The tool of this flow has been changed since the page read it: read it again.'
/** Of an end of the offer, after which the page has read the tool again. */
const STALE_END = 'The tool of this flow had been changed since the page read it. It is read again as it is now: nothing was changed.'
const NOT_ALLOWED = 'You may not offer a flow or change its tool.'
/** Said after a save or an end of the offer that got no answer. */
export const TOOL_LOST: LostWords = {
  reading: 'No answer came. Reading the tool again…',
  unshown: 'No answer came, and the tool read again does not show the change. Try it again.',
  unread: 'No answer came: the tool may have been saved. Reload the page to see it.',
}

/** The name a new offer starts with: the flow's slug, small, an underscore for each character no name holds. */
export const toolName = (slug: string): string => slug.toLowerCase().replace(/[^a-z0-9_]/gu, '_')

/**
 * What the tool is called with: the top rows of what the version takes. None for a flow with no version, null for
 * fields that rows cannot draw.
 */
export function takenRows(takes: InputTakes | null): InputField[] | null {
  if (takes === null) {
    return []
  }

  // An event with no field named takes any: what its newest kept start holds is no part of the tool.
  const { fields, source, from } = rowsOfTakes(takes, [])

  if (from === 'text') {
    return fields!.map((row) => ({ ...row, required: takes.trigger === CHAT_TRIGGER }))
  }

  return fields ?? (source === null ? null : [{ ...newField(), name: 'fields', type: 'group' }])
}

export function takesWords(takes: InputTakes | null): string {
  const names = (takenRows(takes) ?? []).map((field) => field.name)

  return `${names.length === 0 ? '' : `Takes ${andList(names)}. `}Gives a text.`
}

export const sinceWords = ({ since, by }: { since: string; by: string | null }): string => `Offered since ${day(since)}${by === null ? '' : `, by ${by}`}.`

export const callsWords = (calls: number): string =>
  calls === 0 ? 'No outside agent called it in the last 24 hours.' : `Outside agents called it ${count(calls, 'time')} in the last 24 hours.`

/** What a call gives of a run that has not ended, by how long the server waits for one. */
export const gaveWords = (wait: number): string =>
  wait === 0
    ? 'A run gives its number and its status at once, and the agent asks for what it gave.'
    : `A run that has not ended within ${wait} s gives its number and its status, and the agent can ask for it again.`

/** The question before a flow is no longer offered. */
export const stopWords = (flow: string, tool: string): AskWords => ({
  heading: `Stop offering ${flow}?`,
  text: ['Outside agents no longer see the tool ', { code: tool }, ', from now on. The tokens stay. The name and the text are not kept.'],
  button: TOOL.stop,
  keep: 'Keep offering',
})

export interface ToolOutcome extends Outcome {
  /** The sentences under each field of the window. */
  problems: Record<keyof ToolSays, string[]>
}

/** What an answer of `PUT flows/{slug}/tool` means: saved, `stale`, or the sentences of the fields or of the whole. */
export function toolOutcome(status: number, body: unknown, stale: string = STALE): ToolOutcome {
  const answered = { done: status === 200, stale: status === 409, readAgain: gotNoAnswer(status), alert: null, problems: { name: [], text: [] } }

  if (status === 200) {
    return answered
  }

  if (status === 422) {
    const said = problemsIn(body)
    const problems = { name: sentences(said.name), text: sentences(said.text) }

    return { ...answered, problems, alert: problems.name.length + problems.text.length > 0 ? null : settingsRefusal(body, FAILED) }
  }

  return { ...answered, alert: writeRefusal(status, { forbidden: NOT_ALLOWED, ended: SESSION_ENDED, gone: FLOW_GONE, stale, failed: FAILED, lost: TOOL_LOST.unread }) }
}

/** Offers the flow as `tool`, or ends its offer where that is null, with the stamp the page read. */
export const saveTool = (slug: string, tool: ToolSays | null, stamp: string): Promise<ToolOutcome> =>
  outcomeOfSend(() => put<unknown>(`flows/${encodeURIComponent(slug)}/tool`, { tool, stamp }), (status, body) => toolOutcome(status, body, tool === null ? STALE_END : STALE))

/** Whether the read holds the tool as it was sent: a server may have trimmed what it was given. */
export const holdsTool = ({ offer }: ToolRead, sent: ToolSays): boolean => offer?.name === sent.name.trim() && offer.text.trim() === sent.text.trim()

/** An offer as a flow's settings store it, or nothing. */
export const isOffer = (value: unknown): value is ToolSays => isObject(value) && typeof value.name === 'string' && typeof value.text === 'string'

/** The rows of a changed offer. An offer made or ended is one phrase, so its text has none. */
export function offerRows(was: ToolSays | null, became: ToolSays | null): Said[] {
  const NONE = 'None'
  const row = (setting: string, of: keyof ToolSays, short: string): Said => ({ setting, was: was?.[of] ?? NONE, became: became?.[of] ?? NONE, short })
  const kept = was !== null && became !== null
  const named = became === null ? 'the tool, no longer offered' : `the tool, ${kept ? 'renamed to' : 'offered as'} ${became.name}`
  const rows = [row('Tool for outside agents', 'name', named), row('What the tool does', 'text', kept ? 'the tool, its text changed' : '')]

  return rows.filter((one) => one.was !== one.became)
}
