import type { CaseTried } from '../types'
import { APPROVALS } from './approvals'
import { SUBFLOWS } from './subflows'
import { isObject, list, sentence } from '../plain'
import { DELETE_UNANSWERED, endedWords, faultsOf, gotNoAnswer, isSessionEnded, messageOf, stampOf, writeRefusal } from '../api'

/**
 * What the dashboard says of a flow's cases while one who may change them saves, deletes or tries a case or the set's
 * fields: the server's sentences by the place they are of, the words of each refusal, and each tried example as the
 * page draws it. The server holds every rule; the page says what it answered.
 */

export const CASE_WORDS = {
  stale: 'The cases of this flow have been changed since the page read them: read them again.',
  notAllowed: 'You may not change the cases of a flow.',
  readRefused: "Reading a flow's cases needs a permission you do not have.",
  caseProblems: 'The case has problems.',
  setProblems: 'The set has problems.',
  rereadFailed: 'The cases could not be read again: try once more, or reload the page.',
  tryFailed: 'The checks could not be tried.',
  tryEnded: endedWords('try the checks'),
}

type Kind = 'case' | 'set'

export interface SaveOutcome {
  saved: boolean
  stamp: string | null
  /** The refusal of a change made from cases another changed; the page reads them again. */
  stale: boolean
  /** No answer came: the change may have been made. */
  lost: boolean
  alert: string | null
  /** The server's sentences, whole, by place: `id`, `group`, `turns.0`, `checks.1.phrases`, `good.2`, `runs`, `groups.name.kind`, `judge.model`, `set`. */
  fields: Record<string, string[]>
}

export function saveOutcome(kind: Kind, status: number, body: unknown, does: 'save' | 'delete' = 'save'): SaveOutcome {
  const refused = (alert: string, extra: Partial<SaveOutcome> = {}): SaveOutcome => ({ saved: false, stamp: null, stale: false, lost: false, alert, fields: {}, ...extra })
  const noun = kind === 'case' ? 'case' : 'set'

  if (status === 200) {
    return { saved: true, stamp: stampOf(body), stale: false, lost: false, alert: null, fields: {} }
  }

  if (status === 422) {
    return refused(messageOf(body) ?? (kind === 'case' ? CASE_WORDS.caseProblems : CASE_WORDS.setProblems), { fields: faultsOf(body) })
  }

  const alert = writeRefusal(status, {
    forbidden: CASE_WORDS.notAllowed,
    ended: endedWords(`save the ${noun}`),
    gone: messageOf(body) ?? `The ${noun} is no longer here.`,
    stale: CASE_WORDS.stale,
    failed: `The ${noun} could not be saved.`,
    lost: does === 'delete' ? DELETE_UNANSWERED : `No answer came: the ${noun} may have been saved. Look at the flow's cases before saving it again.`,
  })

  return refused(alert, { stale: status === 409, lost: gotNoAnswer(status) })
}

/** How an example did, as the legend of its fieldset says it: a bad one that fails does what it should. */
export const exampleLegend = (kind: 'good' | 'bad', does: boolean): string => (kind === 'good' ? (does ? 'Passes its checks' : 'Fails its checks') : does ? 'Fails its checks, as it should' : 'Passes its checks')

export interface TriedExample {
  does: boolean
  legend: string
  /** The checks' reason, under the example's text; null when there is none to give. */
  why: string | null
}

export interface TryOutcome {
  /** The case is sound and every example does what it should. */
  ok: boolean
  alert: string | null
  /** The `role="status"` line: how many examples do what they should; null when none was played. */
  line: string | null
  fields: Record<string, string[]>
  /** By the example's key in the form, `good.0`, `bad.1`. */
  examples: Record<string, TriedExample>
}

const tryRefused = (alert: string): TryOutcome => ({ ok: false, alert, line: null, fields: {}, examples: {} })

function triedLine(played: CaseTried[]): string | null {
  const done = played.filter((one) => one.does).length

  if (played.length === 0) {
    return null
  }

  if (played.length === 1) {
    return `Tried just now: its one example ${done === 1 ? 'does' : 'does not do'} what it should.`
  }

  return done === played.length ? `Tried just now: all ${played.length} examples do what they should.` : `Tried just now: ${done} of ${played.length} examples do what they should.`
}

/**
 * What an answer of a try means. A try keeps an example's failure in `examples`; a write's 422 puts it in `problems`
 * under `good`/`bad`, and both are said by place.
 */
export function tryOutcome(status: number, body: unknown): TryOutcome {
  if (status === 422) {
    return { ...tryRefused(messageOf(body) ?? CASE_WORDS.caseProblems), fields: faultsOf(body) }
  }

  if (status === 403) {
    return tryRefused(CASE_WORDS.readRefused)
  }

  if (isSessionEnded(status)) {
    return tryRefused(CASE_WORDS.tryEnded)
  }

  if (status !== 200 || !isObject(body)) {
    return tryRefused(CASE_WORDS.tryFailed)
  }

  const played = list(body.examples).filter(
    (one): one is CaseTried => isObject(one) && (one.kind === 'good' || one.kind === 'bad') && typeof one.index === 'number' && typeof one.does === 'boolean',
  )
  const fields = faultsOf(body)

  return {
    ok: body.ok === true,
    alert: Object.keys(fields).length > 0 ? CASE_WORDS.caseProblems : null,
    line: triedLine(played),
    fields,
    examples: Object.fromEntries(
      played.map((one) => [`${one.kind}.${one.index}`, { does: one.does, legend: exampleLegend(one.kind, one.does), why: sentence(one.why) }]),
    ),
  }
}

/**
 * A try after an edit at `path`: its line and its examples' marks were played with the turns, checks and examples as they
 * were, so an edit of any of them takes them away; what it said by field stays, each field losing its own as it is typed in.
 */
export function untried(tried: TryOutcome | null, path: string): TryOutcome | null {
  if (tried === null || !/^(turns|checks|good|bad)(\.|$)/.test(path)) {
    return tried
  }

  return { ...tried, ok: false, line: null, examples: {} }
}

/**
 * What a case's form and the set's form have said by field, forgotten: `forget` drops, from the last save's outcome and the last
 * try, each field `keep` does not keep; `moved` drops a row's and those after it, which a removal moves, and the try's marks.
 */
export function forgetSaid<Outcome>(
  outcome: { value: Outcome | null },
  tried: { value: TryOutcome | null },
  fieldsOf: (outcome: Outcome) => Record<string, string[]>,
  withFields: (outcome: Outcome, fields: Record<string, string[]>) => Outcome,
): { forget: (keep: (path: string) => boolean) => void; moved: (prefix: string) => void } {
  function forget(keep: (path: string) => boolean): void {
    const kept = (given: Record<string, string[]>) => Object.fromEntries(Object.entries(given).filter(([path]) => keep(path)))

    if (outcome.value !== null) {
      outcome.value = withFields(outcome.value, kept(fieldsOf(outcome.value)))
    }

    if (tried.value !== null) {
      tried.value = { ...tried.value, fields: kept(tried.value.fields) }
    }
  }

  function moved(prefix: string): void {
    forget((server) => server !== prefix && !server.startsWith(`${prefix}.`))
    tried.value = untried(tried.value, prefix)
  }

  return { forget, moved }
}

/**
 * What the form says after "Read them again": nothing once the cases are read anew, since the form starts again from
 * them and their stamp; a read that failed says so and keeps the refusal, its button and the stamp it was made from.
 */
export function afterReadAgain(outcome: SaveOutcome, read: boolean): SaveOutcome | null {
  return read ? null : { ...outcome, alert: CASE_WORDS.rereadFailed }
}

const RANK = ['id', 'group', 'turns', 'approvals', 'subflows', 'checks', 'good', 'bad', 'runs', 'groups', 'judge', 'set']

const ordinal = (index: string): number => Number(index) + 1

/** The words of a check's option the form draws by a label, by the check's place and the option's key; null where it has none. */
export type OptionLabel = (at: number, key: string) => string | null

function labelOf(path: string, optionLabel: OptionLabel): string {
  const [head = '', second = '', third = ''] = path.split('.')

  switch (head) {
    case 'id':
      return 'Its id'
    case 'group':
      return 'Its group'
    case 'turns':
      return `Turn ${ordinal(second)}`
    case 'approvals':
      return third === '' ? APPROVALS.heading : APPROVALS.place(ordinal(third), second)
    case 'subflows':
      return third === '' ? SUBFLOWS.heading : SUBFLOWS.place(ordinal(third), second)
    case 'checks':
      return third === '' || third === 'use' ? `Check ${ordinal(second)}` : `Check ${ordinal(second)}, ${optionLabel(Number(second), third) ?? third}`
    case 'good':
    case 'bad':
      return `${head === 'good' ? 'Good' : 'Bad'} example ${ordinal(second)}${third === '' ? '' : `, ${third}`}`
    case 'runs':
      return 'Runs'
    case 'groups':
      return `Group ${path.split('.').slice(1, -1).join('.') || second}, ${path.split('.').slice(-1)[0]}`
    case 'judge':
      return second === '' ? 'The judge' : `The judge, ${second}`
    case 'set':
      return 'The set'
    default:
      return path
  }
}

/** A sentence of the rules as the page says it under its field: without the case's name it begins with, and an example's failure in the page's own words. */
function sayFault(path: string, sentence: string): string {
  // A fault about another case of the set (under `set`) keeps the case's id, which says which case is meant.
  const plain = path === 'set' || path === 'stamp' ? sentence : sentence.replace(/^[A-Za-z0-9][A-Za-z0-9._-]*: /, '')

  if (/^bad example \d+ passes its checks$/.test(plain)) {
    return 'passes its checks, so it proves nothing.'
  }

  return plain.replace(/^good example \d+ fails: /, 'fails its checks: ')
}

export interface RefusalItem {
  path: string
  label: string
  text: string
}

/** The refused save's faults as a list: each with the field it links to, in the order of the form. */
export function refusalList(fields: Record<string, string[]>, optionLabel: OptionLabel = () => null): RefusalItem[] {
  const rank = (path: string): number => {
    const found = RANK.indexOf(path.split('.')[0] ?? '')

    return found === -1 ? RANK.length : found
  }

  return Object.entries(fields)
    .sort(([a], [b]) => rank(a) - rank(b) || a.localeCompare(b, 'en', { numeric: true }))
    .flatMap(([path, sentences]) => sentences.map((sentence) => ({ path, label: labelOf(path, optionLabel), text: sayFault(path, sentence) })))
}
