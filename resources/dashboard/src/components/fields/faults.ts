import { onBeforeUnmount } from 'vue'

/**
 * The faults of the fields a holder draws, by a key of each, said to `report` as one: true while any is at fault, and
 * false once none is, or when the holder goes.
 */
export function useFaults(report: (invalid: boolean) => void): { mark: (key: string, bad: boolean) => void; keep: (kept: (key: string) => boolean) => void } {
  const faults = new Set<string>()
  let reported = false

  function settle(): void {
    if (faults.size > 0 !== reported) {
      reported = faults.size > 0
      report(reported)
    }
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

  onBeforeUnmount(() => {
    if (reported) {
      report(false)
    }
  })

  return { mark, keep }
}
