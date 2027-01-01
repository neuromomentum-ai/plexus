/** A built-in node type: its name, its words, the group the palette puts it in and the one line that says what it does; `waits` marks a type that makes a run wait. */
export interface BuiltInType {
  type: string
  words: string
  group: string
  line: string
  waits?: true
}

/** The port a failed step is left by, and the value of `on_failure` that says so. */
export const FAILURE_PORT = 'error'

/** The port a loop leads each item to its steps by. */
export const EACH_PORT = 'each'

/** What the step "End as failed" does, and a failed step that leads nowhere. */
export const ENDS_FAILED = 'Ends the run as failed'

/** The type of the step that shapes values. */
export const TRANSFORM = 'transform'

/** The type of the loop, the step that repeats steps for each item of a list. */
export const FOR_EACH = 'foreach'

/** The built-in node types, in the palette's order: its groups in order, and each group's types in order. */
export const BUILT_IN_TYPES: readonly BuiltInType[] = [
  { type: 'agent', words: 'Agent', group: 'A model decides', line: 'Answers a message' },
  { type: 'classify', words: 'Classify', group: 'A model decides', line: 'Picks one label' },
  { type: 'judge', words: 'Judge', group: 'A model decides', line: 'Checks a reply' },
  { type: 'condition', words: 'Condition', group: 'Code decides', line: "Routes on the run's data" },
  { type: 'guard', words: 'Guard', group: 'Code decides', line: 'Checks or rewrites text' },
  { type: 'tool', words: 'Tool', group: 'Code decides', line: "Calls your app's tool" },
  { type: 'subflow', words: 'Sub-flow', group: 'Code decides', line: 'Calls another flow' },
  { type: TRANSFORM, words: 'Transform', group: 'Code decides', line: 'Shapes values for the next steps' },
  { type: FOR_EACH, words: 'For each', group: 'Code decides', line: 'Repeats steps for each item of a list' },
  { type: 'trigger.chat', words: 'Chat trigger', group: 'Start and end', line: 'A message starts a run' },
  { type: 'trigger.manual', words: 'Manual trigger', group: 'Start and end', line: 'A run started by hand' },
  { type: 'trigger.schedule', words: 'Schedule trigger', group: 'Start and end', line: 'Times set on the flow start a run' },
  { type: 'trigger.webhook', words: 'Webhook trigger', group: 'Start and end', line: 'A call from another service starts a run' },
  { type: 'trigger.record', words: 'Record trigger', group: 'Start and end', line: "A record's event starts a run" },
  { type: 'trigger.event', words: 'Event trigger', group: 'Start and end', line: 'A Laravel event starts a run' },
  { type: 'trigger.flow', words: 'Flow trigger', group: 'Start and end', line: "The end of a flow's run starts a run" },
  { type: 'trigger.mail', words: 'Mail trigger', group: 'Start and end', line: 'A mail your app hands over starts a run' },
  { type: 'output', words: 'Output', group: 'Start and end', line: 'Ends with a reply' },
  { type: 'fail', words: 'End as failed', group: 'Start and end', line: ENDS_FAILED },
  { type: 'approval', words: 'Approval', group: 'People and time', line: "Waits for a person's yes or no", waits: true },
  { type: 'delay', words: 'Delay', group: 'People and time', line: 'Waits a set time', waits: true },
]

const BUILT_IN_NAMES = new Set(BUILT_IN_TYPES.map((row) => row.type))

/** Whether the type is one of the built-in node types. */
export const isBuiltInType = (type: string): boolean => BUILT_IN_NAMES.has(type)
