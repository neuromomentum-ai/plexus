import { shallowRef, watch, type Ref } from 'vue'
import { newest } from './plain'

/**
 * What a read answers for a key, read again when the key changes: null while it is read and where `read` gives nothing to
 * read for the key. The answer for an earlier key is dropped.
 */
export function useLatest<Key, Answer>(key: () => Key, read: (key: Key) => Promise<Answer> | null): Ref<Answer | null> {
  const answer = shallowRef<Answer | null>(null)
  const reads = newest()

  watch(
    key,
    async (asked) => {
      const isNewest = reads.start()
      answer.value = null
      const said = await read(asked)

      if (isNewest()) {
        answer.value = said
      }
    },
    { immediate: true },
  )

  return answer
}
