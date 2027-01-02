import { onBeforeUnmount, shallowRef, watch, type Ref, shallowReactive } from 'vue'

/** Says a state of fault only when it differs from the one said last, which `said` holds, and takes it back with `leave`. */
function reporter(emit: (invalid: boolean) => void): { say: (invalid: boolean) => void; leave: () => void; said: Readonly<Ref<boolean>> } {
  const said = shallowRef(false)

  function say(invalid: boolean): void {
    if (invalid !== said.value) {
      said.value = invalid
      emit(invalid)
    }
  }

  return { say, leave: () => say(false), said }
}

/** The state of fault a holder reports by hand after each edit: said when it differs from the last one said, never taken back. */
export const invalidOnce = (emit: (invalid: boolean) => void): ((invalid: boolean) => void) => reporter(emit).say

/** {@see invalidOnce}, for a holder that also reads the state it said last. */
export const invalidSaid = (emit: (invalid: boolean) => void): { say: (invalid: boolean) => void; said: Readonly<Ref<boolean>> } => reporter(emit)

/** Whether `source` holds a fault, said at once and on each change, and said false when the holder goes while at fault. */
export function reportInvalid(source: () => boolean, emit: (invalid: boolean) => void): void {
  const { say, leave } = reporter(emit)

  watch(source, say, { immediate: true, flush: 'sync' })
  onBeforeUnmount(leave)
}

/**
 * The faults of the fields a holder draws, by a key of each, said to `report` as one: true while any is at fault, and
 * false once none is, or when the holder goes. `list` is given the keys at fault, before `report` is.
 */
export function useFaults(
  report: (invalid: boolean) => void,
  list: (keys: string[]) => void = () => {},
): { mark: (key: string, bad: boolean) => void; keep: (kept: (key: string) => boolean) => void; any: (test: (key: string) => boolean) => boolean; said: Readonly<Ref<boolean>> } {
  const faults = shallowReactive(new Set<string>())
  const { say, leave, said } = reporter(report)

  function settle(): void {
    list([...faults])
    say(faults.size > 0)
  }

  function mark(key: string, bad: boolean): void {
    if (bad) {
      faults.add(key)
    } else {
      faults.delete(key)
    }

    settle()
  }

  /** Only the faults whose key `kept` holds stay: those of fields that are gone leave. */
  function keep(kept: (key: string) => boolean): void {
    for (const key of [...faults].filter((one) => !kept(one))) {
      faults.delete(key)
    }

    settle()
  }

  const any = (test: (key: string) => boolean): boolean => [...faults].some(test)

  onBeforeUnmount(leave)

  return { mark, keep, any, said }
}

/** Of the problems said of a node, those of its field `key`; with `inside`, those of a place in the field too. */
export const problemsOf = (problems: readonly string[], key: string, inside = false): string[] =>
  problems.filter((problem) => problem.startsWith(`${key} `) || (inside && problem.startsWith(`${key}.`)))

/** The row a problem `{key}.{name} …` is about: the longest name it starts with, a name may hold a space; else ''. */
export const rowOfProblem = (problem: string, key: string, names: readonly string[]): string =>
  names
    .filter((name) => name !== '' && problem.startsWith(`${key}.${name} `))
    .reduce((longest, name) => (name.length > longest.length ? name : longest), '')

/** The start of the server's sentence of a condition, by its number. */
export const CONDITION = /^condition (?<row>\d+)(?:: | )/

/** The server's sentence of an option a guard must be given. */
export const NEEDS_OPTION = /^the (?<guard>.+) guard needs the option (?<row>.+)$/

/**
 * The server's sentences about a row that begin with no field's key, by the kind of the field, or by `guards` for the
 * options of a guard. `row` is the row's number or name; a name is known as an option by the guard alone.
 */
const OF_ROWS = {
  cases: [/^case (?<row>\d+)(?:: | )/],
  conditions: [CONDITION],
  arguments: [/^(?:The argument |arguments\.)(?<row>.+?) (?:must be |is required)/, / takes no argument named (?<row>.+)$/],
  classes: [/^(?:the )?class "(?<row>.*?)"/, /^a class may not be named (?<row>\w+), /],
  guards: [NEEDS_OPTION, /^the \S+ (?<row>\S+) (?:must be a string|does not compile)$/],
} satisfies Record<string, RegExp[]>

/** The row a sentence of the server is about: its number or its name, which may be ''; null for another sentence. */
export function rowSaid(kind: string, sentence: string): number | string | null {
  const row = (OF_ROWS as Record<string, RegExp[] | undefined>)[kind]
    ?.map((pattern) => pattern.exec(sentence)?.groups?.row)
    .find((one) => one !== undefined)

  return row === undefined ? null : isNumbered(kind) ? Number(row) : row
}

/** A kind whose rows the server tells by their number, from 1; each says the sentences about it. */
export type NumberedKind = 'cases' | 'conditions'

export const isNumbered = (kind: string): kind is NumberedKind => kind === 'cases' || kind === 'conditions'

/** Of the problems said of a node, those about one of its ports. */
export const portProblems = (problems: readonly string[]): string[] => problemsOf(problems, 'the port')
