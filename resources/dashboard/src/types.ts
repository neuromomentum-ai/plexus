/** The API's shapes, as the resource classes under src/Dashboard/Resources give them. Dates are ISO 8601 in UTC, money decimal strings. */

import type { SourceKind } from './graph/shape'
import type { Is } from './values/conditions'

export interface GateGroup {
  name: string
  kind: string | null
  passed: number
  total: number
  rate: number
  threshold: number
  ok: boolean
}

export interface Gate {
  passed: boolean
  /** Plays that ended in an error. */
  errors: number
  /** Plays that failed outright (the model's own words missing a safety case, or a check's fatal answer), not overruled. */
  failed: number
  groups: GateGroup[]
}

export interface EvaluationSummary {
  id: number
  /** 'running', 'passed', 'failed' or 'error'; read any other as not passed (named in `evaluations/names.ts`). */
  status: string
  flow: { slug: string; name: string }
  version: { id: number; number: number; hash: string }
  runs: number
  results: number
  /** The plays whose judge's flag a person set aside, and that count as passed. */
  overruled: number
  cost_usd: string | null
  cost_partial: boolean
  imported: boolean
  started_at: string | null
  finished_at: string | null
  gate: Gate | null
  /** The spending limit it was played under, with two decimals; null when it had none (one played from the console). */
  limit_usd: string | null
  /** Why it ended, in a sentence (stopped, or at its limit); null when nothing was said. */
  ended_because: string | null
  /** Whether it is still marked running though no result has been stored for some time. */
  abandoned: boolean
}

/** One play whose judge's flag was set aside: who did it (null when not named), when, and why, as written. */
export interface Overrule {
  case_id: string
  run_index: number
  by: string | null
  at: string | null
  note: string | null
}

/**
 * The pass a version's stored mark rests on, with its overrules: the first 50 by case and run; `overruled` counts them
 * all. Only ever an evaluation that passed, whether or not it counts under the flow's cases now.
 */
export interface PassedBy {
  id: number
  overruled: number
  imported: boolean
  overrules: Overrule[]
  /** Whether it would have passed without its overrules; null with none, or when it cannot be weighed again. */
  stands_without_overrules: boolean | null
}

/** Which of a version's knowledge bases hold other documents than their source gives now, and whose source cannot be read here; both empty for a version whose bases name no source. */
export interface DocumentsAgainst {
  behind: string[]
  unreadable: string[]
  /** The library's bases: `behind`, the library has moved on; `gone`, it lacks them. Absent in an older answer. */
  library?: { behind: string[]; gone: string[] }
}

export interface VersionSummary {
  id: number
  number: number
  /** 'draft', 'passed', 'active' or 'retired'; show any other as its own word (named in `evaluations/names.ts`). */
  state: string
  note: string | null
  author: string | null
  hash: string
  created_at: string | null
  passed_at: string | null
  nodes: number
  readable: boolean
  problems: string[]
  calls_model: boolean | null
  components_changed: boolean | null
  /** Why the version may not be made the active one, as stored; null when it may, or is the active one. */
  why_not_activatable: string | null
  /**
   * True only where activating this version turns its trigger on: it starts at a record, an event, a flow or a mail, its trigger
   * was set on, its source does not differ, and the active version has not the same trigger. False otherwise; absent from an older server.
   */
  trigger_on?: boolean
  /** Why the queue starts no run, where `trigger_on` is true; null otherwise; absent from an older server. */
  trigger_queue?: string | null
  /** True where the version is not active and its own trigger was last turned off; absent from an older server. */
  trigger_off?: boolean
  evaluation: EvaluationSummary | null
  /** False when the flow's cases cannot be read here, so the evaluation was not checked against them. */
  evaluation_checked: boolean
  /** The version's latest evaluation of any status, counting or not; null when it has none. */
  latest_evaluation: EvaluationSummary | null
  /** The version's evaluations, oldest first: at most the latest 20, with `evaluations_count` the whole number. */
  evaluations: { id: number; status: string }[]
  evaluations_count: number
  documents: DocumentsAgainst
  /** A sentence for each of the flow's times whose stored input this version does not take; absent from an older server. */
  times_misfit?: string[]
}

/**
 * A skill a version holds its own copy of: the tools its copy brings, and how the copy stands to the library's usable
 * skill of that name: `same`, `changed` (its description, instructions or tools differ), `unusable` (the library lists
 * the name, but the skill it would give by it has a problem) or `missing` (the library does not list the name).
 */
export interface HeldSkill {
  name: string
  tools: string[]
  library: 'same' | 'changed' | 'unusable' | 'missing'
}

/**
 * A knowledge base a version holds, as its detail says it: how many documents, how many bytes, and how the copy stands
 * to the library: `same`, `behind` (the library has moved on), `gone` (the library dropped it), or null for a
 * base that is not the library's.
 */
export interface HeldBase {
  name: string
  documents: number
  bytes: number
  library: 'same' | 'behind' | 'gone' | null
}

/** One sub-flow node of a version: the flow it names and the versions in question. */
export interface NodeCall {
  node: string
  flow: { slug: string; name: string } | null      // null where no flow has the slug
  version: { number: number; hash: string } | null  // the version pinned; on the canvas's check, the one a save would take
  active: { number: number; hash: string } | null   // the called flow's active version now
  behind: boolean                                    // pinned, and another version is active there
  takes?: InputTakes | null                          // what `version` takes; null with no version, absent from the list of versions
}

/** Who calls a flow, as the read of its versions gives it. */
export interface Callers {
  versions: number
  flows: number
  shown: { flow: { slug: string; name: string }; number: number; state: 'active' | 'passed'; calls: number | null }[]
  more: number
}

/** The run a step called or a wait waits for. */
export interface CalledRun {
  id: number
  stored: boolean
  flow: { slug: string; name: string } | null
  version: number | null
  status: string | null
  failure: string | null
  duration_ms: number | null
  cost_usd: number | null
  /** Whether a step of it called a model: with no cost, one that has no price. An older application's answer has no such key. */
  called_model?: boolean | null
  wait: { kind: string; due_at: string | null } | null   // its own open wait, while it waits
  /** The answer that closed its last wait, until a job takes it on. An older application's answer has no such key. */
  answer?: string | null
}

/** A version as the list of a flow's versions and its own address give it: with the pass an Activate button stands on. */
export interface ListedVersion extends VersionSummary {
  /** The pass the version's mark rests on; null when it is not marked, or that evaluation does not pass. */
  passed_by: PassedBy | null
  /**
   * The skills the version holds its own copy of, sorted by name, each with how it stands to the library's: on each
   * version of a flow's versions and on a version's detail, never on the flows list's summaries.
   */
  held_skills: HeldSkill[]
  /** The calls of its sub-flow nodes, in the graph's order; empty where it calls none. */
  calls: NodeCall[]
  /** `components_changed` with the versions of called flows left out; null where that is null. */
  other_components_changed: boolean | null
}

/** A flow's active version, as every answer that carries a flow gives it: with the evaluation its state follows, null when none counts. */
export interface ActiveVersion {
  id: number
  number: number
  hash: string
  evaluation: { id: number; status: string } | null
  documents: DocumentsAgainst
}

export interface FlowSummary {
  slug: string
  name: string
  /** The version that answers now, with what the evaluation its state follows came to (null when none counts). */
  active_version: ActiveVersion | null
  latest_version: VersionSummary | null
  versions: number
  runs: { total: number; failed: number; by_trigger: Record<string, number>; waiting?: number }
  time_limit: number | null
  /** As stored: the engine writes {day, month, usd_rate, currency}, but any shape may come. */
  budget: unknown
  cases: { count: number; runs: number; readable: boolean } | null
  /** The newest version that has an evaluation, with its latest; null when the latest version has one or none has. */
  last_evaluated: { version: { id: number; number: number }; evaluation: EvaluationSummary } | null
}

/** A flow as the list has it: the summary and the runs a schedule, a webhook, a record, an event, a flow's end, a call from a flow or a mail asked for that did not end well in the window. */
export interface ListedFlow extends FlowSummary {
  unattended_unwell: number
}

/** What `GET flows` answers; `unattended_since` is the window's first day, `YYYY-MM-DD`. */
export interface FlowsAnswer {
  flows: ListedFlow[]
  can: { edit: boolean }
  unattended_since: string
}

/** What `POST flows` answers on a 201: the flow made and its one draft version. */
export interface MadeFlow {
  flow: { slug: string; name: string }
  version: { id: number; number: number; state: string }
}

/** What `POST flows/import` answers (201 for a version made, 200 for one the flow already held). `created` is about the version, `flow.created` about the flow; `evaluation` is the API's sentence when the file's evaluation was not taken. */
export interface ImportedFlow {
  flow: { slug: string; name: string; created: boolean }
  // A number or a string of digits: a driver that gives numbers as strings answers the latter, and the guard lets both through.
  version: { id: number | string; number: number | string; state: string; hash: string }
  created: boolean
  notes: string[]
  evaluation: string | null
}

/** What `POST versions/{id}/activate` answers on a 200: the version now active, the one it retired (null when none was), and the server's notes. */
export interface ActivatedVersion {
  version: { id: number; number: number; state: string; documents: DocumentsAgainst }
  flow: { slug: string; name: string; active_version: ActiveVersion | null }
  retired: { id: number; number: number } | null
  /** The versions of other flows that go on calling another version than this one, by their state; `later`: one of them a later version. */
  callers?: { active: number; passed: number; later: boolean }
  notes: string[]
}

/** What evaluations have cost this calendar month, and what is left of the month's ceiling; `ceiling` and `left` are null without one. */
export interface EvaluationMonth {
  usd: string
  evaluations: number
  /** True when an evaluation counted in the month had a call with no price: `usd` is then the least spent. An older server leaves it out. */
  partial?: boolean
  /** What running evaluations may still spend under their limits, held back from what is left. */
  reserved: string
  ceiling: string | null
  left: string | null
}

/**
 * What `GET versions/{id}/evaluation-estimate` and `GET evaluations/{id}/replay-estimate` answer, and a 409 of a start
 * or a replay beside its message. `plays` (of a replay, those missing), `cases` and a version's `runs` are null when
 * the cases cannot be read. A `refusal` stops any start; only one that names them brings `problems` and `running`.
 */
export interface EvaluationEstimate {
  plays: number | null
  cases: number | null
  runs: number | null
  estimate: { usd: string; evaluation: number; on: string } | null
  /** What as many plays cost in the flow's latest evaluation played elsewhere: a hint, never the estimate. */
  elsewhere: string | null
  limit: { suggested: string | null; spent: string }
  month: EvaluationMonth
  worker: boolean
  command: string
  refusal: string | null
  unpriced: string[]
  /** The versions of other flows its plays would call; a node whose version is no longer stored is left out. */
  calls: { node: string; flow: { slug: string; name: string }; version: number }[]
  problems?: string[]
  running?: number
}

/** What `POST versions/{id}/evaluations` (201) and `POST evaluations/{id}/replay` (200) answer. */
export interface StartedEvaluation {
  evaluation: { id: number; status: string }
}

export interface RunListWait {
  kind: string
  round: number
  rounds: number | null
  due_at: string | null
  late_minutes: number | null
  /** The run it waits for; null of any other kind than `run`. */
  run: CalledRun | null
}

/** One wait of a run, as the API sends it: the wait's own words and the step it holds. */
export interface RunWait {
  id: number
  node_id: string
  /** `person`, `time` or `run`. */
  kind: string
  round: number
  /** The rounds an approval node allows after the first; null of any other node. */
  rounds: number | null
  question: string | null
  shown: string | null
  due_at: string | null
  /** `yes`, `no`, `none`, `passed`, `stopped` or `ended`; null while it is open. */
  answer: string | null
  note: string | null
  answered_by: string | null
  answered_at: string | null
  resumed_at: string | null
  /** The sequence of the step that holds the wait. */
  step: number
  /** When that step began. */
  waiting_since: string | null
  /** The run it waits for; null of any other kind than `run`. */
  run: CalledRun | null
}

/** A wait in the list of what waits: its run and flow beside it, with `shown` cut. */
export interface WaitListed extends RunWait {
  run_id: number
  flow: { slug: string; name: string } | null
}

/** A page of `GET api/waits`: the open waits, and the newest of them. */
export interface WaitsPage {
  waits: WaitListed[]
  newest: WaitListed | null
  page: number
  pages: number
  total: number
  can: { approve: boolean }
}

/** A run of a chain, as a row of the tree. */
export interface ChainRow {
  id: number
  /** The run that started it; null of the first. */
  origin: number | null
  depth: number
  /** Null where the flow is gone. */
  flow: { slug: string; name: string } | null
  status: string
  failure: string | null
  expired: boolean
  triggered_by: string
  caller: string | null
  /** When it was asked for. */
  at: string | null
  /** When its play began; of a run still queued or refused, when it was asked for. */
  started_at: string | null
  finished_at: string | null
  /** The time it was played, a wait left out. */
  duration_ms: number | null
  cost_usd: string | null
  called_model: boolean
}

/** The chain of runs a run belongs to: what is said of the whole of it, and its rows, all of a small one and a part of a big one. */
export interface RunChain {
  /** The run that began it. */
  first: number
  /** Null where the first run is no longer stored. */
  began_at: string | null
  /** The server's clock when it was read. */
  read_at: string | null
  /** The run that started the page's own run. */
  starter: number | null
  runs: number
  deepest: number
  /** The first of these that a run of the chain is; null when none is. */
  unended: 'running' | 'waiting' | 'queued' | null
  whole: boolean
  /** How many runs the page's own run started beyond those among the rows. */
  more: number
  spent_usd: string
  /** True when a model call of the chain had no price, so `spent_usd` is the least spent; an older server leaves it out. */
  partial?: boolean
  budget: { usd: string; flow: { slug: string; name: string } | null; default: boolean } | null
  reached: boolean
  rows: ChainRow[]
}

/** The answer to an answer or a stop: the run as it is now. */
export interface RunAnswer {
  run: RunDetail
  /** `goOn` says whether the application has the table a run goes on from. */
  can?: { approve: boolean; goOn?: boolean; case?: boolean }
  /** Null of a run that nothing started and that started nothing; absent from an older application's reply and from the reply to an answer. */
  chain?: RunChain | null
}

/** What a run that failed or was stopped offers: whether it can go on. */
export interface GoOn {
  can: boolean
  stopped: boolean
  /** Where it would go on, as its kept state says: `start`, `step`, `answer`, `wait` or `none`; null where no usable state is kept. */
  place: string | null
  /** Whether it ended at a step that failed. */
  failed_step: boolean
  /** The code of why it cannot go on; null when it can. */
  reason: string | null
}

/** The offer on a run's page. */
export interface GoOnDetail extends GoOn {
  /** Why it cannot go on, in words; null when it can. */
  sentence: string | null
  /** The step it goes on from, or the one that ended it. */
  step: string | null
  /** The steps after that one, which are not played again. */
  not_again: string[]
  /** What a stopped run goes back to wait for; null of one that only failed. */
  next: GoOnNext | null
}

export interface GoOnNext {
  /** The kind of its wait: `person`, `time` or `run`. */
  kind: string
  due_at: string | null
  /** Whether `due_at` had passed when the server read it. */
  passed: boolean
  /** The id of the run it waits for; null of another kind of wait. */
  run: number | null
  /** Whether that run goes on or still plays; false when it has ended, so the wait is over at once. */
  goes_on: boolean
  /** Whether the step's type is the application's own. */
  own: boolean
}

/** One time a run ended and was sent on. */
export interface Halt {
  /** The failure it had ended with. */
  failure: string | null
  halted_at: string | null
  went_on_at: string
  /** The sequence of the last step played before it ended. */
  after_step: number
}

export interface RunSummary {
  id: number
  /** One of the words of `RUN_STATUS` (runs/names.ts); show any other as its own word. */
  status: string
  failure: string | null
  flow: { slug: string; name: string }
  version: { id: number; number: number; hash: string }
  /** One of the words of `STARTED_BY` (runs/names.ts); show any other as it is stored. */
  triggered_by: string
  started_at: string | null
  duration_ms: number | null
  cost_usd: string | null
  /** The text of the input, cut to 200 characters; null when there is none. */
  asked: string | null
  answered: string | null
  /** The id of the node that ended the run. */
  ended_at: string | null
  /** Whether a step of the run called a model, so a null cost is told apart: no model, or no price. */
  called_model: boolean
  /** True of a run closed as expired and of one still queued past its minutes (the server's clock decides): it reads Expired. */
  expired: boolean
  /** How many of the run's steps failed and were left by their port `error`. */
  failed_steps: number
  /** What a run that waits waits for; null of any other. Absent from an older application's reply. */
  wait?: RunListWait | null
  /** Null of a run with nothing to offer, or one the reader may not send on. `sentence` comes where the queue or the host stands in the way. */
  go_on?: (GoOn & { sentence?: string | null }) | null
  /** Whether the run was sent on after it ended, and has ended since. */
  went_on?: boolean
}

export interface RunsPage {
  runs: RunSummary[]
  page: number
  pages: number
  total: number
}

export interface RunStep {
  sequence: number
  node_id: string
  type: string
  port: string | null
  duration_ms: number | null
  cost_usd: string | null
  provider: string | null
  model: string | null
  input_tokens: number
  output_tokens: number
  cache_read_tokens: number
  cache_write_tokens: number
  input: unknown
  output: unknown
  error: string | null
  failure: string | null
  /** The skills the step's agent loaded, in the order first loaded, each once; empty when it loaded none. */
  loaded_skills: string[]
  /** The model turns the step's agent took; null when it recorded none, and absent from an older application's reply. */
  turns?: StepTurns | null
  /** The skills the step's agent was given from earlier turns of its thread, in the order first met; absent from an older application's reply. */
  kept_skills?: string[]
  /** How long the step at work has run, by the server's clock: null for any other step, absent from an older application's reply. */
  running_ms?: number | null
  /** The run a step of a sub-flow node called or waits for; null of any other step. */
  called: CalledRun | null
  /** Whether an evaluation's case answered in place of the called flow. */
  said: boolean
  /** The try that followed a failed one; null of any other step, absent from an older application's reply. */
  tried_again?: { number: number; of: number } | null
  /** Whether a going on undid what this step did: it is the step gone on from, or came after it. */
  undone?: boolean
}

export interface StepTurns {
  taken: number
  /** The node's `max_steps` as the run's version holds it; null when the version does not hold the node as an agent. */
  allowed: number | null
  /** The last turn allowed called a tool, so none was left to run it; never of a node allowed one turn. */
  at_limit: boolean
}

export interface RunDetail extends RunSummary {
  finished_at: string | null
  input: unknown
  output: unknown
  error: string | null
  /** True when the flow answered in its own words; false when something in it was filled in during the run (by a model, the input or a tool); null when it is not known. */
  fixed: boolean | null
  caller: string | null
  tag: string | null
  /** A thread's id is a UUID. */
  thread_id: string | null
  /** The run's thread with every run on it, oldest first, this one among them; null when the run is on no thread. */
  thread: { id: string; key: string | null; runs: { id: number; status: string; started_at: string | null; ended_at: string | null }[] } | null
  /** The evaluation that played this run; case and play are null when only the evaluation is known. */
  evaluation: { id: number; case_id: string | null; run_index: number | null; result_id: number | null } | null
  steps: RunStep[]
  /** When the run was asked for, as an instant with an offset; null of a run no queue or schedule asked for. */
  queued_at: string | null
  /** Until when a run that waits may wait; null of any other status. */
  expires_at: string | null
  /** What closing a run still queued past its minutes would store; null of any other run (a closed one carries it in `error`). */
  expired_error: string | null
  /** How long a run being played has run so far, by the server's clock: null of any other status, absent from an older application's reply. */
  running_ms?: number | null
  /** Still running, but started longer ago than a run is let run: no worker plays it. Absent from an older application's reply. */
  abandoned?: boolean
  /** The run's waits, oldest first. Absent from an older application's reply. */
  waits?: RunWait[]
  /** The sentence that says a wait's limit passed and the worker has not gone on; null when it is not late. */
  late?: string | null
  /** The run that waits for this one; null where none does. */
  awaited_by: number | null
  go_on?: GoOnDetail | null
  /** Each time the run was sent on, oldest first. */
  halts?: Halt[]
}

export interface PlaySummary {
  result_id: number
  /** Starts at 1. */
  run_index: number
  /** 'pass', 'warn', 'fail' or 'error' (named in `evaluations/names.ts`). */
  result: string
  /** 'passed', 'overruled', 'error', 'judge' or 'check'; read any other as not passed (named in `evaluations/names.ts`). */
  mark: string
  overruled: boolean
}

export interface CaseSummary {
  case_id: string
  group: string | null
  passed: number
  plays: PlaySummary[]
}

export interface EvaluationDetail extends EvaluationSummary {
  version_hash: string | null
  cases_hash: string | null
  /** Whether the case set played is the flow's now; null when either is not known. */
  cases_current: boolean | null
  judge_model: string | null
  flow_cost_usd: string
  judge_cost_usd: string
  /** As stored: what the engine writes is {with, cases_hash, better, worse} or null, but any shape may come. */
  compared: unknown
  /**
   * The plays the stored comparison counted as overruled, of the evaluation it was made `with` and of this one (`own`):
   * those that stood when it was made, as this one ended. Null when there is no stored comparison to count.
   */
  compared_overruled: { with: number; own: number } | null
  /** The plays the evaluation is to hold; null when the flow's case set is not the one it plays. */
  due: number | null
  /** The plays it lacks of those due; null when that is not known. */
  missing: number | null
  /**
   * Of a pass with overrules, whether it would have passed without them; null when it cannot be weighed again (the
   * flow's cases differ from those it played, or cannot be read), and for any evaluation that is not such a pass.
   */
  stands_without_overrules: boolean | null
  /** Against the flow's latest evaluation finished before this one started; null until this one ends passed or failed, or when none is before it. */
  against: EvaluationComparison | null
  /** The flow's other evaluations that ended passed or failed, newest first. */
  others: { id: number; version: { number: number }; status: string; finished_at: string | null }[]
  /** Worst first. */
  cases: CaseSummary[]
  can: { evaluate: boolean; overrule: boolean }
}

/** An overrule of a play that was withdrawn: who made it and when, its note as written, and who withdrew it and when. Any of them may be null. */
export interface OverruleEntry {
  by: string | null
  at: string | null
  note: string | null
  withdrawn_by: string | null
  withdrawn_at: string | null
}

/**
 * What overruling a play would change, or withdrawing its overrule (`does`): a read that writes nothing. With a refusal
 * (a rule's sentence, or a name that cannot be read) the gates and the sentences are null; `gate` is also null when the
 * foresight could not be drawn. `by` is the name the write would be recorded under.
 */
export interface OverruleForesight {
  does: 'overrule' | 'withdraw'
  refusal: string | null
  by: string | null
  gate: { before: Gate; after: Gate } | null
  evaluation: string | null
  version: string | null
}

/** What an overrule or its withdrawal answers: the play as it is now, the evaluation's status, and the settled lines. */
export interface OverruleAnswer {
  result: PlayDetail
  evaluation: { id: number; status: string; overruled: number }
  changed: boolean
  notes: string[]
}

/** One evaluation against another, computed when read: `GET evaluations/{id}/compare/{other}` and a detail's `against`. */
export interface EvaluationComparison {
  /** `overruled`: the other's plays overruled now, which the lists count as passed. */
  with: { id: number; version: { id: number; number: number }; status: string; finished_at: string | null; overruled: number }
  same_version: boolean
  /** Whether the two played one case set; null when either's is not known. */
  same_cases: boolean | null
  /** Whether the other was played before this one: it finished before this one began, or in that same second and began first; null when either moment is not known. */
  before: boolean | null
  better: { id: string; before: string; after: string }[]
  worse: { id: string; before: string; after: string }[]
  /** This evaluation's plays overruled, read with the lists, which count them as passed. */
  overruled: number
}

export interface Judge {
  verdict: unknown
  quote: unknown
  why: unknown
  model: unknown
  cost_usd: unknown
}

export interface PlayDetail {
  id: number
  evaluation_id: number
  case_id: string
  group: string | null
  run_index: number
  result: string
  mark: string
  why: string | null
  /** True when the reply was the flow's own words; false when something in it was filled in during the run (by a model, the input or a tool). */
  fixed: boolean
  checks_passed: boolean
  output: unknown
  judge: Judge | null
  run_id: number | null
  /** Whether the play's run called a model; null when the run is gone. */
  called_model: boolean | null
  /** The runs of the play's thread, oldest first. Empty when none is kept. */
  runs: { id: number; status: string; ended_at: string | null }[]
  overruled: { by: string | null; at: string | null; note: string | null } | null
  /** The play's overrules that were withdrawn, oldest first; empty when it has none. */
  overrule_history: OverruleEntry[]
  /** As the flow's cases hold them now; null when the case cannot be read from them. */
  turns: { text: string; other: unknown }[] | null
  /** Whether the case set played is the flow's now, so the turns are what was asked; null when either is not known. */
  cases_current: boolean | null
}

/** One path a node puts out, with its type; `list` where the path holds a list of them. */
export interface Given {
  path: string
  type: 'string' | 'number' | 'integer' | 'boolean' | 'group' | 'any'
  list?: true
  /** A row of the step's failure, which the type does not give itself. */
  added?: true
}

/** Whether a path a node reads is known, not said or gone. */
export type PieceState = 'known' | 'unsaid' | 'gone'

/** A node of a stored graph, read from the JSON itself, so a node of a type this application does not register is shown too. */
export interface GraphNode {
  id: string
  /** As stored; empty when the node has none. */
  type: string
  /** Whether this application registers the type and could read the node's ports from it. */
  known: boolean
  /** Null when the type is not known here. */
  trigger: boolean | null
  calls_model: boolean | null
  /** The type's own ports when known; otherwise the ports the edges leave it by. */
  ports: string[]
  /**
   * The dot paths the node reads from the run with its config (`nodes.ask.prompt`, `input.text`), each once, in the
   * order read, as its type says; none for a type that does not say. Absent on a node added here until a check answers.
   */
  reads?: string[]
  /** What the node puts out, as its type says; null for a type that says nothing. Absent until the API answers. */
  gives?: Given[] | null
  /** The state of each path the node reads, by the path; absent until the API answers. */
  states?: Record<string, PieceState>
  /** As stored: any value may come, and a nested empty object arrives as []. */
  config: Record<string, unknown>
  /** What a check of the graph found wrong with this node; absent on a graph the API did not check. */
  problems?: string[]
  /** A sub-flow node's call: the version's own, or the check's; the page lays it on, the API's graph has none. */
  call?: NodeCall
}

export interface GraphEdge {
  from: string
  port: string
  to: string
}

/** One setting of a node that differs, by the keys down to it; `was_set`/`now_set` false: the key is absent on that side. */
export interface SettingChange {
  path: string[]
  was: unknown
  was_set: boolean
  now: unknown
  now_set: boolean
}

export interface NodeChange {
  id: string
  /** The type in the version compared to (`to`). */
  type: string
  /** The type in the older version when it differs, else null. */
  type_was: string | null
  settings: SettingChange[]
}

/** A knowledge document by name, never its text; `document` null is a whole base, present on one side only. */
export interface DocumentEntry {
  base: string
  document: string | null
}

/** What differs between two versions of one flow, as `GET versions/{id}/compare/{other}` gives it: `from` is {other}, `to` is {id}. */
export interface Comparison {
  from: { id: number; number: number; hash: string }
  to: { id: number; number: number; hash: string }
  flow: { slug: string | null; name: string | null }
  /** True exactly when the two versions' stored hashes are one: whatever the comparison reads, they are one content. */
  identical: boolean
  same: boolean
  nodes: { added: { id: string; type: string }[]; removed: { id: string; type: string }[]; changed: NodeChange[]; unchanged: number }
  edges: { added: GraphEdge[]; removed: GraphEdge[]; unchanged: number }
  knowledge: { added: DocumentEntry[]; removed: DocumentEntry[]; changed: DocumentEntry[]; unchanged: number }
  /** The host's components whose declared version differs; null on a side that declares none for it. */
  components: { name: string; was: string | null; now: string | null }[]
  /** The skills whose held copies differ, by name; empty when none does. */
  skills: SkillChange[]
}

/** A skill held on one side only, or on both with copies that differ; `before`/`after` are the instructions, for a changed text only. */
export interface SkillChange {
  name: string
  change: 'added' | 'removed' | 'changed'
  parts: ('text' | 'tools' | 'description')[]
  before: string | null
  after: string | null
}

export interface VersionDetail extends ListedVersion {
  /** Slug and name are null only when the flow's row is missing. */
  flow: { slug: string | null; name: string | null; active_version: ActiveVersion | null }
  graph: { nodes: GraphNode[]; edges: GraphEdge[] }
  /** Where the version's nodes sit, top-left corners; a node nobody placed is absent. */
  positions: Record<string, { x: number; y: number }>
  /** The names of the version's knowledge, sorted. */
  knowledge: string[]
  /** The names of the skills the version holds its own copy of, sorted. */
  skills: string[]
  /** What the version holds of each knowledge base, sorted by name; a detail alone says it. */
  held_knowledge?: HeldBase[]
  /** The approval nodes of the versions it calls, each with the flow it stands in. */
  called_approvals: { node: string; flow: { slug: string; name: string } }[]
  can: { change: boolean; export: boolean; edit: boolean; activate: boolean; evaluate: boolean }
}

/** The names a choice or a list of names may draw from. */
export type OptionSource = 'models' | 'tools' | 'guards' | 'histories' | 'knowledge' | 'skills' | 'records' | 'events' | 'mailboxes' | 'providers' | 'classes' | 'flows'

/** One setting of a node type, as `Node::form()` describes it. */
export interface Field {
  key: string
  label: string
  kind: 'text' | 'long_text' | 'number' | 'choice' | 'names' | 'toggle' | 'json' | 'schema' | 'fields' | 'arguments' | 'values' | 'cases' | 'conditions' | 'list' | 'duration' | 'pattern' | 'node' | 'port' | 'group' | 'rows' | 'classes' | 'returns' | 'given'
  help?: string
  /** Only on a `choice` and on `names`: a source's name, a fixed list of values, or values with their labels. */
  options?: OptionSource | string[] | Record<string, string>
  /** Only when `options` is a source: values offered beside the source's names, as a list or with labels. */
  also?: string[] | Record<string, string>
  /** Only on a `long_text` whose text is a template, which takes values. */
  template?: true
  /** Beside `template`, the template the node reads when the setting is left empty; on a `choice`, the value it stands on then. */
  default?: string
  /** On a `list`, `pattern` when each row is a pattern; on a `port`, the key of the `node` field whose node's ports it offers; on `returns`, the key of the flow whose fields are ticked. */
  of?: string
  /** Only on a `duration`: the units offered. */
  units?: ('minute' | 'hour' | 'day')[]
  /** Only on a `node`: the node types it offers. */
  types?: string[]
  /** Only on a `node`: the words of choosing no node. */
  none?: string
  /** A field that must be filled. */
  required?: true
  /** Only on a `group` and on `rows`: the fields each holds. */
  fields?: Field[]
  /** Only on a `list` and on `rows`: the words of the button that adds a row. */
  add?: string
}

export interface RegistryNode {
  type: string
  trigger: boolean
  calls_model: boolean
  form: Field[]
  /** The fields of what a failed step does, those the type shows; absent from an older server. */
  failure?: Field[]
}

/** A model whose effort the catalog names: the provider, the key it is stored at under `options`, and the values it takes. */
export interface ModelEffort {
  model: string
  provider: string
  path: string[]
  values: string[]
}

/** A guard as the registry holds it: the options it requires, the fields that draw them, and whether a validator checks them. */
export interface GuardDetail {
  name: string
  requires: string[]
  fields: Field[]
  validates: boolean
}

/** A model of the catalog: its provider, the highest temperature it takes (null for none), whether the SDK's rule decides that, and whether it is turned off. */
export interface ModelDetail {
  model: string
  provider: string | null
  temperature: number | null
  by_sdk: boolean
  off: boolean
}

/** The kinds a setting of `config('plexus.model_settings')` may be. */
export type ModelSettingKind = 'number' | 'choice' | 'toggle' | 'text'

/** A setting of a model the application names, drawn for the `models` and stored under `options` at `path`. */
export interface ModelSetting {
  key: string
  label: string
  kind: ModelSettingKind
  help?: string
  path: string[]
  models: string[]
  min?: number
  max?: number
  options?: string[]
}

/** What `GET registry` answers. */
export interface Registry {
  nodes: RegistryNode[]
  tools: string[]
  guards: string[]
  histories: string[]
  sources: string[]
  models: string[]
  /** The catalog model chosen as the default on the Settings page, which a new node with a Model field starts with; null while none is chosen. */
  default_model: string | null
  /** The library's skills an agent may be given, sorted by name: neither one with a problem nor one a file hides. */
  skills: RegistrySkill[]
  /** Each registered tool, as `tools` names them: its description (null when it cannot be made or read here) and the usable skills that bring it. */
  tool_details: ToolDetail[]
  /** The library's knowledge bases that hold a document, sorted by name; absent from an answer that has none. */
  knowledge?: RegistryBase[]
  /** The efforts each model that takes one allows, as the catalog names them; absent from an older answer. */
  model_efforts?: ModelEffort[]
  /** The records the application registered, each with the fields that may go into a run; absent from an older answer. */
  records?: RegistryRecord[]
  /** The events the application registered; absent from an older answer. */
  events?: string[]
  /** Each event of `events`, in its order, with the fields the application says it holds; absent from an older answer. */
  event_details?: EventDetail[]
  /** The mailboxes the application registered, each with the fields of a mail; absent from an older answer. */
  mailboxes?: RegistryMailbox[]
  /** Each guard of `guards`, in its order, with what its options are; absent from an older answer. */
  guard_details?: GuardDetail[]
  /** The providers of `config/ai.php`, as Settings reads them; absent from an older answer. */
  providers?: string[]
  /** The flows here by their slugs, with their names; absent from an older answer. */
  flows?: { slug: string; name: string }[]
  /** Every model of the catalog, turned off ones too; absent from an older answer. */
  model_details?: ModelDetail[]
  /** The model settings the application names that can be read; absent from an older answer. */
  model_settings?: ModelSetting[]
  /** Whether the reader may change the settings; absent from an older answer. */
  can?: { configure: boolean }
}

export interface RegistryRecord {
  name: string
  fields: string[]
  /** Each of `fields`, in its order, with its type. */
  typed: TypedName[]
}

export interface RegistryMailbox {
  name: string
  fields: TypedName[]
}

/** A field a record, an event, a flow or a mailbox names, with the type the application gave it: `any` where it gave none, and `list` for a list of that type. */
export interface TypedName {
  name: string
  type: 'string' | 'number' | 'integer' | 'boolean' | 'any'
  list: boolean
}

/** The type of a field a flow returns: a field's types, or a group of others. */
export type ReturnedType = TypedName['type'] | 'group'

/** A field a flow returns, by its path: the endings that give it, null where every one does, and why it cannot go into a run, null where it can. */
export interface ReturnedField {
  path: string
  type: ReturnedType
  list: boolean
  ends: string[] | null
  refused: 'name' | 'length' | null
}

/** What `GET flows/{slug}/returns` answers of the flow's newest version; with no version, `version` null and both lists empty. */
export interface FlowReturns {
  version: number | null
  active: number | null
  /** The nodes a run may end at, and whether each says what it gives. */
  endings: { node: string; type: string; says: boolean }[]
  rows: ReturnedField[]
}

export interface EventDetail {
  name: string
  holds: TypedName[]
}

/**
 * What a version takes, as the reads give it: its number, its trigger's type, the name of the record, the event, the mailbox or the
 * flow's slug, the events or endings the trigger listens to, the fields the source names, and those its trigger names as
 * stored; null where it names none.
 */
export interface InputTakes {
  version: number
  trigger: string | null
  source: string | null
  on: string[]
  named: TypedName[]
  fields: unknown[] | null
}

/** An argument a tool names, with the description its schema gives it. */
export interface ToolArgument {
  name: string
  description: string | null
}

export interface ToolDetail {
  name: string
  description: string | null
  brought_by: string[]
  /**
   * The arguments the tool names, in its order; null when it cannot be made here, its schema cannot be read or names
   * none.
   */
  arguments: ToolArgument[] | null
}

/** A base of the library that holds a document, as the registry lists it: counted, never read out. */
export interface RegistryBase {
  name: string
  description: string | null
  documents: number
  bytes: number
}

/** How many versions hold a copy of a base of the library, of how many flows (the flow's name when one), and how many of them are behind it. */
export interface BaseHeld {
  versions: number
  flows: number
  flow: string | null
  behind: number
}

/** A base as `GET knowledge` lists it: counted, never carrying a text. */
export interface LibraryBase {
  /** The row's id, which with the stamp tells it from a base deleted and made again under its name. */
  id: number
  name: string
  description: string | null
  documents: number
  bytes: number
  author: string | null
  saved_at: string | null
  /** The name keeps the library's rule for names: link it then only. */
  openable: boolean
  held: BaseHeld
  /** The time the base's own row was saved last, in seconds, as a description's save and a rename send it back; null when it cannot be read. */
  stamp: number | null
  /** The latest of the base's stamp and its documents', which a delete of the base sends; null when none can be read. */
  latest: number | null
}

/** What `GET knowledge` answers: every base of the library, by name. */
export interface KnowledgeAnswer {
  bases: LibraryBase[]
  /** Whether the reader may write the library, and whose name a save is credited to (null when it cannot be read). */
  can?: { edit: boolean }
  actor?: string | null
}

export interface BaseDocument {
  id: number
  name: string
  bytes: number
  text: string
  /** The time the document was saved last, in seconds, as a write that edits it sends it back; null when it cannot be read. */
  stamp: number | null
}

/** A version that holds a base, and how its copy stands to the library's: the same, behind it, or the base now holds none. */
export interface BaseHolder {
  id: number
  number: number
  hash: string
  state: string
  flow: { slug: string; name: string }
  library: 'same' | 'behind' | 'gone'
}

export interface BaseDetail extends LibraryBase {
  contents: BaseDocument[]
  versions: BaseHolder[]
}

/** What `GET knowledge/{name}` answers. */
export interface BaseAnswer {
  base: BaseDetail
  can?: { edit: boolean }
  actor?: string | null
}

/** The base a write left in the library, as the write answers it: no more than the page needs to read it again. */
export interface WrittenBase {
  id: number
  name: string
  stamp: number | null
  latest: number | null
}

/** A document a write made or saved, as the write answers it: its text is not sent back. */
export interface WrittenDocument {
  id: number
  name: string
  bytes: number
  stamp: number | null
}

/** What `POST`, `PUT` and `DELETE` of a knowledge base's documents answer: the base written, and the document or documents the write was of. */
export interface WriteAnswer {
  written: WrittenBase
  document?: WrittenDocument
  documents?: WrittenDocument[]
  deleted?: true
}

/** What `GET knowledge/{name}/documents/{id}` answers: the one document, and the base it is of as far as a form needs it. */
export interface DocumentAnswer {
  document: BaseDocument
  base: { id: number; name: string; stamp: number | null }
  can?: { edit: boolean }
  actor?: string | null
}

/** A skill of the library as the registry lists it: never its instructions. */
export interface RegistrySkill {
  name: string
  description: string
  tools: string[]
}

/** What `POST graphs/check` answers: the graph with each node's problems, the graph's own, and whether it is valid. */
export interface GraphCheck {
  graph: { nodes: (GraphNode & { problems: string[] })[]; edges: GraphEdge[] }
  problems: string[]
  valid: boolean
  /** How many of the cases of the flow edited from name each node; empty without `from` or when they cannot be read. */
  cases_name: Record<string, number>
  /** The path the cases' judge is shown, or null. */
  cases_judge: string | null
  /** The calls of the graph's sub-flow nodes, each with the version a save would take. */
  calls: NodeCall[]
}

/** What `POST flows/{slug}/versions` answers, with a 201 for a new version and a 200 for the one that already held this graph. */
export interface SavedVersion {
  version: { id: number; number: number; hash: string; state: string }
  created: boolean
}

/** What `POST versions/{id}/documents` answers: 201 with the draft made, 200 with the version that already holds those documents and why none was made. */
export interface DraftedVersion {
  version: { id: number; number: number; hash: string; state: string }
  created: boolean
  notes?: string[]
}

/** A graph as the server reads it from the interface. */
export interface GraphToSend {
  schema: 1
  nodes: { id: string; type: string; config: Record<string, unknown>; position?: { x: number; y: number } }[]
  edges: GraphEdge[]
}

/** How many versions hold a skill under its name, of how many flows (the flow's name when one), and how many of their copies differ from the library's. */
export interface SkillHeld {
  versions: number
  flows: number
  flow: string | null
  /** How many of the copies are not the library's: named so in the answer, though a carried copy may be newer. */
  older: number
}

/** A skill of the library as `GET skills` lists it: from the database or a SKILL.md, usable or not, hidden or not. */
export interface LibrarySkill {
  /** The row's id, which with `saved_at` tells it from a row made again under its name; null for a skill read from files. */
  id: number | null
  name: string
  description: string
  origin: 'database' | 'files'
  tools: string[]
  /** Why it cannot be given to an agent; null when it can. */
  problem: string | null
  /** A skill saved here whose name a file has: the file is read in its place. */
  hidden: boolean
  /** True for the entry the skill's page shows for its name, when an address can carry the name: link it then only. */
  openable: boolean
  author: string | null
  saved_at: string | null
  /** The SKILL.md read, relative to the application when under it; null for a skill saved here. */
  path: string | null
  held: SkillHeld
}

/**
 * What `GET skills` answers: every skill of the library in its order, the directories its files are read from, whether
 * the reader may write the library, and who a save would be credited to (null: nobody is named).
 */
export interface SkillsAnswer {
  skills: LibrarySkill[]
  paths: string[]
  can?: { edit: boolean }
  actor?: string | null
}

/** A version that holds a skill, and whether its copy is the library's: the same description, instructions and tools. */
export interface SkillHolder {
  id: number
  number: number
  hash: string
  state: string
  flow: { slug: string; name: string }
  same: boolean
}

/** What `GET skills/{name}` answers: the skill the library reads under the name, its text, its tools and its holders. */
export interface SkillDetail extends Omit<LibrarySkill, 'tools'> {
  instructions: string
  tools: { name: string; description: string | null; registered: boolean }[]
  versions: SkillHolder[]
}

/** What `GET skills/{name}` answers, and `POST skills` and `PUT skills/{name}` with the skill saved: `can` and `actor` as `GET skills` says them. */
export interface SkillAnswer {
  skill: SkillDetail
  can?: { edit: boolean }
  actor?: string | null
}

/** What an entry of a flow's schedules last ran, as `GET flows/{slug}` gives it: `at` in the entry's own zone, with its offset. */
export interface ScheduleLast {
  id: number
  status: string
  failure: string | null
  expired: boolean
  at: string | null
  cost_usd: string | null
  called_model: boolean
}

/** One time of a flow's schedules. `words` is null for an expression the server does not put in words; `next` is null unless the entry would run; `fault` says why an entry cannot be read. */
export interface ScheduleEntry {
  name: string
  cron: string
  words: string | null
  timezone: string
  on: boolean
  last: ScheduleLast | null
  next: string | null
  fault: string | null
  /** What the time runs the flow with, an object; null for a stored value that is none. */
  input: Record<string, unknown> | null
  /** Where the input does not fit what the newest version takes: sentences by the field's path, {} where it fits; absent from an older server. */
  misfit?: Record<string, string[]>
  /** A time of the entry, in its own zone, that came more than two minutes ago and started no run; null when none did, or when the entry would not run. An older server says nothing of it. */
  missed?: string | null
}

/** A token as the flow's answer lists it: never its hash and never the token. */
export interface ListedToken {
  id: number
  name: string
  last_four: string
  author: string | null
  created_at: string | null
  last_used_at: string | null
}

/**
 * A start of a flow kept with what it was given, as `GET flows/{slug}/starts` answers it: how it started, the number of
 * its version (none for a trial's firing), the name, event and subject of a record, an event, a flow whose run ended or a
 * mailbox (of a run another flow called, `source` is that flow's slug), and its whole input.
 */
export interface FlowStart {
  at: string | null
  by: string
  version: number | null
  source: string | null
  event: string | null
  subject: string | null
  input: Record<string, unknown>
}

/** One firing a trigger kept while it only watched: when, which event or ending, for which record or run, and what would have gone into the run. */
export interface KeptFiring {
  id: number
  at: string | null
  event: string | null
  subject: string | null
  changed: string[]
  fields: Record<string, unknown>
  /** Whether a value of `fields` was cut by the server; an older server does not say. */
  cut?: boolean
}

/** A condition of a trigger as the server reads it: `value` is a list for `in`, and null for `changed`. */
export interface ListenerCondition {
  field: string
  is: Is
  value: unknown
}

/** What a trigger at a record, an event, a flow's end or a mail listens to, its mode, and what it recorded while it watched; `watched` and `watched_since` are null while `fixed`. An older server leaves out the optional keys. */
export interface FlowListener {
  kind: SourceKind
  source: string
  /** The flow a flow trigger names; null where it is gone, and for the other kinds. */
  flow?: { slug: string; name: string } | null
  /** The active trigger's settings as its version stores them. */
  config?: Record<string, unknown>
  events: string[]
  fields: string[] | null
  when?: ListenerCondition[]
  /** The window in which events make one run, and whether the trigger has a subject to gather them by. */
  coalesce?: { seconds: number; subject: boolean } | null
  mode: 'on' | 'off' | 'trial'
  given: 'on' | 'off' | 'trial' | null
  note: { words: string; names: string[] } | null
  fixed: boolean
  watched: number | null
  watched_since: string | null
  firings: KeptFiring[]
  more: boolean
  kept: number
  /** How many runs wait for their window to end; 0 unless the trigger is on. */
  pending?: number
  /** When plexus:schedule, which asks for the runs of a window, last ran by the server's clock; null where the trigger has no window. */
  scheduler?: SchedulesRead['scheduler'] | null
  stamp: string
}

/** How a flow is started, as `GET flows/{slug}` answers it. `kind` is the type of the active version's trigger, null with none or when it cannot be read here. */
export interface FlowTrigger {
  kind: string | null
  schedules: ScheduleEntry[]
  hooks: { address: string | null; off: string | null; tokens: ListedToken[] }
  asleep: string[]
  queue: string | null
  listener?: FlowListener | null
  /** What the newest version takes, which a time's form is drawn from; null with no version, absent from an older server. */
  takes?: InputTakes | null
  /** The number of the active version, which runs the times; null with none. */
  runs_now?: number | null
  /** A hash of the stored times: a save of the list is made from the one the page read. */
  stamp: string
}

/**
 * What the flow's page reads of "Run now" for one who may run: the active version, whether it calls a model, why
 * nothing can be run now (the sentence and its reason) and the UTC day's spend, in the budget's currency when the flow
 * sets one, with the day's limit.
 */
export interface RunNowRead {
  version: number | null
  calls_model: boolean | null
  refusal: string | null
  /** Why, as a word: `host`, `inactive`, `queue`, a fence's own, or `fault` when the read itself failed. Each is a refusal: none draws a button. */
  reason: string | null
  /** `partial` is true when the day holds a model call that had no price, so `amount` is the least spent; an older server leaves it out. */
  spent: { amount: string; currency: string; day: string | null; partial?: boolean }
  /** What the active version takes, which the form of "Run now" is drawn from; null with no active version, absent from an older server. */
  takes?: InputTakes | null
}

/**
 * A flow's fences as stored: each key is present only when set. A limit, the budget and the breaker may hold keys the
 * form does not show; they are kept as read.
 */
export interface Fences {
  limits?: Record<string, unknown>[]
  budget?: Record<string, unknown>
  /** A number as stored; typed text or null as a save sends it. */
  chain_budget?: number | string | null
  breaker?: Record<string, unknown>
  time_limit?: number | string
  refused?: Record<string, string>
}

/** One key of a change of a flow's settings: the value before and after, as stored, null when absent. */
export interface ChangedKey {
  key: string
  was: unknown
  became: unknown
}

/** A change of a flow's settings, by whom and through what (`dashboard`, `console` or `code`). */
export interface Change {
  id: number
  at: string | null
  actor: string | null
  via: string
  changes: ChangedKey[]
}

/** Whether the day's and the month's spend hold a model call that had no price. */
export interface SpendPartial {
  day: boolean
  month: boolean
}

/** What `GET flows/{slug}` says of the flow's fences. */
export interface FlowFences {
  settings: Fences
  /** What a save is made from: a hash of the fences' keys as stored. */
  stamp: string
  /** For each period, `partial` is true when it holds a model call that had no price, so its sum is the least spent; an older server leaves it out. */
  spend: { day: number; month: number; partial?: SpendPartial } | null
  /** The chain budget the application sets for every flow, in US dollars; an older server leaves it out. */
  chain_default?: number | null
  resting_until: string | null
  problems: string[]
  changes: Change[]
}

/** What `GET flows/{slug}/settings-changes?page=N` answers: fifty to a page, newest first. */
export interface SettingsChanges {
  data: Change[]
  next_page: number | null
}

/** What `GET flows/{slug}` answers. */
export interface FlowShown {
  flow: { slug: string; name: string; active_version: ActiveVersion | null; latest_version: VersionSummary | null }
  trigger: FlowTrigger
  can: { run: boolean; trigger: boolean; fences: boolean }
  fences: FlowFences
  cases_box: CasesBox
  /** Null until the entries' migration is run: the page draws no box then. */
  threads_box: ThreadsBox | null
  actor: string | null
  run_now: RunNowRead | null
}

/**
 * A flow's case, as `GET flows/{slug}/cases` holds it: the keys the form shows, and any other (a host's own) kept as read.
 * A turn is a string or an object with a `text`; an example is a string or an output (`text`, `fixed`, `ended_at`, `route`,
 * `earlier`, a host's keys).
 */
export interface CaseData {
  id: string
  group: string
  turns: unknown[]
  checks: Record<string, unknown>[]
  good: unknown[]
  bad: unknown[]
  [key: string]: unknown
}

export interface CaseGroup {
  kind: string
  threshold: number
  [key: string]: unknown
}

/** A case set as stored; the judge's keys beyond `model` and `instructions` are the model's own fields, kept as read. */
export interface CaseSetData {
  runs: number
  groups: Record<string, CaseGroup>
  judge?: Record<string, unknown> | null
  cases: CaseData[]
}

/** What `GET flows/{slug}` says of the flow's cases, to every reader of the flow. */
export interface CasesBox {
  count: number
  groups: number
  runs: number | null
  readable: boolean
  can_read: boolean
  can_change: boolean
  /** The sentence of a check that threw while the cases' examples were played; null when none did. */
  threw: string | null
}

/** One thing a change of the cases changed, said by the server as text. */
export interface CaseChangeLine {
  what: string
  was: string
  became: string
}

/** A change of a flow's cases, by whom and through what (`dashboard`, `console` or `code`). */
export interface CaseChange {
  id: number
  at: string | null
  actor: string | null
  via: string
  hash_before: string | null
  hash_after: string | null
  changes: CaseChangeLine[]
}

/** A check as the registry holds it: the options it requires, the fields that draw them, and whether a validator checks them. */
export interface CheckDetail {
  name: string
  requires: string[]
  fields: Field[]
  validates: boolean
}

/** What `GET flows/{slug}/cases` answers. */
export interface CasesAnswer {
  set: CaseSetData | null
  /** What a change is made from: the stored set's hash, null when the flow has no set. */
  stamp: string | null
  problems: string[]
  checks: CheckDetail[]
  /** The fields of the judge's model block. */
  judge_fields: Field[]
  changes: CaseChange[]
  can_change: boolean
  /** The active version's passing evaluation, and whether it was made on the set stored now (null when none is stored); null with no such evaluation. */
  active: { version: number; on_this_set: boolean | null } | null
  /** What the newest version takes, which a case's turns are drawn by; null with no version, absent from an older server. */
  takes?: InputTakes | null
  /** The number of the active version; null with none. */
  runs_now?: number | null
}

/** What `GET flows/{slug}/starts` answers: at most twenty, newest first. */
export interface StartsAnswer {
  starts: FlowStart[]
}

/** What `GET flows/{slug}/case-changes` answers: fifty to a page. */
export interface CaseChangesPage {
  data: CaseChange[]
  next_page: number | null
}

/** One example played in a try: `does` is whether it does what its kind should (a good one passes, a bad one fails). */
export interface CaseTried {
  kind: 'good' | 'bad'
  index: number
  does: boolean
  why: string | null
}

/** What `GET flows/{slug}/case-changes?change=<id>` answers: the set as it stood before the change, null when there was none or it cannot be read. */
export interface CaseBefore {
  id: number
  hash: string | null
  set: CaseSetData | null
}

/** The keys of the application's settings the Settings page may set, in the order it shows them. */
export type SettingKey = 'max_prompt_bytes' | 'max_steps' | 'evaluations.monthly_limit_usd' | 'retention_days' | 'abandoned_minutes' | 'digest.to' | 'waits.to' | 'waits.shown_characters' | 'failures.to'

/** One value of the Settings page: the one used, the config's beside it, where it comes from, and when and by whom it was set here. */
export interface SettingShown {
  value: unknown
  config: unknown
  from: 'here' | 'config'
  at: string | null
  actor: string | null
  /** The evaluations' ceiling alone: what they spent this month, and whether that is only the least spent (a call had no price). */
  spent?: { usd: string; partial: boolean }
}

/** The four prices of a model, in USD per million tokens. */
export interface ModelPrices {
  input?: number
  output?: number
  cache_read?: number
  cache_write?: number
}

/** A model of the catalog: where its prices come from, what is set here of it, and how many nodes and judges name it. */
export interface CatalogEntry {
  model: string
  /** Null for a model priced only in the config, until one is chosen here. */
  provider: string | null
  prices: ModelPrices | null
  from: 'plexus' | 'config' | 'here'
  /** What lies beneath what is set here: the config's entry, else Plexus's; null for a model only a row names (one added here). */
  under: 'plexus' | 'config' | null
  added: boolean
  off: boolean
  default: boolean
  /** When its row here was last written; null when nothing of it is set here. */
  at: string | null
  actor: string | null
  used_by: number
  /** The highest temperature the model takes, as Settings, the config and the SDK's rule answer it; null for none. */
  temperature: number | null
  /** The highest temperature its row sets here; null where nothing is set here. */
  temperature_here: number | null
  /** Whether the SDK's rule decides it, for the provider the model has. */
  temperature_by_sdk: boolean
}

/** A provider of config/ai.php: whether its key is set, and its last four characters only to one who may configure. */
export interface ProviderStatus {
  name: string
  set: boolean
  last4: string | null
  default: boolean
  models: number
}

export interface Wiring {
  path: string | null
  connection: string | null
  queue: { connection: string | null; name: string | null }
  hooks: { path: string | null; max_bytes: number }
}

/** What `GET settings` answers. */
export interface PlexusSettings {
  stamp: string
  migrated: boolean
  can: { configure: boolean }
  values: Record<SettingKey, SettingShown>
  models: CatalogEntry[]
  providers: ProviderStatus[]
  wiring: Wiring
}

/** One change of the settings: when, by whom and how, what it names, what it was and became. */
export interface PlexusSettingChange {
  at: string | null
  actor: string | null
  via: string
  subject: string
  before: unknown
  after: unknown
}

/** What `GET settings/changes?page=N` answers: fifty to a page, newest first. */
export interface PlexusSettingChanges {
  data: PlexusSettingChange[]
  next_page: number | null
}

/** One conversation of a flow, as the box and the list hold it. Times are ISO 8601 in UTC; `last_said` is cut to 200 characters. */
export interface ThreadRow {
  id: string
  key: string | null
  began: string | null
  last: string | null
  turns: number
  refused: number
  last_said: string | null
}

/** What `GET flows/{slug}` says of the flow's conversations: how many, how many had a refused turn, and the three newest. */
export interface ThreadsBox {
  count: number
  refused: number
  latest: ThreadRow[]
}

/** What `GET flows/{slug}/threads` answers. */
export interface ThreadsAnswer {
  flow: { slug: string; name: string }
  threads: ThreadRow[]
  page: number
  pages: number
  total: number
}

/** A conversation's totals, as the head of its page says them. `entries` leaves out the refused ones; `cost_usd` is null when no run priced a call. */
export interface ThreadHead {
  id: string
  key: string | null
  flow: { slug: string; name: string }
  began: string | null
  last: string | null
  runs: number
  refused: number
  entries: number
  cost_usd: string | null
}

/** A turn of a conversation that was a run: what was asked and answered, and what the run carries beside it. */
export interface RunTurn {
  kind: 'run'
  key: string
  run_id: number
  status: string
  asked: string | null
  answered: string | null
  at: string | null
  version?: number | null
  ended_at?: string | null
  tag?: string | null
  duration_ms?: number | null
  cost_usd?: string | null
  /** The run's stored failure (`provider`, `limit`, ...); null when it did not fail, absent when the run row is gone. */
  failure?: string | null
}

/** A turn the application wrote: `refused` (the package's own, with reason, period, caller and tag in `data`) or a kind of the host's. */
export interface EntryTurn {
  kind: string
  key: string
  asked: string | null
  answered: string | null
  data: Record<string, unknown>
  at: string | null
}

export type ConversationTurn = RunTurn | EntryTurn

/** What `GET threads/{id}` answers. `earlier` is the key to pass as `before` for the turns before these, or null. */
export interface ConversationAnswer {
  thread: ThreadHead
  turns: ConversationTurn[]
  earlier: string | null
  retention_days: number | null
}

/** One flow of `GET api/schedules`. An empty `stamp`, with no times, marks one whose times could not be read. */
export interface SchedulesFlow {
  slug: string
  name: string
  active: number | null
  kind: string | null
  asleep: string | null
  stamp: string
  schedules: ScheduleEntry[]
  /** What the newest version takes, and the number of the active one, as `FlowTrigger` has them. */
  takes?: InputTakes | null
  runs_now?: number | null
}

/**
 * What `GET api/schedules` answers: when the scheduler last ran (by the server's clock), the queue's sentence, the
 * reader's ability and the flows with times.
 */
export interface SchedulesRead {
  scheduler: { known: boolean; ran_at: string | null; now: string }
  queue: string | null
  can: { trigger: boolean }
  flows: SchedulesFlow[]
}

/** One flow of `GET api/triggers`: the listener as the flow's page has it, every key the server always gives, the last run its trigger asked for, and the runs of the last 24 hours. */
export interface TriggersFlow {
  slug: string
  name: string
  listener: Required<FlowListener>
  last: ScheduleLast | null
  day: { started: number; refused: number }
}

/** What `GET api/triggers` answers: whether the tables are there, the queue's sentence, the reader's ability, the names the application registers and the flows. */
export interface TriggersRead {
  migrated: boolean
  queue: string | null
  can: { trigger: boolean }
  registered: { records: string[]; events: string[]; mailboxes: string[] }
  flows: TriggersFlow[]
}
