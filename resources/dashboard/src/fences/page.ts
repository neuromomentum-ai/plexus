import { chainSum, date, leastSpent } from '../format'
import type { Change, Fences, SpendPartial } from '../types'
import { FENCE_WORDS } from './form'
import { REASON_LABELS, recentLine } from './words'
import type { ChangeLine } from '../components/LastChanges.vue'
import { capital, oneShot, uncapital } from '../plain'

/** What the pages of a flow's fences say: the box on the flow's page, the form and the changes of its settings. */
export const FENCES = {
  heading: 'Its fences',
  lead: 'What stands before each run of this flow: how many may be asked for, what may be spent, when it rests. A change here holds at once, for every run asked for after it, with no new version.',
  console: 'They are changed with php artisan plexus:settings.',
  edit: 'Edit the fences',
  limits: 'Limits',
  budget: 'Budget',
  breakerAndTime: 'Breaker and time',
  refused: 'What a refused run answers',
  all: 'All changes of its settings',
  today: 'Today',
  thisMonth: 'This month',
  priced: 'What was priced, so at least what the provider billed.',
  noLimit: 'No limit: no caller or thread is counted.',
  noBudget: 'No budget: nothing it spends is counted against a budget.',
  noBreaker: "No breaker: it never rests for its provider's failures.",
  noTime: 'No time limit: a run on a thread may take as long as it takes.',
  setRight: 'Set them right in the form, or with php artisan plexus:settings.',
  noChange: 'No change of its settings is recorded.',
  unread: 'Its fences could not be read.',
  saved: 'The fences are saved.',

  formHeading: (name: string): string => `The fences of ${name}`,
  formLead:
    "Saved together, and held at once by every run asked for after the save, with no new version. They decide which runs are played and paid for. The times are set in their own form, on the flow's page.",
  breadcrumb: 'The fences',
  limitsHelp:
    'Each counts the runs one caller or one thread started in the last hours given, and refuses the next once the most is reached. Leave the tag empty to count every run.',
  limit: (number: number): string => `Limit ${number}`,
  name: 'Name',
  by: 'Counts by',
  tag: 'Of runs tagged',
  max: 'At most',
  perHours: 'In hours',
  remove: 'Remove',
  removeLabel: (name: string): string => `Remove the limit ${name}`,
  removeUnnamed: (number: number): string => `Remove limit ${number}`,
  add: 'Add a limit',
  budgetOn: "This flow has a budget: once a day's or a month's spend reaches it, every run is refused until the next day or month (UTC).",
  day: 'A day',
  month: 'A month',
  currency: 'In the currency',
  usdRate: 'One dollar buys',
  spentSoFar: (day: number, month: number, currency: string, partial: SpendPartial = { day: false, month: false }): string =>
    `Spent so far: ${leastSpent(partial.day).least}${day.toFixed(2)} ${currency} today, ${leastSpent(partial.month).least}${month.toFixed(2)} ${currency} this month${leastSpent(partial.day || partial.month).why}.`,
  unpriced: "Every model the flow's active version calls must have a price, or each run is refused as unpriced.",
  chainBudget: 'A chain it begins may spend, in US dollars',
  chainHelp: (applications: number | null): string =>
    `What a run of this flow and every run it starts, directly or through other runs, may spend together, the first run included. In US dollars, as a run's cost is kept: the flows of one chain may have budgets in different currencies. Once it is spent, a start that would join the chain is refused. ${applications === null ? 'Empty: no chain budget.' : `Empty: the ${chainSum(applications)} USD the application sets for every flow (plexus.chain.budget).`}`,
  noChainBudget: 'No chain budget: a chain it begins is bounded by its depth alone.',
  breakerOn: 'Rest the flow when its provider keeps failing',
  failures: 'Failures',
  window: 'Within minutes',
  rest: 'Rest for minutes',
  time: 'A run may take, seconds',
  timeHelp: 'The time holds for a run on a thread, each turn an evaluation plays, and a queued run. Empty: no time limit.',
  wordsHelp: 'The text a refused run gives as its answer, for each reason. Empty: an empty text.',
  save: 'Save the fences',
  saving: 'Saving…',
  cancel: 'Cancel',
  notSaved: 'The fences were not saved',
  setThese: 'Nothing was changed. Set these right and save again:',
  applicationSays: 'The application says:',
  readAgain: 'Read them again',
  leaveQuestion: 'Leave without saving? Your changes to the fences are not stored.',

  historyHeading: (name: string): string => `Changes of the settings of ${name}`,
  historyBreadcrumb: 'Changes of its settings',
  historyLead:
    "Every save of the flow's settings, newest first: its fences and its times, from this page, the console or the application's code. Each says who saved, and what each setting was and became.",
  setting: 'Setting',
  was: 'Was',
  became: 'Became',
  older: 'Older changes',
  newer: 'Newer changes',
} as const

/** The chain budget's line on a flow's page, its sum apart for the bold: the flow's own, else the application's default, else none. */
export function chainLine(settings: Fences, chainDefault: number | null): { before: string; strong: string | null; after: string } {
  // A stored value that is no number above 0 counts as none, as the engine counts it.
  const own = typeof settings.chain_budget === 'number' && settings.chain_budget > 0 ? settings.chain_budget : null
  const bound = own ?? chainDefault

  return bound === null
    ? { before: FENCES.noChainBudget, strong: null, after: '' }
    : { before: 'A chain it begins may spend ', strong: `${chainSum(bound)} USD`, after: own === null ? ", the application's default." : '.' }
}

/** What the page of changes says when its page holds none: none recorded, or, past the last page, none on this one. */
export function noChangeWords(page: number): string {
  return page > 1 ? 'This page holds no change: the changes end on an earlier page.' : FENCES.noChange
}

/**
 * The refusal's own sentence, said above the list of faults: not that the fences have problems or that the application refused
 * them while the list says what, nor once the last field it named is typed in again, which a live alert would announce
 * anew. `listed` is what the list holds now, `listedAtSave` what it held when the answer came.
 */
export function refusalLine(alert: string | null, listed: number, listedAtSave: number): string | null {
  const general = alert === FENCE_WORDS.problems || alert === FENCE_WORDS.application

  return general && (listed > 0 || listedAtSave > 0) ? null : alert
}

/** The line under the changes: the long sentence while "Older changes" stands below, and without that link the short one. */
export function footerWords(older: boolean): string {
  return older ? 'Fifty to a page, with "Older changes" below. A change is kept as long as the flow is.' : 'Fifty to a page. A change is kept as long as the flow is.'
}

const THROUGH: Record<string, { who: string; how: string }> = {
  dashboard: { who: 'the dashboard', how: 'in the dashboard' },
  console: { who: 'the console', how: 'from the console' },
  code: { who: "the application's code", how: "from the application's code" },
}

const through = (via: string) => THROUGH[via] ?? THROUGH.code!

/** When and by whom, before a change's line in the box: the time without its zone, then the one named or the way it came. */
export function whenWho(change: Pick<Change, 'at' | 'actor' | 'via'>): string {
  const when = date(change.at).replace(/ UTC$/, '')
  const who = change.actor ?? through(change.via).who

  return when === '' ? `${who}:` : `${when}, ${who}:`
}

/** The lines of "Its last changes" over these changes of the settings, their money in `currency`. */
export const fenceLines = (changes: Change[], currency: string): ChangeLine[] =>
  changes.map((change) => ({ key: change.id, who: whenWho(change), said: recentLine(change, currency) }))

/** By whom and through what, under a change's time on the page of changes. */
export function byWords(change: Pick<Change, 'at' | 'actor' | 'via'>): string {
  return `by ${change.actor ?? 'nobody named'}, ${through(change.via).how}`
}

/** The breaker's mark: whether it rests now, and until when by the clock of UTC, with the day when it is not today's. */
export function restingWords(until: string | null, now: Date = new Date()): { resting: boolean; text: string } {
  const at = until === null ? null : new Date(until)

  if (at === null || Number.isNaN(at.getTime())) {
    return { resting: false, text: 'Not resting' }
  }

  const sameDay = at.toISOString().slice(0, 10) === now.toISOString().slice(0, 10)

  return { resting: true, text: `Resting until ${sameDay ? date(until).replace(/^.*, /, '') : date(until)}` }
}

/**
 * What a budget bar says: the spend (at least that when a call has no price), the whole percent spent, rounded down so it
 * never says more than was spent, and why it is at least. The float's error is rounded off at six places first.
 */
export function spentOf(spent: number, limit: unknown, currency: string, partial = false): { spent: string; of: string; share: number; why: string } {
  const number = typeof limit === 'number' && Number.isFinite(limit) ? limit : null
  const percent = number === null || number <= 0 ? 0 : (spent / number) * 100
  const { least, why } = leastSpent(partial)

  return {
    spent: `${least}${spent.toFixed(2)}`,
    of: `${number === null ? String(limit ?? '') : number.toFixed(2)} ${currency}`,
    share: Math.min(100, partial ? Math.floor(Number(percent.toFixed(6))) : Math.round(percent)),
    why,
  }
}

/** The name of a bar of the budget: the share of the day's or the month's budget spent, at least that, and why, when it holds a call with no price. */
export function barLabel(share: number, of: "day's" | "month's", partial = false): string {
  const { first, why } = leastSpent(partial)

  return `${first}${share} percent of the ${of} budget spent${why}`
}

const LIMIT_FIELDS: Record<string, string> = { name: FENCES.name, by: FENCES.by, tag: FENCES.tag, max: FENCES.max, per_hours: FENCES.perHours }
const FIELDS: Record<string, string> = {
  'budget.day': FENCES.day,
  'budget.month': FENCES.month,
  'budget.currency': FENCES.currency,
  'budget.usd_rate': FENCES.usdRate,
  chain_budget: FENCES.chainBudget,
  'breaker.failures': FENCES.failures,
  'breaker.window_minutes': FENCES.window,
  'breaker.rest_minutes': FENCES.rest,
  time_limit: FENCES.time,
  ...Object.fromEntries(Object.entries(REASON_LABELS).map(([reason, label]) => [`refused.${reason}`, label])),
}

/**
 * Where a fault the server names stands in the form: the words of its link in the list of faults, and the field it leads to. A fault
 * of a limit as a whole leads to its name. Null for one of no field: the fences as a whole, the other settings, a place the
 * form does not show.
 */
export function problemPlace(path: string): { label: string; field: string } | null {
  const limit = /^limits\.(\d+)\.(\w+)$/.exec(path)

  if (limit !== null) {
    const number = Number(limit[1]) + 1

    if (limit[2] === 'entry') {
      return { label: FENCES.limit(number), field: `limits.${limit[1]}.name` }
    }

    const label = LIMIT_FIELDS[limit[2]!]

    return label === undefined ? null : { label: `${FENCES.limit(number)}, ${uncapital(label)}`, field: path }
  }

  const label = FIELDS[path]

  return label === undefined ? null : { label, field: path }
}

/** The server's sentence without the place it names, which the label says; null when it names no place of its own. */
function rest(path: string, sentence: string): string | null {
  const place = path.replace(/\.entry$/, '')
  const prefix = `settings.${place} `

  return sentence.startsWith(prefix) ? sentence.slice(prefix.length) : null
}

/** A field's fault as it stands under the field: without the place, a sentence of its own. */
export function fieldSentence(path: string, sentence: string): string {
  const said = rest(path, sentence)

  return said === null ? sentence : `${capital(said)}.`
}

/** A field's fault as it stands after its link in the list of faults. */
export function summarySentence(path: string, sentence: string): string {
  const said = rest(path, sentence)

  return said === null ? sentence : `${said}.`
}

// The flow's page says a save was made once, when it is opened by the save: carried here, as a skill's save is.
const announcement = oneShot<string>()

export function announceFencesSaved(slug: string): void {
  announcement.announce(slug)
}

/** "The fences are saved." when they were, for this flow; asking ends it. */
export function takeFencesSaved(slug: string): string | null {
  return announcement.take((found) => found === slug) === null ? null : FENCES.saved
}
