/** What the server says of the application's tools: the page Tools and the forms that offer them. */

/** A field of a group a tool takes. */
export interface ToolArgumentField {
  name: string
  type: 'string' | 'number' | 'integer' | 'boolean'
  required: boolean
  description: string | null
  /** For a text: the values it may be, where the tool names them. */
  one_of?: string[]
}

/** An argument a tool names, with what its schema says of it. */
export interface ToolArgument extends Omit<ToolArgumentField, 'type'> {
  type: ToolArgumentField['type'] | 'group' | 'any'
  list?: true
  /** For a group and a list of groups. */
  fields?: ToolArgumentField[]
  /** A value too deep for the form, which an earlier step alone gives. */
  from_run?: true
}

/** What stands over every call of a tool, as a person set it. */
export interface ToolLimitValues {
  most_calls: number | null
  call_usd: number | null
  evaluated: boolean
  /** The text a step is given while an evaluation does not call the tool. */
  instead: string | null
}

export interface ToolDetail {
  name: string
  description: string | null
  brought_by: string[]
  /**
   * The arguments the tool names, in its order; null when it cannot be made here or its schema cannot be read, and empty
   * when it takes none.
   */
  arguments: ToolArgument[] | null
  /** Null where nothing is set. */
  limits: (ToolLimitValues & { set_at: string | null }) | null
}

/** A tool of the page Tools; `stamp` is sent back with a save of its limits. */
export interface ToolShown extends ToolDetail {
  stamp: string
}

/** What `GET tools` answers; `migrated` is false while the limits' tables are not in the database. */
export interface ToolsAnswer {
  tools: ToolShown[]
  migrated: boolean
  can: { configure: boolean }
}

/** A call of a tool a step made, or one that was not made. */
export interface StepToolCall {
  name: string
  /** Null of a tool step, whose arguments its own input holds. */
  arguments: Record<string, unknown> | null
  result: string | null
  failed: boolean
  /** Why it was not made: the tool's limit, an evaluation that gave its text instead, or limits that could not be read. */
  refused: 'limit' | 'evaluation' | 'unread' | null
  cost_usd: string | null
  /** Null of a call made before the calls were kept. */
  duration_ms: number | null
  /** The calls the run had had when the limit refused this one. */
  most_calls: number | null
}

/** The part of a run's step that says what it called; null or absent where it called nothing. */
export interface StepCalls {
  tools?: StepToolCall[] | null
}
