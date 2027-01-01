import { inject, provide, reactive, readonly, ref, watch, type InjectionKey, type Ref } from 'vue'
import type { Field, Section } from '../types'
import { failureLine, groupLine, SHARED_GROUPS } from './said'

export interface OpenGroups {
  /** Whether a group is open: as the person pressed it last for the type, else the first, or one the page showed. */
  open: (type: string, name: string, first: boolean) => boolean
  /** The person pressed the head. Remembered by type while the page is open. */
  press: (type: string, name: string, first: boolean) => void
  /** The page opens a group of the step chosen now, for a problem or for the focus. Not remembered by type. */
  show: (name: string) => void
  /** Another step is chosen: what the page showed is forgotten. */
  chose: () => void
  /** A problem of the step chosen now is pressed: the piece that draws what its sentence is about shows it. */
  seek: (sentence: string) => void
  /** The sentence sought; null where none is, or a piece has taken it. */
  sought: Readonly<Ref<string | null>>
  taken: () => void
  /** Whether the last check got no answer: until one comes, the page says none of the check's problems. */
  unanswered: () => boolean
}

/** The names of the two groups every type has; they begin with NUL, so that no host's group is named so. */
export const FAILURE_GROUP = '\u0000failure'
export const CONNECTIONS_GROUP = '\u0000connections'

const OPEN_GROUPS: InjectionKey<OpenGroups> = Symbol('open groups')

function openGroups(unanswered: () => boolean = () => false): OpenGroups {
  const pressed = reactive(new Map<string, boolean>())
  const shown = reactive(new Set<string>())
  const sought = ref<string | null>(null)
  const keyOf = (type: string, name: string): string => JSON.stringify([type, name])
  const open: OpenGroups['open'] = (type, name, first) => shown.has(name) || (pressed.get(keyOf(type, name)) ?? first)

  return {
    open,
    press: (type, name, first) => {
      pressed.set(keyOf(type, name), !open(type, name, first))
      shown.delete(name)
    },
    show: (name) => void shown.add(name),
    chose: () => shown.clear(),
    seek: (sentence) => void (sought.value = sentence),
    sought: readonly(sought),
    taken: () => void (sought.value = null),
    unanswered,
  }
}

/** The set a page holds for the pieces under it; `unanswered` tells it of a check that got no answer. */
export function provideOpenGroups(unanswered?: () => boolean): OpenGroups {
  const groups = openGroups(unanswered)
  provide(OPEN_GROUPS, groups)

  return groups
}

/** The page's set, or one of its own for a piece mounted alone. */
export function useOpenGroups(): OpenGroups {
  return inject(OPEN_GROUPS, () => openGroups(), true)
}

/** What the head of a group is given of the set: whether it is open, and what a press does. */
export const foldOf = (
  groups: OpenGroups,
  type: string,
  name: string,
  first = false,
): { open: boolean; onPress: () => void } => ({
  open: groups.open(type, name, first),
  onPress: () => groups.press(type, name, first),
})

type Step = { type: string; config: Record<string, unknown> }

/** The head of a group of the type's own: its words, the line of what the step holds there, and its fold. */
export const groupHead = (
  groups: OpenGroups,
  step: Step,
  section: Section,
  fields: readonly Field[],
  first: boolean,
) => ({
  title: section.title,
  says: section.says,
  line: groupLine(step, section, fields),
  ...foldOf(groups, step.type, section.name, first),
})

/** What frames a part of a step's settings: a plain column by its class, or a group with its head. */
export type PanelFrame = { class: string } | (ReturnType<typeof groupHead> & { id: string; changed?: boolean; problems?: number })

/** The same of "When this step fails", by the fields of failing the type has. */
export const failureHead = (groups: OpenGroups, step: Step, fields: readonly Field[]) => ({
  ...SHARED_GROUPS.failure,
  line: failureLine(step.config, fields),
  ...foldOf(groups, step.type, FAILURE_GROUP),
})

/**
 * Shows each group as its first problem, by its name in `troubles`, comes; every one that has some at the start, and as
 * `step`, which tells the step drawn, is another. After a check with no answer, only for one it had not before that.
 */
export function showTroubled(
  groups: OpenGroups,
  troubles: () => ReadonlyMap<string, readonly string[]>,
  step: () => string = () => '',
): void {
  /** What each group of the step had as a check was last answered. */
  let had: ReadonlyMap<string, readonly string[]> = new Map()

  watch(
    [troubles, step, groups.unanswered] as const,
    ([now, drawn, silent], [before, last]) => {
      const another = drawn !== last
      const kept = another ? new Map<string, readonly string[]>() : had

      for (const [name, problems] of now) {
        const come = another || (before?.get(name) ?? []).length === 0

        if (come && problems.some((problem) => kept.get(name)?.includes(problem) !== true)) {
          groups.show(name)
        }
      }

      had = silent ? kept : now
    },
    { immediate: true },
  )
}
