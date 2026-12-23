import { effectScope, nextTick, ref, watch } from 'vue'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { configuredAt } from './testing'
import { readsPlace, useResource } from './resource'

beforeEach(() => {
  configuredAt()
})

afterEach(() => {
  vi.unstubAllGlobals()
})

const settle = async () => {
  for (let i = 0; i < 5; i++) {
    await nextTick()
    await Promise.resolve()
  }
}

/** A fetch that never answers: it rejects, as the browser's does, when its signal aborts. */
const hanging = (_url: string, init?: RequestInit) =>
  new Promise<Response>((_, reject) => init?.signal?.addEventListener('abort', () => reject(new DOMException('The read was aborted.', 'AbortError'))))

describe('useResource', () => {
  it('is loading, then ready with the data of a 200', async () => {
    vi.stubGlobal('fetch', vi.fn(async () => new Response('{"a":1}', { status: 200 })))
    const scope = effectScope()
    const r = scope.run(() => useResource<{ a: number }>(() => 'flows'))!

    expect(r.state.value).toBe('loading')
    await settle()
    expect(r.state.value).toBe('ready')
    expect(r.data.value).toEqual({ a: 1 })
    scope.stop()
  })

  it.each([
    [403, 'forbidden'],
    [404, 'missing'],
    [500, 'failed'],
    [422, 'failed'],
  ])('answers %i as %s', async (status, expected) => {
    vi.stubGlobal('fetch', vi.fn(async () => new Response('{}', { status })))
    const scope = effectScope()
    const r = scope.run(() => useResource(() => 'flows'))!
    await settle()
    expect(r.state.value).toBe(expected)
    expect(r.data.value).toBeNull()
    scope.stop()
  })

  it('keeps the sentence of a 422 beside the failed state, and drops it on the next read', async () => {
    const fetchMock = vi
      .fn()
      .mockImplementationOnce(async () => new Response('{"message":"from must be a date as YYYY-MM-DD."}', { status: 422 }))
      .mockImplementationOnce(async () => new Response('{}', { status: 200 }))
    vi.stubGlobal('fetch', fetchMock)
    const scope = effectScope()
    const r = scope.run(() => useResource(() => 'runs'))!
    await settle()
    expect(r.state.value).toBe('failed')
    expect(r.message.value).toBe('from must be a date as YYYY-MM-DD.')

    await r.reload()
    expect(r.state.value).toBe('ready')
    expect(r.message.value).toBeNull()
    scope.stop()
  })

  it('keeps the body of a refusal beside its state, and drops it on the next read that answers', async () => {
    // Fails without: `refused = error instanceof ApiError ? error.body : null` (then `refusal.value = refused`) in useResource() of resource.ts.
    const fetchMock = vi
      .fn()
      .mockImplementationOnce(async () => new Response('{"message":"Not found.","gone":"document"}', { status: 404 }))
      .mockImplementationOnce(async () => new Response('{"ok":true}', { status: 200 }))
    vi.stubGlobal('fetch', fetchMock)
    const scope = effectScope()
    const r = scope.run(() => useResource(() => 'knowledge/faq/documents/3'))!
    await settle()
    expect(r.state.value).toBe('missing')
    expect(r.refusal.value).toEqual({ message: 'Not found.', gone: 'document' })

    await r.reload()
    expect(r.state.value).toBe('ready')
    expect(r.refusal.value).toBeNull()
    scope.stop()
  })

  it('has no sentence when a 500 failed', async () => {
    vi.stubGlobal('fetch', vi.fn(async () => new Response('{"message":"Server error."}', { status: 500 })))
    const scope = effectScope()
    const r = scope.run(() => useResource(() => 'runs'))!
    await settle()
    expect(r.state.value).toBe('failed')
    expect(r.message.value).toBeNull()
    scope.stop()
  })

  describe('a read that got no answer', () => {
    beforeEach(() => {
      vi.useFakeTimers()
    })

    afterEach(() => {
      vi.useRealTimers()
    })

    it('is failed when the network fails twice', async () => {
      const fetchMock = vi.fn(async () => Promise.reject(new TypeError('offline')))
      vi.stubGlobal('fetch', fetchMock)
      const scope = effectScope()
      const r = scope.run(() => useResource(() => 'flows'))!
      await settle()
      await vi.advanceTimersByTimeAsync(1000)
      await settle()
      expect(fetchMock).toHaveBeenCalledTimes(2)
      expect(r.state.value).toBe('failed')
      expect(r.message.value).toBeNull()
      scope.stop()
    })

    it('reads once more after a second, and is ready with the data when that answers', async () => {
      const fetchMock = vi
        .fn()
        .mockImplementationOnce(async () => Promise.reject(new TypeError('offline')))
        .mockImplementationOnce(async () => new Response('{"a":1}', { status: 200 }))
      vi.stubGlobal('fetch', fetchMock)
      const scope = effectScope()
      const r = scope.run(() => useResource<{ a: number }>(() => 'flows'))!
      await settle()
      expect(fetchMock).toHaveBeenCalledTimes(1)
      await vi.advanceTimersByTimeAsync(999)
      expect(fetchMock).toHaveBeenCalledTimes(1)
      await vi.advanceTimersByTimeAsync(1)
      await settle()
      expect(fetchMock).toHaveBeenCalledTimes(2)
      expect(r.state.value).toBe('ready')
      expect(r.data.value).toEqual({ a: 1 })
      scope.stop()
    })

    it('retries a body that was cut off', async () => {
      const cut = new Response(new ReadableStream({ start: (c) => c.error(new TypeError('terminated')) }), { status: 200 })
      const fetchMock = vi
        .fn()
        .mockImplementationOnce(async () => cut)
        .mockImplementationOnce(async () => new Response('{"a":2}', { status: 200 }))
      vi.stubGlobal('fetch', fetchMock)
      const scope = effectScope()
      const r = scope.run(() => useResource<{ a: number }>(() => 'flows'))!
      await settle()
      await vi.advanceTimersByTimeAsync(1000)
      await settle()
      expect(fetchMock).toHaveBeenCalledTimes(2)
      expect(r.data.value).toEqual({ a: 2 })
      scope.stop()
    })

    it('stays loading while it waits and reads again', async () => {
      const fetchMock = vi.fn(async () => Promise.reject(new TypeError('offline')))
      vi.stubGlobal('fetch', fetchMock)
      const scope = effectScope()
      const r = scope.run(() => useResource(() => 'flows'))!
      await settle()
      expect(r.state.value).toBe('loading')
      await vi.advanceTimersByTimeAsync(500)
      expect(r.state.value).toBe('loading')
      scope.stop()
    })

    it.each([
      [403, 'forbidden'],
      [404, 'missing'],
      [422, 'failed'],
      [500, 'failed'],
      [502, 'failed'],
      [503, 'failed'],
    ])('reads an answer of %i once, and is %s', async (status, expected) => {
      const fetchMock = vi.fn(async () => new Response('{}', { status }))
      vi.stubGlobal('fetch', fetchMock)
      const scope = effectScope()
      const r = scope.run(() => useResource(() => 'flows'))!
      await settle()
      await vi.advanceTimersByTimeAsync(5000)
      await settle()
      expect(fetchMock).toHaveBeenCalledTimes(1)
      expect(r.state.value).toBe(expected)
      scope.stop()
    })

    it('does not read the old path again when the path changed during the delay', async () => {
      const fetchMock = vi.fn(async (url: string) => {
        if (url.endsWith('/a')) {
          throw new TypeError('offline')
        }

        return new Response('{"n":"b"}', { status: 200 })
      })
      vi.stubGlobal('fetch', fetchMock)
      const path = ref('a')
      const scope = effectScope()
      const r = scope.run(() => useResource<{ n: string }>(() => path.value))!
      await settle()
      path.value = 'b'
      await settle()
      await vi.advanceTimersByTimeAsync(2000)
      await settle()
      expect(fetchMock.mock.calls.map((c) => c[0])).toEqual(['/plexus/api/a', '/plexus/api/b'])
      expect(r.data.value).toEqual({ n: 'b' })
      scope.stop()
    })

    it('does not read again when the scope stopped during the delay', async () => {
      const fetchMock = vi.fn(async () => Promise.reject(new TypeError('offline')))
      vi.stubGlobal('fetch', fetchMock)
      const scope = effectScope()
      scope.run(() => useResource(() => 'flows'))
      await settle()
      scope.stop()
      await vi.advanceTimersByTimeAsync(2000)
      await settle()
      expect(fetchMock).toHaveBeenCalledTimes(1)
    })

    it('keeps what is shown when a quiet read fails twice', async () => {
      const fetchMock = vi
        .fn()
        .mockImplementationOnce(async () => new Response('{"n":1}', { status: 200 }))
        .mockImplementation(async () => Promise.reject(new TypeError('offline')))
      vi.stubGlobal('fetch', fetchMock)
      const scope = effectScope()
      const r = scope.run(() => useResource<{ n: number }>(() => 'evaluations/1'))!
      await settle()
      const reading = r.reload(true)
      await vi.advanceTimersByTimeAsync(1000)
      await reading
      expect(fetchMock).toHaveBeenCalledTimes(3)
      expect(r.state.value).toBe('ready')
      expect(r.data.value).toEqual({ n: 1 })
      scope.stop()
    })

    it('replaces what is shown when a quiet read fails and then answers', async () => {
      const fetchMock = vi
        .fn()
        .mockImplementationOnce(async () => new Response('{"n":1}', { status: 200 }))
        .mockImplementationOnce(async () => Promise.reject(new TypeError('offline')))
        .mockImplementationOnce(async () => new Response('{"n":2}', { status: 200 }))
      vi.stubGlobal('fetch', fetchMock)
      const scope = effectScope()
      const r = scope.run(() => useResource<{ n: number }>(() => 'evaluations/1'))!
      await settle()
      const reading = r.reload(true)
      await settle()
      expect(r.state.value).toBe('ready')
      expect(r.data.value).toEqual({ n: 1 })
      await vi.advanceTimersByTimeAsync(1000)
      await reading
      expect(r.state.value).toBe('ready')
      expect(r.data.value).toEqual({ n: 2 })
      scope.stop()
    })

    it('does not retry a read that another read superseded while it waited, and answers what the newest read answers', async () => {
      // Fails without: "return latest" where a read finds itself superseded after the retry's wait (resource.ts)
      const fetchMock = vi
        .fn()
        .mockImplementationOnce(async () => new Response('{"n":1}', { status: 200 }))
        .mockImplementationOnce(async () => Promise.reject(new TypeError('offline')))
        .mockImplementationOnce(async () => new Response('{"n":2}', { status: 200 }))
      vi.stubGlobal('fetch', fetchMock)
      const scope = effectScope()
      const r = scope.run(() => useResource<{ n: number }>(() => 'evaluations/1'))!
      await settle()
      const first = r.reload(true)
      await settle()
      await vi.advanceTimersByTimeAsync(500)
      const second = r.reload(true)
      await vi.advanceTimersByTimeAsync(1000)
      expect(await first).toBe(true)
      expect(await second).toBe(true)
      // The page's first read, the first quiet read that got no answer, the second quiet read: the first made no retry.
      expect(fetchMock).toHaveBeenCalledTimes(3)
      expect(r.data.value).toEqual({ n: 2 })
      expect(r.quietFailedAt.value).toBeNull()
      scope.stop()
    })
  })

  it('reads again when the path changes', async () => {
    const fetchMock = vi.fn(async (url: string) => new Response(JSON.stringify({ url }), { status: 200 }))
    vi.stubGlobal('fetch', fetchMock)
    const path = ref('flows/a')
    const scope = effectScope()
    const r = scope.run(() => useResource<{ url: string }>(() => path.value))!
    await settle()
    expect(r.data.value).toEqual({ url: '/plexus/api/flows/a' })

    path.value = 'flows/b'
    await nextTick()
    expect(r.state.value).toBe('loading')
    await settle()
    expect(fetchMock).toHaveBeenCalledTimes(2)
    expect(r.state.value).toBe('ready')
    expect(r.data.value).toEqual({ url: '/plexus/api/flows/b' })
    scope.stop()
  })

  it('ignores a slow answer of a path that was left', async () => {
    let release: (r: Response) => void = () => {}
    const fetchMock = vi
      .fn()
      .mockImplementationOnce(() => new Promise<Response>((resolve) => (release = resolve)))
      .mockImplementationOnce(async () => new Response('{"n":"b"}', { status: 200 }))
    vi.stubGlobal('fetch', fetchMock)
    const path = ref('a')
    const scope = effectScope()
    const r = scope.run(() => useResource<{ n: string }>(() => path.value))!
    await settle()
    path.value = 'b'
    await settle()
    release(new Response('{"n":"a"}', { status: 200 }))
    await settle()
    expect(r.data.value).toEqual({ n: 'b' })
    scope.stop()
  })

  it('reads again on demand', async () => {
    const fetchMock = vi.fn(async () => new Response('{}', { status: 200 }))
    vi.stubGlobal('fetch', fetchMock)
    const scope = effectScope()
    const r = scope.run(() => useResource(() => 'flows'))!
    await settle()
    await r.reload()
    expect(fetchMock).toHaveBeenCalledTimes(2)
    scope.stop()
  })

  it('reads quietly: the state stays ready while it reads, the data is replaced, a failure leaves both as they were', async () => {
    const fetchMock = vi
      .fn()
      .mockImplementationOnce(async () => new Response('{"n":1}', { status: 200 }))
      .mockImplementationOnce(async () => new Response('{"n":2}', { status: 200 }))
      .mockImplementationOnce(async () => new Response('{}', { status: 500 }))
    vi.stubGlobal('fetch', fetchMock)
    const scope = effectScope()
    const r = scope.run(() => useResource<{ n: number }>(() => 'evaluations/1'))!
    await settle()

    const reading = r.reload(true)
    expect(r.state.value).toBe('ready')
    await reading
    expect(r.data.value).toEqual({ n: 2 })

    await r.reload(true)
    expect(r.state.value).toBe('ready')
    expect(r.data.value).toEqual({ n: 2 })
    scope.stop()
  })

  it('reads nothing for a path that is null, and is ready with no data', async () => {
    const fetchMock = vi.fn(async () => new Response('{"n":1}', { status: 200 }))
    vi.stubGlobal('fetch', fetchMock)
    const path = ref<string | null>(null)
    const scope = effectScope()
    const r = scope.run(() => useResource<{ n: number }>(() => path.value))!
    await settle()
    expect(fetchMock).not.toHaveBeenCalled()
    expect(r.state.value).toBe('ready')
    expect(r.data.value).toBeNull()

    path.value = 'x'
    await settle()
    expect(r.data.value).toEqual({ n: 1 })

    path.value = null
    await settle()
    expect(r.state.value).toBe('ready')
    expect(r.data.value).toBeNull()
    scope.stop()
  })

  it('reads loudly when the state is not ready, so a quiet read that supersedes a loud one cannot leave it loading', async () => {
    let release: (r: Response) => void = () => {}
    const fetchMock = vi
      .fn()
      .mockImplementationOnce(async () => new Response('{"n":1}', { status: 200 }))
      .mockImplementationOnce(() => new Promise<Response>((resolve) => (release = resolve)))
      .mockImplementationOnce(async () => new Response('{}', { status: 404 }))
    vi.stubGlobal('fetch', fetchMock)
    const path = ref('evaluations/1')
    const scope = effectScope()
    const r = scope.run(() => useResource<{ n: number }>(() => path.value))!
    await settle()

    path.value = 'evaluations/2'
    await settle()
    expect(r.state.value).toBe('loading')

    await r.reload(true)
    expect(r.state.value).toBe('missing')
    release(new Response('{"n":2}', { status: 200 }))
    await settle()
    expect(r.state.value).toBe('missing')
    scope.stop()
  })
})

describe('useResource: a read nobody waits for is aborted', () => {
  beforeEach(() => {
    vi.useFakeTimers()
  })

  afterEach(() => {
    vi.useRealTimers()
  })

  /** A fetch that plays the given answers in turn and keeps the signal of every call. */
  const playing = (...plays: Array<(url: string, init?: RequestInit) => Promise<Response>>) => {
    const signals: AbortSignal[] = []
    const mock = vi.fn((url: string, init?: RequestInit) => {
      signals.push(init!.signal!)

      return plays[mock.mock.calls.length - 1]!(url, init)
    })
    vi.stubGlobal('fetch', mock)

    return { signals }
  }

  const ok = (n: number) => async () => new Response(`{"n":${n}}`, { status: 200 })

  const start = async (path: () => string | null = () => 'flows/1') => {
    const scope = effectScope()
    const r = scope.run(() => useResource<{ n: number }>(path))!
    await settle()

    return { scope, r }
  }

  it('gives the first read of a page a signal that is not aborted after the answer', async () => {
    // Fails without: the signal given to fetch in get() (api.ts), carried by read() (resource.ts)
    const { signals } = playing(ok(1))
    const { scope, r } = await start()

    expect(r.state.value).toBe('ready')
    expect(signals).toHaveLength(1)
    expect(signals[0]).toBeInstanceOf(AbortSignal)
    expect(signals[0]!.aborted).toBe(false)
    scope.stop()
  })

  it('aborts a loud read that hangs when reload() reads again, and the first answers what the second answers', async () => {
    // Fails without: the abort of the read before it in reload() (resource.ts)
    const { signals } = playing(ok(1), hanging, ok(2))
    const { scope, r } = await start()
    const first = r.reload()
    await settle()
    const second = r.reload()

    expect(signals[1]!.aborted).toBe(true)
    expect(await second).toBe(true)
    expect(await first).toBe(true)
    expect(r.data.value).toEqual({ n: 2 })
    scope.stop()
  })

  it('aborts a quiet read that hangs when a quiet read supersedes it, and leaves quietFailedAt null', async () => {
    // Fails without: the abort of the read before it in reload() (resource.ts)
    const { signals } = playing(ok(1), hanging, ok(2))
    const { scope, r } = await start()
    const first = r.reload(true)
    await settle()
    const second = r.reload(true)

    expect(signals[1]!.aborted).toBe(true)
    expect(await second).toBe(true)
    expect(await first).toBe(true)
    expect(r.quietFailedAt.value).toBeNull()
    expect(r.data.value).toEqual({ n: 2 })
    scope.stop()
  })

  it('returns before the retry\'s wait when a read finds itself superseded', async () => {
    // Fails without: the return before the retry's wait when a read finds itself superseded (resource.ts)
    const { signals } = playing(ok(1), hanging, ok(2))
    const { scope, r } = await start()
    const first = r.reload(true)
    await settle()
    const second = r.reload(true)
    await settle()

    // The second read has answered; the first must be settled now, with no second passing.
    expect(r.data.value).toEqual({ n: 2 })
    expect(signals[1]!.aborted).toBe(true)
    expect(await first).toBe(true)
    expect(await second).toBe(true)
    scope.stop()
  })

  it('aborts the read of a path that was left, and shows the answer of the new path', async () => {
    // Fails without: the abort of the read before it in reload() (resource.ts)
    const path = ref('flows/1')
    const { signals } = playing(hanging, ok(2))
    const { scope, r } = await start(() => path.value)
    path.value = 'flows/2'
    await settle()

    expect(signals[0]!.aborted).toBe(true)
    expect(r.state.value).toBe('ready')
    expect(r.data.value).toEqual({ n: 2 })
    scope.stop()
  })

  it('aborts a read whose scope ended, which answers false and leaves what is shown', async () => {
    // Fails without: the abort on the scope's end (resource.ts)
    const { signals } = playing(ok(1), hanging)
    const { scope, r } = await start()
    const reading = r.reload(true)
    await settle()
    scope.stop()

    expect(signals[1]!.aborted).toBe(true)
    expect(await reading).toBe(false)
    expect(r.state.value).toBe('ready')
    expect(r.data.value).toEqual({ n: 1 })
    expect(r.quietFailedAt.value).toBeNull()
  })

  it('does not abort the read after a superseded one', async () => {
    // Fails without: the abort of the read before it in reload() (resource.ts), made once for each read
    const { signals } = playing(ok(1), hanging, ok(2))
    const { scope, r } = await start()
    const first = r.reload()
    await settle()
    const second = r.reload()
    await second
    await first

    expect(signals[1]!.aborted).toBe(true)
    expect(signals[2]!.aborted).toBe(false)
    scope.stop()
  })

  it('settles both reads to the same answer when a synchronous watcher of the state reloads once', async () => {
    // Fails without: "if (mine === current)" around "latest = reading" in reload() (resource.ts)
    const { signals } = playing(ok(1), ok(2), ok(3))
    const { scope, r } = await start()
    let inner: Promise<boolean> | null = null
    scope.run(() =>
      watch(
        r.state,
        (state) => {
          if (state === 'loading' && inner === null) {
            inner = r.reload()
          }
        },
        { flush: 'sync' },
      ),
    )
    const outer = r.reload()
    const answers = await Promise.all([outer, inner!])

    expect(answers[0]).toBe(answers[1])
    // The watcher's read runs first inside the outer one, so its fetch is the earlier call; the outer read's is aborted.
    expect(signals[1]!.aborted).toBe(false)
    expect(signals[2]!.aborted).toBe(true)
    expect(r.data.value).toEqual({ n: 2 })
    scope.stop()
  })

  it('sends no read and answers false when reload() is called after the scope ended, loud or quiet', async () => {
    // Fails without: the return of false at the top of reload() when the scope has ended (resource.ts)
    const { signals } = playing(ok(1), ok(2), ok(3))
    const { scope, r } = await start()
    scope.stop()
    const loud = await r.reload()
    const quiet = await r.reload(true)

    expect(signals).toHaveLength(1)
    expect(loud).toBe(false)
    expect(quiet).toBe(false)
    expect(r.state.value).toBe('ready')
    expect(r.data.value).toEqual({ n: 1 })
  })

  it('answers false and keeps what it holds when reload() is called after the scope ended for a path that is null by then', async () => {
    // Fails without: the return of false at the top of reload() when the scope has ended (resource.ts)
    const { signals } = playing(ok(1))
    const path = ref<string | null>('flows/1')
    const { scope, r } = await start(() => path.value)
    scope.stop()
    path.value = null
    const answered = await r.reload()

    expect(answered).toBe(false)
    expect(r.data.value).toEqual({ n: 1 })
    expect(r.readAt.value).not.toBeNull()
    expect(signals).toHaveLength(1)
  })
})

describe('useResource: when a quiet read last failed', () => {
  beforeEach(() => {
    vi.useFakeTimers()
  })

  afterEach(() => {
    vi.useRealTimers()
  })

  const start = async (fetchMock: ReturnType<typeof vi.fn>) => {
    vi.stubGlobal('fetch', fetchMock)
    const scope = effectScope()
    const r = scope.run(() => useResource<{ n: number }>(() => 'flows/1'))!
    await settle()

    return { scope, r }
  }

  it('is null to begin with, and after a quiet read that succeeds', async () => {
    const { scope, r } = await start(vi.fn(async () => new Response('{"n":1}', { status: 200 })))
    expect(r.quietFailedAt.value).toBeNull()
    await r.reload(true)
    expect(r.quietFailedAt.value).toBeNull()
    scope.stop()
  })

  it('is set to the time of the failure when a quiet read fails after its retry', async () => {
    vi.setSystemTime(new Date('2026-12-08T10:00:00Z'))
    const fetchMock = vi
      .fn()
      .mockImplementationOnce(async () => new Response('{"n":1}', { status: 200 }))
      .mockImplementation(async () => Promise.reject(new TypeError('offline')))
    const { scope, r } = await start(fetchMock)
    const reading = r.reload(true)
    await settle()
    expect(r.quietFailedAt.value).toBeNull()
    await vi.advanceTimersByTimeAsync(1000)
    await reading
    expect(r.quietFailedAt.value).toEqual(new Date('2026-12-08T10:00:01Z'))
    expect(r.state.value).toBe('ready')
    expect(r.data.value).toEqual({ n: 1 })
    scope.stop()
  })

  it('is set at once by a quiet 500, with no retry', async () => {
    vi.setSystemTime(new Date('2026-12-08T10:00:00Z'))
    const fetchMock = vi
      .fn()
      .mockImplementationOnce(async () => new Response('{"n":1}', { status: 200 }))
      .mockImplementation(async () => new Response('{}', { status: 500 }))
    const { scope, r } = await start(fetchMock)
    await r.reload(true)
    expect(fetchMock).toHaveBeenCalledTimes(2)
    expect(r.quietFailedAt.value).toEqual(new Date('2026-12-08T10:00:00Z'))
    scope.stop()
  })

  it('is cleared by the next read that gets an answer', async () => {
    const fetchMock = vi
      .fn()
      .mockImplementationOnce(async () => new Response('{"n":1}', { status: 200 }))
      .mockImplementationOnce(async () => new Response('{}', { status: 500 }))
      .mockImplementationOnce(async () => new Response('{"n":2}', { status: 200 }))
    const { scope, r } = await start(fetchMock)
    await r.reload(true)
    expect(r.quietFailedAt.value).not.toBeNull()
    await r.reload(true)
    expect(r.quietFailedAt.value).toBeNull()
    expect(r.data.value).toEqual({ n: 2 })
    scope.stop()
  })

  it('is not set by a loud read that fails', async () => {
    const { scope, r } = await start(vi.fn(async () => new Response('{}', { status: 500 })))
    expect(r.state.value).toBe('failed')
    expect(r.quietFailedAt.value).toBeNull()
    await r.reload()
    expect(r.quietFailedAt.value).toBeNull()
    scope.stop()
  })

  /** A read whose answer the test gives when it likes. */
  const held = () => {
    let give: (response: Response) => void = () => undefined
    const answer = new Promise<Response>((resolve) => {
      give = resolve
    })

    return { answer, give: (status: number) => give(new Response('{}', { status })) }
  }

  it('is not set by a quiet failure that arrives after the path changed', async () => {
    const late = held()
    const fetchMock = vi
      .fn()
      .mockImplementationOnce(async () => new Response('{"n":1}', { status: 200 }))
      .mockImplementationOnce(() => late.answer)
      .mockImplementation(async () => new Response('{"n":2}', { status: 200 }))
    vi.stubGlobal('fetch', fetchMock)
    const path = ref('flows/1')
    const scope = effectScope()
    const r = scope.run(() => useResource<{ n: number }>(() => path.value))!
    await settle()
    const reading = r.reload(true)
    path.value = 'flows/2'
    await nextTick()
    late.give(500)
    await reading
    await settle()
    expect(r.quietFailedAt.value).toBeNull()
    scope.stop()
  })

  it('is not set by a quiet failure that arrives after the scope ended', async () => {
    const late = held()
    const fetchMock = vi
      .fn()
      .mockImplementationOnce(async () => new Response('{"n":1}', { status: 200 }))
      .mockImplementationOnce(() => late.answer)
    vi.stubGlobal('fetch', fetchMock)
    const scope = effectScope()
    const r = scope.run(() => useResource<{ n: number }>(() => 'flows/1'))!
    await settle()
    const reading = r.reload(true)
    scope.stop()
    late.give(500)
    await reading
    expect(r.quietFailedAt.value).toBeNull()
  })

  it('is cleared when the path becomes null', async () => {
    const fetchMock = vi
      .fn()
      .mockImplementationOnce(async () => new Response('{"n":1}', { status: 200 }))
      .mockImplementation(async () => new Response('{}', { status: 500 }))
    vi.stubGlobal('fetch', fetchMock)
    const path = ref<string | null>('flows/1')
    const scope = effectScope()
    const r = scope.run(() => useResource<{ n: number }>(() => path.value))!
    await settle()
    await r.reload(true)
    expect(r.quietFailedAt.value).not.toBeNull()
    path.value = null
    await settle()
    expect(r.quietFailedAt.value).toBeNull()
    scope.stop()
  })
})

describe('useResource: what reload answers', () => {
  beforeEach(() => {
    vi.useFakeTimers()
  })

  afterEach(() => {
    vi.useRealTimers()
  })

  const held = () => {
    let give: (response: Response) => void = () => undefined
    const answer = new Promise<Response>((resolve) => {
      give = resolve
    })

    return { answer, give: (status: number, body = '{}') => give(new Response(body, { status })) }
  }

  const start = async (fetchMock: ReturnType<typeof vi.fn>, path: () => string | null = () => 'flows/1') => {
    vi.stubGlobal('fetch', fetchMock)
    const scope = effectScope()
    const r = scope.run(() => useResource<{ n: number }>(path))!
    await settle()

    return { scope, r }
  }

  it('answers true after a 200', async () => {
    // Fails without: reload()'s boolean in resource.ts
    const { scope, r } = await start(vi.fn(async () => new Response('{"n":1}', { status: 200 })))
    expect(await r.reload()).toBe(true)
    scope.stop()
  })

  it('answers true for a path that is null', async () => {
    // Fails without: reload()'s boolean in resource.ts
    const { scope, r } = await start(vi.fn(), () => null)
    expect(await r.reload()).toBe(true)
    scope.stop()
  })

  it('answers false after a loud 500', async () => {
    // Fails without: reload()'s boolean in resource.ts
    const { scope, r } = await start(vi.fn(async () => new Response('{}', { status: 500 })))
    expect(await r.reload()).toBe(false)
    scope.stop()
  })

  it('answers false after a quiet 500, and keeps what is shown', async () => {
    // Fails without: reload()'s boolean in resource.ts
    const fetchMock = vi
      .fn()
      .mockImplementationOnce(async () => new Response('{"n":1}', { status: 200 }))
      .mockImplementation(async () => new Response('{}', { status: 500 }))
    const { scope, r } = await start(fetchMock)
    expect(await r.reload(true)).toBe(false)
    expect(r.state.value).toBe('ready')
    expect(r.data.value).toEqual({ n: 1 })
    scope.stop()
  })

  it('answers true when the network fails once and the retry answers', async () => {
    // Fails without: reload()'s boolean in resource.ts
    const fetchMock = vi
      .fn()
      .mockImplementationOnce(async () => new Response('{"n":1}', { status: 200 }))
      .mockImplementationOnce(async () => Promise.reject(new TypeError('offline')))
      .mockImplementationOnce(async () => new Response('{"n":2}', { status: 200 }))
    const { scope, r } = await start(fetchMock)
    const reading = r.reload(true)
    await vi.advanceTimersByTimeAsync(1000)
    expect(await reading).toBe(true)
    expect(r.data.value).toEqual({ n: 2 })
    scope.stop()
  })

  it('answers false when the network fails twice', async () => {
    // Fails without: reload()'s boolean in resource.ts
    const { scope, r } = await start(vi.fn(async () => Promise.reject(new TypeError('offline'))))
    await vi.advanceTimersByTimeAsync(1000)
    const reading = r.reload()
    await vi.advanceTimersByTimeAsync(1000)
    expect(await reading).toBe(false)
    scope.stop()
  })

  it('a superseded read answers what the read that superseded it answers: true', async () => {
    // Fails without: reload()'s boolean in resource.ts
    const first = held()
    const fetchMock = vi
      .fn()
      .mockImplementationOnce(async () => new Response('{"n":1}', { status: 200 }))
      .mockImplementationOnce(() => first.answer)
      .mockImplementationOnce(async () => new Response('{"n":2}', { status: 200 }))
    const { scope, r } = await start(fetchMock)
    const superseded = r.reload(true)
    const newest = r.reload(true)
    await settle()
    first.give(500)
    expect(await superseded).toBe(true)
    expect(await newest).toBe(true)
    expect(r.data.value).toEqual({ n: 2 })
    scope.stop()
  })

  it('a superseded read answers what the read that superseded it answers: false', async () => {
    // Fails without: reload()'s boolean in resource.ts
    const first = held()
    const fetchMock = vi
      .fn()
      .mockImplementationOnce(async () => new Response('{"n":1}', { status: 200 }))
      .mockImplementationOnce(() => first.answer)
      .mockImplementationOnce(async () => new Response('{}', { status: 500 }))
    const { scope, r } = await start(fetchMock)
    const superseded = r.reload(true)
    const newest = r.reload(true)
    await settle()
    first.give(200, '{"n":2}')
    expect(await superseded).toBe(false)
    expect(await newest).toBe(false)
    expect(r.data.value).toEqual({ n: 1 })
    scope.stop()
  })

  it('answers false when the scope ended while it read', async () => {
    // Fails without: reload()'s boolean in resource.ts
    const late = held()
    const fetchMock = vi
      .fn()
      .mockImplementationOnce(async () => new Response('{"n":1}', { status: 200 }))
      .mockImplementationOnce(() => late.answer)
    const { scope, r } = await start(fetchMock)
    const reading = r.reload(true)
    scope.stop()
    late.give(200, '{"n":2}')
    expect(await reading).toBe(false)
  })
})

describe('useResource: readAt', () => {
  beforeEach(() => {
    vi.useFakeTimers()
  })

  afterEach(() => {
    vi.useRealTimers()
  })

  const at = (clock: string) => new Date(`2026-12-08T${clock}`).getTime()

  const start = async (fetchMock: ReturnType<typeof vi.fn>, path: () => string | null = () => 'flows/1') => {
    vi.stubGlobal('fetch', fetchMock)
    const scope = effectScope()
    const r = scope.run(() => useResource<{ n: number }>(path))!
    await settle()

    return { scope, r }
  }

  it('is null to begin with', () => {
    // Fails without: readAt in resource.ts
    vi.stubGlobal('fetch', vi.fn(() => new Promise<Response>(() => {})))
    const scope = effectScope()
    const r = scope.run(() => useResource<{ n: number }>(() => 'flows/1'))!
    expect(r.readAt.value).toBeNull()
    scope.stop()
  })

  it('is the time the answer came', async () => {
    // Fails without: readAt in resource.ts
    vi.setSystemTime(at('10:42:00'))
    const { scope, r } = await start(vi.fn(async () => new Response('{"n":1}', { status: 200 })))
    expect(r.readAt.value?.getTime()).toBe(at('10:42:00'))
    scope.stop()
  })

  it('is kept by a quiet read that fails', async () => {
    // Fails without: readAt in resource.ts
    vi.setSystemTime(at('10:42:00'))
    const fetchMock = vi
      .fn()
      .mockImplementationOnce(async () => new Response('{"n":1}', { status: 200 }))
      .mockImplementation(async () => new Response('{}', { status: 500 }))
    const { scope, r } = await start(fetchMock)
    vi.setSystemTime(at('10:50:00'))
    await r.reload(true)
    expect(r.quietFailedAt.value).not.toBeNull()
    expect(r.readAt.value?.getTime()).toBe(at('10:42:00'))
    scope.stop()
  })

  it('is replaced by the next read that answers', async () => {
    // Fails without: readAt in resource.ts
    vi.setSystemTime(at('10:42:00'))
    const fetchMock = vi
      .fn()
      .mockImplementationOnce(async () => new Response('{"n":1}', { status: 200 }))
      .mockImplementation(async () => new Response('{"n":2}', { status: 200 }))
    const { scope, r } = await start(fetchMock)
    vi.setSystemTime(at('10:50:00'))
    await r.reload(true)
    expect(r.readAt.value?.getTime()).toBe(at('10:50:00'))
    scope.stop()
  })

  it('is null after a loud read that fails', async () => {
    // Fails without: readAt in resource.ts
    vi.setSystemTime(at('10:42:00'))
    const fetchMock = vi
      .fn()
      .mockImplementationOnce(async () => new Response('{"n":1}', { status: 200 }))
      .mockImplementation(async () => new Response('{}', { status: 500 }))
    const { scope, r } = await start(fetchMock)
    await r.reload()
    expect(r.state.value).toBe('failed')
    expect(r.data.value).toBeNull()
    expect(r.readAt.value).toBeNull()
    scope.stop()
  })

  it('is null for a path that is null', async () => {
    // Fails without: readAt in resource.ts
    const { scope, r } = await start(vi.fn(), () => null)
    expect(r.state.value).toBe('ready')
    expect(r.readAt.value).toBeNull()
    scope.stop()
  })

  it('a synchronous watcher of data sees the new time', async () => {
    // Fails without: readAt set before data
    vi.setSystemTime(at('10:42:00'))
    const fetchMock = vi
      .fn()
      .mockImplementationOnce(async () => new Response('{"n":1}', { status: 200 }))
      .mockImplementation(async () => new Response('{"n":2}', { status: 200 }))
    vi.stubGlobal('fetch', fetchMock)
    const scope = effectScope()
    const seen: Array<number | undefined> = []
    const r = scope.run(() => {
      const resource = useResource<{ n: number }>(() => 'flows/1')
      watch(resource.data, () => seen.push(resource.readAt.value?.getTime()), { flush: 'sync' })

      return resource
    })!
    await settle()
    vi.setSystemTime(at('10:50:00'))
    await r.reload(true)
    expect(seen).toEqual([at('10:42:00'), at('10:50:00')])
    scope.stop()
  })
})

describe('useResource: a quiet read ends at its limit', () => {
  beforeEach(() => {
    vi.useFakeTimers()
  })

  afterEach(() => {
    vi.useRealTimers()
  })

  /** A fetch that plays the given answers in turn and keeps the signal of every call. */
  const playing = (...plays: Array<(url: string, init?: RequestInit) => Promise<Response>>) => {
    const signals: AbortSignal[] = []
    const mock = vi.fn((url: string, init?: RequestInit) => {
      signals.push(init!.signal!)

      return plays[mock.mock.calls.length - 1]!(url, init)
    })
    vi.stubGlobal('fetch', mock)

    return { signals, mock }
  }

  const ok = (n: number) => async () => new Response(`{"n":${n}}`, { status: 200 })

  /** An answer that comes after the given time. */
  const after = (ms: number, n: number) => () => new Promise<Response>((resolve) => setTimeout(() => resolve(new Response(`{"n":${n}}`, { status: 200 })), ms))

  const noAnswer = async (): Promise<Response> => {
    throw new TypeError('Failed to fetch')
  }

  /** Whether a promise has settled yet, without waiting for it. */
  const settled = async (promise: Promise<unknown>) => await Promise.race([promise.then(() => true), settle().then(() => false)])

  const start = async () => {
    const scope = effectScope()
    const r = scope.run(() => useResource<{ n: number }>(() => 'flows/1'))!
    await settle()

    return { scope, r }
  }

  it('ends a quiet read that hangs at 10 000 ms: false, quietFailedAt set, what is shown kept, no second attempt', async () => {
    // Fails without: the limit's timer of a quiet read in read() (resource.ts)
    // Fails without: "if (timedOut) throw" before the retry's wait (resource.ts)
    const { signals, mock } = playing(ok(1), hanging)
    const { scope, r } = await start()
    const readAt = r.readAt.value
    const reading = r.reload(true)

    await vi.advanceTimersByTimeAsync(9_999)
    expect(r.quietFailedAt.value).toBeNull()
    expect(await settled(reading)).toBe(false)
    expect(signals[1]!.aborted).toBe(false)

    await vi.advanceTimersByTimeAsync(1)
    expect(await settled(reading)).toBe(true)
    expect(await reading).toBe(false)
    expect(r.quietFailedAt.value).toBeInstanceOf(Date)
    expect(r.data.value).toEqual({ n: 1 })
    expect(r.readAt.value).toBe(readAt)
    expect(r.state.value).toBe('ready')
    expect(signals[1]!.aborted).toBe(true)
    expect(mock).toHaveBeenCalledTimes(2)

    await vi.advanceTimersByTimeAsync(2_000)
    expect(mock).toHaveBeenCalledTimes(2)
    scope.stop()
  })

  it('gives a loud read no limit: reload() hangs on', async () => {
    // Fails without: the limit's timer started only for a quiet read in read() (resource.ts)
    const { signals } = playing(ok(1), hanging)
    const { scope, r } = await start()
    const reading = r.reload()

    await vi.advanceTimersByTimeAsync(60_000)
    expect(r.state.value).toBe('loading')
    expect(signals[1]!.aborted).toBe(false)
    expect(await settled(reading)).toBe(false)
    scope.stop()
  })

  it('gives a quiet read of a failed resource no limit either: it is a loud read', async () => {
    // Fails without: the limit's timer started only for a quiet read in read() (resource.ts)
    const { signals } = playing(async () => new Response('{}', { status: 500 }), hanging)
    const { scope, r } = await start()
    expect(r.state.value).toBe('failed')
    const reading = r.reload(true)

    await vi.advanceTimersByTimeAsync(60_000)
    expect(r.state.value).toBe('loading')
    expect(signals[1]!.aborted).toBe(false)
    expect(await settled(reading)).toBe(false)
    scope.stop()
  })

  it('leaves an answer at 9 000 ms alone when the ten seconds pass', async () => {
    // Fails without: the timer cleared when the read ends (resource.ts)
    const { signals } = playing(ok(1), after(9_000, 2))
    const { scope, r } = await start()
    const first = r.reload(true)

    await vi.advanceTimersByTimeAsync(9_000)
    expect(await first).toBe(true)
    expect(r.data.value).toEqual({ n: 2 })
    expect(r.quietFailedAt.value).toBeNull()

    for (const _ of [1_000, 10_000]) {
      await vi.advanceTimersByTimeAsync(_)
      expect(signals[1]!.aborted).toBe(false)
      expect(r.quietFailedAt.value).toBeNull()
      expect(r.data.value).toEqual({ n: 2 })
      expect(r.state.value).toBe('ready')
    }
    scope.stop()
  })

  it('gives a second quiet read, started at 9 500 ms, its own ten seconds', async () => {
    // Fails without: the limit's timer of a quiet read in read() (resource.ts), "if (timedOut) throw" before the retry's wait (resource.ts)
    const { signals } = playing(ok(1), after(9_000, 2), hanging)
    const { scope, r } = await start()
    const first = r.reload(true)

    await vi.advanceTimersByTimeAsync(9_000)
    expect(await first).toBe(true)
    await vi.advanceTimersByTimeAsync(500)
    const second = r.reload(true)

    await vi.advanceTimersByTimeAsync(500)
    expect(r.quietFailedAt.value).toBeNull()
    expect(signals[2]!.aborted).toBe(false)

    await vi.advanceTimersByTimeAsync(9_499)
    expect(r.quietFailedAt.value).toBeNull()
    expect(await settled(second)).toBe(false)

    await vi.advanceTimersByTimeAsync(1)
    expect(await settled(second)).toBe(true)
    expect(await second).toBe(false)
    expect(r.quietFailedAt.value).toBeInstanceOf(Date)
    expect(signals[2]!.aborted).toBe(true)
    scope.stop()
  })

  it('ends at 10 000 ms from its start a read whose first attempt failed fast and whose retry hangs', async () => {
    // Fails without: one timer for the whole read, started with its first attempt, in read() (resource.ts): a timer started again for the retry ends the read at 11 000 ms
    const { mock } = playing(ok(1), noAnswer, hanging)
    const { scope, r } = await start()
    const reading = r.reload(true)

    await vi.advanceTimersByTimeAsync(9_999)
    expect(mock).toHaveBeenCalledTimes(3)
    expect(await settled(reading)).toBe(false)
    expect(r.quietFailedAt.value).toBeNull()

    await vi.advanceTimersByTimeAsync(1)
    expect(await settled(reading)).toBe(true)
    expect(await reading).toBe(false)
    expect(r.quietFailedAt.value).toBeInstanceOf(Date)
    expect(mock).toHaveBeenCalledTimes(3)
    scope.stop()
  })

  it('still shows the answer of a retry after a fast failure with no HTTP answer', async () => {
    // Fails without: the retry's wait and second attempt of read() (resource.ts)
    const { mock } = playing(ok(1), noAnswer, ok(2))
    const { scope, r } = await start()
    const reading = r.reload(true)

    await vi.advanceTimersByTimeAsync(1_000)
    expect(await reading).toBe(true)
    expect(r.data.value).toEqual({ n: 2 })
    expect(r.quietFailedAt.value).toBeNull()
    expect(mock).toHaveBeenCalledTimes(3)
    scope.stop()
  })

  it('ends at 10 000 ms a read whose head came in time and whose body hangs', async () => {
    // Fails without: the limit's timer of a quiet read in read() (resource.ts), "if (timedOut) throw" before the retry's wait (resource.ts): a body cut by the limit would be read once more
    const slowBody = (_url: string, init?: RequestInit) =>
      new Promise<Response>((resolve) =>
        setTimeout(
          () =>
            resolve({
              ok: true,
              status: 200,
              json: () => new Promise((_, reject) => init!.signal!.addEventListener('abort', () => reject(new DOMException('The read was aborted.', 'AbortError')))),
            } as unknown as Response),
          1_000,
        ),
      )
    const { signals } = playing(ok(1), slowBody)
    const { scope, r } = await start()
    const reading = r.reload(true)

    await vi.advanceTimersByTimeAsync(9_999)
    expect(await settled(reading)).toBe(false)
    expect(r.quietFailedAt.value).toBeNull()

    await vi.advanceTimersByTimeAsync(1)
    expect(await settled(reading)).toBe(true)
    expect(await reading).toBe(false)
    expect(r.quietFailedAt.value).toBeInstanceOf(Date)
    expect(signals[1]!.aborted).toBe(true)
    scope.stop()
  })

  it('does not let the timer of a superseded quiet read touch the quiet read that answered', async () => {
    // Fails without: the timer aborting this read's own controller, not the newest one, in read() (resource.ts), and the timer cleared when the read ends (resource.ts)
    // The first read's connection ignores its signal, so it never ends and its timer is still there at 10 000 ms.
    const stuck = () => new Promise<Response>(() => {})
    const { signals } = playing(ok(1), stuck, ok(2))
    const { scope, r } = await start()
    const first = r.reload(true)

    await vi.advanceTimersByTimeAsync(5_000)
    const second = r.reload(true)
    expect(await second).toBe(true)
    expect(await settled(first)).toBe(false)

    await vi.advanceTimersByTimeAsync(10_000)
    expect(r.quietFailedAt.value).toBeNull()
    expect(r.data.value).toEqual({ n: 2 })
    expect(signals[2]!.aborted).toBe(false)
    scope.stop()
  })

  it('does not fail a quiet read whose scope ended at 5 000 ms', async () => {
    // A guard: no one line of read() makes it fail. It holds the claim that a read whose scope ended is not failed by its timer, which the scope check after the read and the cleared timer each already secure.
    playing(ok(1), hanging)
    const { scope, r } = await start()
    const reading = r.reload(true)

    await vi.advanceTimersByTimeAsync(5_000)
    scope.stop()
    expect(await reading).toBe(false)

    await vi.advanceTimersByTimeAsync(10_000)
    expect(r.quietFailedAt.value).toBeNull()
  })
})

describe('readsPlace', () => {
  // Fails without: a page showing its form, or the wrong place, while one of the things it reads is loading, failed or forbidden.
  it('names loading first, then failed, then forbidden, and nothing when none of those', () => {
    expect(readsPlace(['failed', 'loading', 'forbidden'])).toEqual({ state: 'loading', sentence: null })
    expect(readsPlace(['forbidden', 'failed', 'ready'])).toEqual({ state: 'failed', sentence: null })
    expect(readsPlace(['ready', 'forbidden'])).toEqual({ state: 'forbidden', sentence: null })
    expect(readsPlace(['ready', 'missing'])).toBeNull()
  })
})
