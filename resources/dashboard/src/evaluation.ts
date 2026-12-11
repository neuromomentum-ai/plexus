import { EVALUATION_STATUS, VERSION_STATE } from './evaluations/names'
import { count } from './format'
import { gateSentence } from './gate'
import { progress } from './output'
import type { EvaluationDetail, EvaluationSummary, FlowSummary, VersionSummary } from './types'

export interface Verdict {
  tone: 'passed' | 'failed' | 'error' | 'running' | 'none'
  heading: string
  /** The gate in one sentence; empty when there is none to say. */
  detail: string
  /** Said after the heading and its detail, in a muted voice: what the verdict was not checked against. */
  caveat: string | null
  /** Said after the detail, in the warning's ink: the active version answers though the evaluation it follows did not pass. */
  warning: string | null
  /** The evaluation "Read the evaluation" leads to; null when there is none. */
  link: number | null
}

/** The ink each tone of a verdict is said in. */
export const TONE_INK: Readonly<Record<Verdict['tone'], string>> = {
  failed: 'text-fail-ink',
  passed: 'text-pass-ink',
  running: 'text-warn-ink',
  error: 'text-ink',
  none: 'text-muted',
}

const UNCHECKED = '(not checked against the cases, which cannot be read here)'

/** Said of the active version when the evaluation its state follows failed, after its name ("Version 4 ") or "It ". */
export const STILL_ACTIVE = 'answers now, though its latest evaluation did not pass: once retired it needs a new pass.'

const NOT_COUNTED =
  'is its latest and does not count: the cases, the plays asked for a case or a component have changed since, or it did not end as passed or failed.'

const ABANDONED = 'No result has been stored for some time.'

/**
 * A version's line, by precedence: its latest evaluation being played, or abandoned (still marked running, with no
 * result stored for some time: in an error's tone, as the evaluations list gives it); the evaluation its mark follows; a latest
 * evaluation that does not count; none at all. The engine stores 'running', 'passed', 'failed' and 'error'; a status
 * not known here reads as not passed, with the heading alone when nothing in the gate says more.
 */
export function verdict(version: Pick<VersionSummary, 'number' | 'state' | 'evaluation' | 'evaluation_checked' | 'latest_evaluation'>): Verdict {
  const { evaluation, latest_evaluation: latest } = version
  const caveat = evaluation !== null && !version.evaluation_checked ? UNCHECKED : null
  // The engine keeps a version active when the evaluation its state follows fails later (an overrule withdrawn, a new
  // play): it still answers, and only this line says that what it stands on no longer passes.
  const warning = version.state === VERSION_STATE.active && evaluation?.status === EVALUATION_STATUS.failed ? `Version ${version.number} ${STILL_ACTIVE}` : null

  if (latest !== null && latest.status === EVALUATION_STATUS.running && latest.abandoned) {
    const stands = evaluation !== null && evaluation.id !== latest.id ? ` Evaluation ${evaluation.id} stands.` : ''

    return { tone: 'error', heading: `Evaluation ${latest.id} is abandoned`, detail: `${ABANDONED}${stands}`, caveat, warning, link: latest.id }
  }

  if (latest !== null && latest.status === EVALUATION_STATUS.running) {
    const stands = evaluation !== null && evaluation.id !== latest.id ? `Until it ends, evaluation ${evaluation.id} stands.` : ''

    return { tone: 'running', heading: `Evaluation ${latest.id} is being played`, detail: stands, caveat, warning, link: latest.id }
  }

  if (evaluation !== null) {
    return { ...base(evaluation), caveat, warning, link: evaluation.id }
  }

  if (latest !== null) {
    return {
      tone: 'none',
      heading: `No evaluation of version ${version.number} counts now`,
      detail: `Evaluation ${latest.id} ${NOT_COUNTED}`,
      caveat: null,
      warning: null,
      link: latest.id,
    }
  }

  return { tone: 'none', heading: `Version ${version.number} has not been evaluated.`, detail: '', caveat: null, warning: null, link: null }
}

/** The plays whose judge's flag a person set aside, counted; never asked of none. */
export function overruledWords(overruled: number): string {
  return `${count(overruled, 'play', 'plays')} overruled`
}

/**
 * Whether a pass with `overruled` plays overruled would have passed without them, as the API weighs it (`stands`:
 * null when it cannot be weighed again). Null of no overrule, which leaves nothing to weigh.
 */
export function standsWords(overruled: number, stands: boolean | null): string | null {
  if (overruled <= 0) {
    return null
  }

  const them = overruled === 1 ? 'it' : 'them'

  if (stands === null) {
    return `Whether it would have passed without ${them} cannot be told: the flow's cases have changed since.`
  }

  return stands ? `It would have passed without ${them}.` : overruled === 1 ? 'Without it, it would not have passed.' : 'Without them it would not have passed.'
}

/**
 * The line under an evaluation's head: how many plays are overruled, and of a pass, whether it would have held without
 * them. One that did not pass is no pass to weigh. Null with no overrule.
 */
export function overruledLine(evaluation: Pick<EvaluationDetail, 'status' | 'overruled' | 'stands_without_overrules'>): string | null {
  if (evaluation.overruled <= 0) {
    return null
  }

  const counted = `${overruledWords(evaluation.overruled)}.`

  return evaluation.status === EVALUATION_STATUS.passed ? `${counted} ${standsWords(evaluation.overruled, evaluation.stands_without_overrules)}` : counted
}

function base(evaluation: EvaluationSummary): Omit<Verdict, 'caveat' | 'warning' | 'link'> {
  if (evaluation.status === EVALUATION_STATUS.running && evaluation.abandoned) {
    return { tone: 'error', heading: `Evaluation ${evaluation.id} is abandoned`, detail: ABANDONED }
  }

  if (evaluation.status === EVALUATION_STATUS.running) {
    return { tone: 'running', heading: `Evaluation ${evaluation.id} is being played`, detail: '' }
  }

  const of = `Evaluation ${evaluation.id} of version ${evaluation.version.number}`
  const gate = gateSentence(evaluation.gate, evaluation.status)
  const overruled = evaluation.overruled > 0 ? overruledWords(evaluation.overruled) : null

  // A pass that stands on overrules says so in its heading, wherever a pass is said. One that did not pass keeps its
  // heading, and says them after the gate.
  if (evaluation.status === EVALUATION_STATUS.passed) {
    return { tone: 'passed', heading: overruled === null ? `${of} passed` : `${of} passed, with ${overruled}`, detail: gate }
  }

  const detail = overruled === null ? gate : [gate, `${overruled}.`].filter((part) => part !== '').join(' ')

  if (evaluation.status === EVALUATION_STATUS.error) {
    return { tone: 'error', heading: `${of} ended in an error`, detail }
  }

  return { tone: 'failed', heading: `${of} did not pass`, detail }
}

/**
 * What a flow's card says under its active version when the evaluation that version's state follows failed, with that
 * evaluation to read: once, since the band says it of the flow's latest version, and so of an active one that is the
 * latest. Null when there is nothing to say.
 */
export function activeWarning(flow: {
  active_version: { id: number; number: number; evaluation: { id: number; status: string } | null } | null
  latest_version: { id: number } | null
}): { sentence: string; link: number } | null {
  const active = flow.active_version

  if (active === null || active.evaluation === null || active.evaluation.status !== EVALUATION_STATUS.failed || flow.latest_version?.id === active.id) {
    return null
  }

  return { sentence: `Version ${active.number} ${STILL_ACTIVE}`, link: active.evaluation.id }
}

/**
 * What a flow's band says after its heading when the newest version has no evaluation of its own: the last version
 * that has an evaluation and how its latest one ended, with the evaluation to read. Null when there is nothing to say.
 */
export function lastEvaluated(flow: {
  latest_version: Pick<VersionSummary, 'evaluation' | 'latest_evaluation'> | null
  last_evaluated: FlowSummary['last_evaluated']
}): { sentence: string; link: number } | null {
  const newest = flow.latest_version
  const last = flow.last_evaluated

  if (newest === null || newest.evaluation !== null || newest.latest_evaluation !== null || last === null) {
    return null
  }

  const heading = base(last.evaluation).heading

  return {
    sentence: `The last version with an evaluation is version ${last.version.number}: ${heading.charAt(0).toLowerCase()}${heading.slice(1)}.`,
    link: last.evaluation.id,
  }
}

/**
 * After the card's line that a component changed since the version was made, when the verdict rests on an evaluation.
 * When the change came is not known here, so it says what follows from it and nothing of when this one was played.
 */
export function changedSince(version: Pick<VersionSummary, 'components_changed' | 'evaluation'>): string | null {
  return version.components_changed === true && version.evaluation !== null
    ? 'An evaluation played before that change does not describe what would run now.'
    : null
}

/**
 * Beside "Export to a file": the file carries the evaluation the version's mark follows only when it passed (the
 * export's own rule), which is known only when it was checked against the flow's cases.
 */
export function fileWithout(version: Pick<VersionSummary, 'evaluation' | 'evaluation_checked'>): string | null {
  return version.evaluation_checked && version.evaluation?.status === EVALUATION_STATUS.passed
    ? null
    : 'The file carries no evaluation: only one that passed and still counts goes with it.'
}

/**
 * The result of an evaluation in a list: its words and the tone of its mark, with the plays overruled of a pass. A
 * status not known reads as not passed. One still marked running that stores nothing is Abandoned, in an error's tone:
 * it is no longer being played.
 */
export function resultWords(status: string, abandoned = false, overruled = 0): { words: string; tone: Verdict['tone'] } {
  if (status === EVALUATION_STATUS.running && abandoned) {
    return { words: 'Abandoned', tone: 'error' }
  }

  switch (status) {
    case EVALUATION_STATUS.passed:
      return { words: overruled > 0 ? `Passed, with ${overruled.toLocaleString('en-US')} overruled` : 'Passed', tone: 'passed' }
    case EVALUATION_STATUS.error:
      return { words: 'Error', tone: 'error' }
    case EVALUATION_STATUS.running:
      return { words: 'Being played', tone: 'running' }
    default:
      return { words: 'Not passed', tone: 'failed' }
  }
}

/** While an evaluation is being played: the plays stored, of those due when that is known. */
export function progressLine(evaluation: Pick<EvaluationDetail, 'results' | 'due'>): string {
  return `Being played: ${progress(evaluation.results, evaluation.due)}.`
}

/**
 * Millionths of a dollar as the server reads a stored cost: the digits past the sixth are let go. Null for a cost not
 * written as a plain non-negative decimal, or none at all: what it is, is not known here, and nothing is guessed.
 */
function micros(usd: string | null): number | null {
  const parts = usd === null ? null : /^(\d+)(?:\.(\d{1,6})\d*)?$/.exec(usd)

  if (parts === null) {
    return null
  }

  return Number(parts[1]) * 1_000_000 + Number((parts[2] ?? '').padEnd(6, '0'))
}

/** What an evaluation has spent, to the nearest cent in whole numbers, as a replay's `limit.spent` is rounded; null when unknown. */
function cents(usd: string | null): string | null {
  const read = micros(usd)

  if (read === null) {
    return null
  }

  const amount = Math.floor((read + 5_000) / 10_000)

  return `${Math.floor(amount / 100)}.${String(amount % 100).padStart(2, '0')}`
}

/**
 * What an evaluation has spent, of its limit when it has one; "at least" when some calls had no price to count. Null
 * when the cost cannot be read: the page then says no amount of its own. A cost under its limit that rounds up to it is
 * "just under" it: said as the limit's own figure, it would read as a limit reached while a play is still being played.
 */
export function spentLine(evaluation: Pick<EvaluationSummary, 'cost_usd' | 'cost_partial' | 'limit_usd'>): string | null {
  const amount = cents(evaluation.cost_usd)

  if (amount === null) {
    return null
  }

  const of = evaluation.limit_usd === null ? '' : ` of ${evaluation.limit_usd}`
  const cost = micros(evaluation.cost_usd)
  const limit = micros(evaluation.limit_usd)
  const under = cost !== null && limit !== null && cost < limit && amount === cents(evaluation.limit_usd)

  if (under) {
    return evaluation.cost_partial
      ? `Spent just under ${amount}${of} USD, and more: some calls have no price.`
      : `Spent just under ${amount}${of} USD.`
  }

  return evaluation.cost_partial ? `Spent at least ${amount}${of} USD: some calls have no price.` : `Spent ${amount}${of} USD.`
}

/** Why an evaluation ended, when that was said; for one still marked running that stores nothing, that it is abandoned. */
export function endedLine(evaluation: Pick<EvaluationSummary, 'status' | 'ended_because' | 'abandoned'>): string | null {
  if (evaluation.ended_because !== null) {
    return evaluation.ended_because
  }

  return evaluation.status === EVALUATION_STATUS.running && evaluation.abandoned ? 'It is abandoned: no result has been stored for some time.' : null
}

/**
 * Whether the page's status line may still say what it said of a replay ('replayed': it is being played again), a
 * stop ('stopped': its reason), an end the page's own read found ('ended') or an abandonment it found ('abandoned'),
 * given the evaluation as now read: a line that no longer holds is emptied, so a screen reader that comes back to it
 * does not hear a state the evaluation has left.
 */
export function stillSaid(
  spoke: 'replayed' | 'stopped' | 'ended' | 'abandoned',
  evaluation: Pick<EvaluationSummary, 'status' | 'abandoned'>,
): boolean {
  switch (spoke) {
    case 'replayed':
      return evaluation.status === EVALUATION_STATUS.running && !evaluation.abandoned
    case 'abandoned':
      return evaluation.status === EVALUATION_STATUS.running && evaluation.abandoned
    default:
      return evaluation.status !== EVALUATION_STATUS.running
  }
}

/**
 * What the page says to a screen reader when its own read finds that an evaluation it saw being played has ended, or
 * has become abandoned: null for a read of another evaluation, of one that was not running, of one still being played,
 * or of one already abandoned.
 */
export function endWords(
  before: Pick<EvaluationSummary, 'id' | 'status' | 'abandoned'> | null,
  now: Pick<EvaluationSummary, 'id' | 'status' | 'abandoned'> | null,
): { words: string; of: 'ended' | 'abandoned' } | null {
  if (before === null || now === null || before.id !== now.id || before.status !== EVALUATION_STATUS.running) {
    return null
  }

  switch (now.status) {
    case EVALUATION_STATUS.running:
      return now.abandoned && !before.abandoned
        ? { words: `Evaluation ${now.id} is abandoned: no result has been stored for some time.`, of: 'abandoned' }
        : null
    case EVALUATION_STATUS.passed:
      return { words: `Evaluation ${now.id} ended: it passed.`, of: 'ended' }
    case EVALUATION_STATUS.error:
      return { words: `Evaluation ${now.id} ended in an error.`, of: 'ended' }
    default:
      return { words: `Evaluation ${now.id} ended: it did not pass.`, of: 'ended' }
  }
}

/** What two reads of an ended evaluation are compared on: the results stored and the cost. */
export type Figures = Pick<EvaluationDetail, 'results' | 'cost_usd'>

/**
 * The reads always made after the one that saw an evaluation being played end as an error: a play takes up to some
 * 11 seconds, and the end may fall anywhere in the page's 10-second timer, so fewer could all come before it is stored.
 */
const LEAST_READS = 3

/** The reads at most made after the one that saw the end. */
const MOST_READS = 5

/**
 * Whether the page reads again an evaluation it saw end as an error while it was being played: a play in flight at the
 * end is still stored after it, with its cost, so the read that saw the end may be short of it. `last` is the newest
 * read, `previous` the one before it since the end (null for the read that saw the end), and `more` how many reads
 * were made after that one. It makes three more reads, then reads on until two reads in a row agree, five at most.
 */
export function readsOn(last: Figures, previous: Figures | null, more: number): boolean {
  if (more < LEAST_READS) {
    return true
  }

  if (more >= MOST_READS) {
    return false
  }

  return previous === null || previous.results !== last.results || previous.cost_usd !== last.cost_usd
}

/** What a banner and a dialog say of an evaluation that lacks no play: it is settled, not replayed. */
export const STORED = 'Every play is stored: nothing is played and nothing is spent.'

/** How long the stop dialog waits for the answer of its request: a server that gives none is given up on after it. */
export const STOP_LIMIT_MS = 30_000

/**
 * Whether the evaluation lacks no play but did not end as its plays would: an error stopped during its very last play,
 * or one abandoned. A replay of it plays nothing and settles it by its gate. `missing` of null is not known, not none.
 */
export function settles(evaluation: Pick<EvaluationDetail, 'status' | 'abandoned' | 'missing'>): boolean {
  return evaluation.missing === 0 && (evaluation.status === EVALUATION_STATUS.error || (evaluation.status === EVALUATION_STATUS.running && evaluation.abandoned))
}

/** The plays an evaluation lacks; null when it lacks none, or when that is not known. */
export function missingLine(evaluation: Pick<EvaluationDetail, 'missing'>): string | null {
  const missing = evaluation.missing

  if (missing === null || missing <= 0) {
    return null
  }

  return missing === 1 ? '1 play is missing.' : `${missing.toLocaleString('en-US')} plays are missing.`
}
