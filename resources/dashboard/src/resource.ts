import { onScopeDispose, ref, watch } from 'vue'
import { ApiError, get } from './api'

/**
 * How long a quiet read waits for its answer, body included. It is under the poll's `READ_LIMIT_MS`, so a quiet read
 * ends before the poll's timer would read over it. A loud read has no limit.
 */
export const QUIET_READ_LIMIT_MS = 10_000

/** How long a read that got no answer waits before it is tried once more. */
const RETRY_AFTER_MS = 1000

export type ResourceState = 'loading' | 'ready' | 'forbidden' | 'missing' | 'failed'

/**
 * Reads a path of the API, and again when it changes (the answer of a path left is dropped); a null path is ready with
 * no data. A quiet read keeps the state, and what is shown when it fails; a read with no HTTP answer is retried once
 * after a second. `reload` answers whether its read came back; after the scope ends it sends nothing and answers false.
 */
export function useResource<T>(path: () => string | null) {
  const data = ref<T | null>(null)
  /** When what `data` holds was read: set before `data` in the same turn, and null whenever `data` is null. A quiet read that fails leaves it. */
  const readAt = ref<Date | null>(null)
  const state = ref<ResourceState>('loading')
  /** The API's sentence when it refused the request as wrong (a 422), beside the failed state. */
  const message = ref<string | null>(null)
  /** The parsed body of an answer whose status refused the read (a 404 that says what is gone, among them); null for any other. */
  const refusal = ref<unknown>(null)
  /** When a quiet read last failed (after its retry, at once for an answer with a status, or at once, with no retry, when it reached `QUIET_READ_LIMIT_MS`); null until then, and again after the next read that gets an answer. */
  const quietFailedAt = ref<Date | null>(null)
  let current = 0
  let live = true

  /** The newest read, which a read that finds itself superseded answers with. */
  let latest: Promise<boolean> = Promise.resolve(true)

  /** The newest read's: aborted when another read supersedes it or the scope ends. */
  let newest: AbortController | null = null

  function reload(quiet = false): Promise<boolean> {
    // After the scope has ended nobody would be shown the answer, and the abort at the scope's end has already passed.
    if (!live) {
      return Promise.resolve(false)
    }

    const mine = ++current
    newest?.abort()
    const mineController = new AbortController()
    newest = mineController
    const reading = read(mine, quiet, mineController)

    // A read that a synchronous watcher started inside read() is newer, and has already set `latest`.
    if (mine === current) {
      latest = reading
    }

    return reading
  }

  async function read(mine: number, quiet: boolean, controller: AbortController): Promise<boolean> {
    const where = path()

    if (where === null) {
      readAt.value = null
      data.value = null
      state.value = 'ready'
      message.value = null
      refusal.value = null
      quietFailedAt.value = null

      return true
    }

    // A quiet read of a page that is not ready is a loud one: it may have superseded the read that would set the state.
    const loud = !quiet || state.value !== 'ready'

    if (loud) {
      state.value = 'loading'
    }

    let next: ResourceState = 'ready'
    let answer: T | null = null
    let sentence: string | null = null
    let refused: unknown = null

    // A quiet read is ended at its limit: the timer aborts this read's own controller, and a read it ended is final.
    let timedOut = false
    const limit = loud
      ? null
      : setTimeout(() => {
          timedOut = true
          controller.abort()
        }, QUIET_READ_LIMIT_MS)

    try {
      try {
        answer = await get<T>(where, controller.signal)
      } catch (error) {
        // No HTTP answer (the network dropped, or a body was cut off): try once more. An answer with a status is final.
        if (error instanceof ApiError) {
          throw error
        }

        // A read that was superseded, or whose scope ended, is not tried again: it was aborted, and nobody waits for it.
        // One that reached its limit is final, as an answer with a status is.
        if (mine !== current) {
          return latest
        }

        if (!live) {
          return false
        }

        if (timedOut) {
          throw error
        }

        await new Promise((resolve) => setTimeout(resolve, RETRY_AFTER_MS))

        if (mine !== current) {
          return latest
        }

        if (!live) {
          return false
        }

        answer = await get<T>(where, controller.signal)
      }
    } catch (error) {
      sentence = error instanceof ApiError ? error.sentence : null
      refused = error instanceof ApiError ? error.body : null
      next = error instanceof ApiError && error.status === 403 ? 'forbidden' : error instanceof ApiError && error.status === 404 ? 'missing' : 'failed'
    } finally {
      clearTimeout(limit ?? undefined)
    }

    if (mine !== current) {
      return latest
    }

    if (!live) {
      return false
    }

    if (!loud && next !== 'ready') {
      quietFailedAt.value = new Date()

      return false
    }

    readAt.value = answer === null ? null : new Date()
    data.value = answer
    state.value = next
    message.value = sentence
    refusal.value = refused
    quietFailedAt.value = null

    return next === 'ready'
  }

  watch(path, () => reload(), { immediate: true })
  onScopeDispose(() => {
    live = false
    newest?.abort()
  })

  return { data, readAt, state, message, refusal, quietFailedAt, reload }
}

/** What a page shows in place of its form while one of the things it reads is loading, failed or forbidden, in that order; null when none is. */
export function readsPlace(reads: readonly ResourceState[]): { state: ResourceState; sentence: null } | null {
  for (const state of ['loading', 'failed', 'forbidden'] as const) {
    if (reads.includes(state)) {
      return { state, sentence: null }
    }
  }

  return null
}
