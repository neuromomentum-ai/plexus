import { endedWords } from '../api'
import { count, duration } from '../format'
import { isObject } from '../plain'
import { joined, type OptionLine } from '../skills/words'
import { valueWords } from '../values/entryWords'
import type { StepToolCall, ToolArgument, ToolDetail, ToolLimitValues } from './types'

/** What the dashboard says of the application's tools and of what stands over their calls. */

export const TOOLS = {
  heading: 'Tools',
  lead: 'Every tool a flow can use. An agent step is given tools by name and calls them as it sees fit, and a tool step calls one.',
  changes: 'Changes',
  own: "This application's tools",
  ownLead: "Registered in the application's code. What a tool does is the code's. Its limits are set here.",
  none: 'None registered.',
  readOnly: 'You may read the tools; changing them is for one the configurePlexus gate allows.',
  edit: 'Edit',
  editNamed: (tool: string): string => `Edit ${tool}`,
  readAgain: 'Read them again',
  unmigrated: 'The limits of tools need tables that are not in this database yet. Run php artisan migrate.',
} as const

/** The words of the window of a tool's limits, and what a save of them came to. */
export const LIMITS = {
  heading: (tool: string): string => `The limits of ${tool}`,
  lead: "What stands over every call of this tool, in every flow. What the tool does is the code's.",
  calls: 'The most calls in one run',
  callsHelp: 'Counted over the whole run. A call past it is not made: an agent is told so and goes on, a tool step fails. Empty: no limit of its own.',
  callsFault: 'Type a whole number from 1, or leave it empty.',
  usd: 'A call counts as, USD',
  usdHelp: "Added to the run's cost at each call, so that budgets hold for it. Plexus does not see what a call costs outside: type what it costs you. Empty: nothing.",
  usdFault: 'Type a number from 0, or leave it empty.',
  evaluated: 'Call it in evaluations',
  evaluatedOn: 'Take the tick off for a tool that should not act while a flow is evaluated. Its step is then given a text you type here.',
  evaluatedOff: 'Off: an evaluation does not call the tool, and nothing is counted as spent.',
  instead: 'The text its step is given instead',
  insteadHelp: "An agent reads it as the tool's answer. A tool step gives it as its result.",
  insteadFault: 'Type the text its step is given while the tool is not called.',
  cancel: 'Cancel',
  save: 'Save the limits',
  saved: (tool: string): string => `The limits of ${tool} are saved.`,
  stale: 'The limits of this tool have been changed since the page read them: read them again.',
  unmigrated: TOOLS.unmigrated,
  problems: 'The limits have problems.',
  notAllowed: 'You may not change the limits of a tool.',
  sessionEnded: endedWords('save the limits'),
  gone: 'This application has no such tool.',
  failed: 'The limits could not be saved.',
  unanswered: 'No answer came: the limits may have been saved. Reload the page before saving them again.',
  rereadFailed: 'The limits could not be read again: try once more, or reload the page.',
} as const

export const NO_LIMIT = 'No limit of its own.'

/** A call's price as it was typed, with its unit. */
export const pricedWords = (usd: string | number): string => `counted as ${Number(usd)} USD`

/** Each limit set, in words; none where nothing is. */
export function limitParts(limits: ToolLimitValues | null): string[] {
  if (limits === null) {
    return []
  }

  return [
    ...(limits.most_calls === null ? [] : [`At most ${count(limits.most_calls, 'call')} a run`]),
    ...(limits.call_usd === null ? [] : [`${pricedWords(limits.call_usd)} a call`]),
    ...(limits.evaluated ? [] : ['not called in evaluations']),
  ]
}

/** The limits on one line; null where none is set. */
export function limitsLine(limits: ToolLimitValues | null): string | null {
  const parts = limitParts(limits)

  return parts.length === 0 ? null : parts.join(' · ')
}

/** What is said under a tool: what it does, then its limits, each null where there is nothing to say. */
export function toolSaid(detail: Pick<ToolDetail, 'description' | 'limits'> | null): { does: string | null; limits: string | null } {
  return { does: detail === null || detail.description === '' ? null : detail.description, limits: detail === null ? null : limitsLine(detail.limits) }
}

/** What an agent's form says under a tool offered, as the lines of a tick; nothing of one that is not registered. */
export function toolOptionLines(detail: Pick<ToolDetail, 'description' | 'limits'> | null): OptionLine[] {
  const { does, limits } = toolSaid(detail)
  const line = (words: string | null, clamp: boolean): OptionLine[] => (words === null ? [] : [{ parts: [words], warn: false, link: false, clamp }])

  return [...line(does, true), ...line(limits, false)]
}

/** What a tool takes and gives, by the names of its arguments; null is a schema that could not be read. */
export function takesWords(named: readonly Pick<ToolArgument, 'name'>[] | null): string {
  const takes = named === null ? 'What it takes cannot be read here.' : `Takes ${named.length === 0 ? 'nothing' : joined(named.map((one) => one.name))}.`

  return `${takes} Gives a text.`
}

const limitsOf = (value: unknown): ToolLimitValues | null => (isObject(value) ? { most_calls: null, call_usd: null, evaluated: true, instead: null, ...(value as Partial<ToolLimitValues>) } : null)

/** One side of a change of a tool's limits, with the text a step is given while the tool is not called. */
function changeSide(value: unknown): string {
  const limits = limitsOf(value)
  const line = limitsLine(limits) ?? NO_LIMIT

  return limits !== null && !limits.evaluated && limits.instead !== null ? `${line}, given: ${limits.instead}` : line
}

/** What a change of a tool's limits was and became. */
export const toolChangeWords = (before: unknown, after: unknown): { was: string; became: string } => ({ was: changeSide(before), became: changeSide(after) })

/** What a run says of the calls of its steps. */
export const CALLS = {
  heading: 'Tools it called',
  notCalled: 'not called',
  failed: 'The tool failed. The model was told so and went on.',
  silent: 'It gave no result: the tool was not run, or it failed.',
  limited: (most: number): string => `Not called: this tool may be called at most ${most === 1 ? 'once' : `${most} times`} in a run. The model was told so and went on.`,
  unread: 'Not called: the limits of this tool could not be read. The model was told so and went on.',
  answered: 'Not called in this evaluation. The step was given this text instead:',
  stepAnswered: 'Not called in this evaluation. The step was given the text set for the tool on the page Tools.',
} as const

/** What stands beside the name of a call: how long it took and its price, or that it was not made. */
export function callAside(call: StepToolCall): string {
  return call.refused !== null ? CALLS.notCalled : [duration(call.duration_ms), call.cost_usd === null ? '' : pricedWords(call.cost_usd)].filter((part) => part !== '').join(' · ')
}

/** Whether nothing is known of a call but that the model asked for it: no result, and no time it took. */
export const isSilent = (call: StepToolCall): boolean => call.refused === null && !call.failed && call.result === null && call.duration_ms === null

/** What is said of a call that failed or was not made; null of any other. */
export function callNote(call: StepToolCall): string | null {
  if (call.refused === 'evaluation') {
    return CALLS.answered
  }

  if (isSilent(call)) {
    return CALLS.silent
  }

  if (call.refused === 'unread') {
    return CALLS.unread
  }

  return call.refused === 'limit' ? CALLS.limited(call.most_calls ?? 1) : call.failed ? CALLS.failed : null
}

/** What a call was given, on one line; null for nothing. */
export function callArguments(given: StepToolCall['arguments']): string | null {
  const parts = Object.entries(given ?? {}).map(([name, value]) => `${name}: ${valueWords(value)}`)

  return parts.length === 0 ? null : parts.join(' · ')
}
