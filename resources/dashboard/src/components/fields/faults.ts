import { onBeforeUnmount, watch } from 'vue'

/** Says a state of fault only when it differs from the one said last, and takes it back with `leave`. */
function reporter(emit: (invalid: boolean) => void): { say: (invalid: boolean) => void; leave: () => void } {
  let reported = false

  return {
    say(invalid) {
      if (invalid !== reported) {
        reported = invalid
        emit(invalid)
      }
    },
    leave() {
      if (reported) {
        reported = false
        emit(false)
      }
    },
  }
}

/** The state of fault a holder reports by hand after each edit: said when it differs from the last one said, never taken back. */
export const invalidOnce = (emit: (invalid: boolean) => void): ((invalid: boolean) => void) => reporter(emit).say

/** Whether `source` holds a fault, said at once and on each change, and said false when the holder goes while at fault. */
export function reportInvalid(source: () => boolean, emit: (invalid: boolean) => void): void {
  const { say, leave } = reporter(emit)

  watch(source, say, { immediate: true, flush: 'sync' })
  onBeforeUnmount(leave)
}

/**
 * The faults of the fields a holder draws, by a key of each, said to `report` as one: true while any is at fault, and
 * false once none is, or when the holder goes.
 */
export function useFaults(report: (invalid: boolean) => void): { mark: (key: string, bad: boolean) => void; keep: (kept: (key: string) => boolean) => void } {
  const faults = new Set<string>()
  const { say, leave } = reporter(report)

  const settle = (): void => say(faults.size > 0)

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

  onBeforeUnmount(leave)

  return { mark, keep }
}
