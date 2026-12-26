import { count, figure } from '../format'
import { type CallLine, flowLink } from '../graph/calls'
import { compare } from '../plain'
import type { ActivatedVersion, Callers, NodeCall } from '../types'
import { VERSION_STATE } from '../evaluations/names'

/**
 * What the pages of a flow's versions say of flows that call flows: which version of another flow a version calls, and
 * which versions of other flows call this one.
 */

/** A version that is pinned and no longer stored, which has no number to be named by. */
export const GONE = 'that is no longer stored'

/** The line of one called flow; null where the version called cannot be named and no other is active there. */
function callsLine(call: NodeCall, active: boolean): CallLine | null {
  if (call.flow === null) {
    return null
  }

  const name = flowLink(call.flow)

  if (call.behind && call.active !== null) {
    const called = call.version?.number ?? null
    const goesOn = active && called !== null ? ` It goes on calling version ${called} until a new version of this flow is drafted and evaluated.` : ''

    return {
      parts: [
        called === null ? 'It calls a version of ' : `It calls version ${called} of `,
        name,
        `${called === null ? ` ${GONE}` : ''}, and version ${call.active.number} is active there now.${goesOn}`,
      ],
      warns: true,
    }
  }

  return call.version === null ? null : { parts: ['It calls ', name, `, version ${call.version.number}.`], warns: false }
}

/** What a version's card says of the flows it calls: a line a flow, however many nodes call it, in the order of their names. */
export function callsLines(version: { state: string; calls?: NodeCall[] }): CallLine[] {
  const byFlow = new Map((version.calls ?? []).map((call) => [call.flow?.slug, call]))

  return [...byFlow.values()]
    .sort((a, b) => compare(a.flow?.name ?? '', b.flow?.name ?? ''))
    .map((call) => callsLine(call, version.state === VERSION_STATE.active))
    .filter((line) => line !== null)
}

/** Whether another version is active now in a flow the version calls. */
export const callsBehind = (calls: NodeCall[] | undefined): boolean => (calls ?? []).some((call) => call.behind)

export const DRAFT_WITH_ACTIVE = 'Draft with the version active now'

/** What the page of the version the press made says of it. */
export function draftedWithCallsWords(number: number, from: number): string {
  return `Version ${number} is version ${from} with the versions it calls as they are now.`
}

/**
 * What the dialog that activates version `activating` says of the versions of other flows that call this flow: a line
 * each of those the answer names, how many more there are, and what they call after it. `retiring` is the version that
 * answers now, or null. Null where no version calls the flow.
 */
export function callersLines(
  callers: Callers | null | undefined,
  activating: number,
  retiring: number | null,
): { heading: string; lines: string[]; more: string | null; after: string } | null {
  if (callers === null || callers === undefined || callers.versions === 0) {
    return null
  }

  const retired = retiring === null ? '' : `: version ${retiring} is retired here and still runs where it is called`

  return {
    heading: `${count(callers.versions, 'version')} of ${count(callers.flows, 'other flow')} ${callers.versions === 1 ? 'calls' : 'call'} a version of this flow:`,
    lines: callers.shown.map(
      ({ flow, number, state, calls }) => `${flow.name}: its ${state} version ${number} calls ${calls === null ? `a version ${GONE}` : `version ${calls}`}`,
    ),
    more: callers.more > 0 ? `and ${figure(callers.more)} more.` : null,
    after: `An active version goes on calling the version it names${retired}. A passed version that calls another version than ${activating} can no longer be activated. To call version ${activating}, a flow whose version calls another one needs a new version, drafted and evaluated.`,
  }
}

/**
 * What the page says under an activation of the callers that go on calling another version than the one now active: how
 * many active ones do, and how many passed ones can no longer be activated. Null where there is neither.
 */
export function afterActivation(callers: ActivatedVersion['callers']): string | null {
  const { active, passed, later } = callers ?? { active: 0, passed: 0, later: false }
  const goOn = `${active === 1 ? '1 active version of another flow goes' : `${figure(active)} active versions of other flows go`} on calling ${later ? 'another' : 'an earlier'} version.`
  const said = [...(active > 0 ? [goOn] : []), ...(passed > 0 ? [`${count(passed, 'passed version')} can no longer be activated.`] : [])]

  return said.length === 0 ? null : said.join(' ')
}
