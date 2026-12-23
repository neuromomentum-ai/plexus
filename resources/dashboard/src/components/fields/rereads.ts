import { watch } from 'vue'
import { jsonRereads } from './values'

/**
 * The rereading of a field that holds a value it also sends: `source` is the value it is given, `reread` is told each one
 * that is not what it last sent or was last given. The returned function says what the field has just sent.
 */
export function useRereads(source: () => unknown, reread: (now: unknown) => void): (sent: unknown) => void {
  let last: { value: unknown } | null = null
  let seen: { value: unknown } = { value: source() }

  watch(source, (now) => {
    const again = jsonRereads(now, last, seen)

    seen = { value: now }

    if (again) {
      last = null
      reread(now)
    }
  })

  return (sent) => {
    last = { value: sent }
  }
}
