import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { ApiError, apiUrl, failureOf, get, gotNoAnswer, isSessionEnded, messageOf, namesVersion, outcomeOfSend, patch, post, postKeyed, postRaw, put, remove, stampOf, stateOf, told, under, UnreadAnswer, writeRefusal } from './api'
import { configuredAt } from './testing'

/** A body whose connection is lost once `begun` has come. */
function cutOff(begun: string): ReadableStream<Uint8Array> {
  let sent = false

  return new ReadableStream({
    pull(controller) {
      if (sent) {
        controller.error(new TypeError('network error'))
      } else {
        sent = true
        controller.enqueue(new TextEncoder().encode(begun))
      }
    },
  })
}

beforeEach(() => {
  configuredAt('/plexus')
})

afterEach(() => {
  vi.unstubAllGlobals()
  document.cookie = 'XSRF-TOKEN=; expires=Thu, 01 Jan 1970 00:00:00 GMT'
})

describe('api', () => {
  it('builds an address under the dashboard path', () => {
    expect(apiUrl('registry')).toBe('/plexus/api/registry')
    expect(apiUrl('/runs/12')).toBe('/plexus/api/runs/12')
  })

  it('follows a path of several segments', () => {
    configuredAt('/admin/flows-ui')
    expect(apiUrl('registry')).toBe('/admin/flows-ui/api/registry')
  })

  it('does not build a protocol-relative address when the dashboard is at the root', () => {
    configuredAt('/')
    expect(apiUrl('registry')).toBe('/api/registry')
  })

  it('throws the status of an answer that is not 2xx', async () => {
    vi.stubGlobal('fetch', vi.fn(async () => new Response('{"message":"Forbidden."}', { status: 403 })))
    await expect(get('registry')).rejects.toMatchObject({ name: 'ApiError', status: 403 })
  })

  it('carries the sentence of a 422', async () => {
    vi.stubGlobal('fetch', vi.fn(async () => new Response('{"message":"status must be running, done or failed."}', { status: 422 })))
    await expect(get('runs')).rejects.toMatchObject({ status: 422, sentence: 'status must be running, done or failed.' })
  })

  it('throws an UnreadAnswer with the status of a 2xx whose body is not JSON, and it is no ApiError', async () => {
    // Fails without: `throw new UnreadAnswer(response.status)` in requestStatus() of api.ts.
    vi.stubGlobal('fetch', vi.fn(async () => new Response('<html>OK</html>', { status: 200, headers: { 'Content-Type': 'text/html' } })))
    const thrown = await put('knowledge/faq', {}).catch((error: unknown) => error)

    expect(thrown).toBeInstanceOf(UnreadAnswer)
    expect(thrown).not.toBeInstanceOf(ApiError)
    expect(thrown).toMatchObject({ name: 'UnreadAnswer', status: 200 })
  })

  it('throws an UnreadAnswer for a 201 with an empty body and for a 204', async () => {
    // Fails without: `throw new UnreadAnswer(response.status)` in requestStatus() of api.ts.
    vi.stubGlobal('fetch', vi.fn(async () => new Response('', { status: 201 })))
    await expect(post('knowledge', {})).rejects.toMatchObject({ name: 'UnreadAnswer', status: 201 })
    vi.stubGlobal('fetch', vi.fn(async () => new Response(null, { status: 204 })))
    await expect(remove('knowledge/faq')).rejects.toMatchObject({ name: 'UnreadAnswer', status: 204 })
  })

  it('marks an UnreadAnswer whose body was cut off, and not one whose whole body is no JSON', async () => {
    // Fails without: the fault of the body's reading told from its parsing's in requestStatus() of api.ts.
    vi.stubGlobal('fetch', vi.fn(async () => new Response(cutOff('{"waits":['), { status: 200 })))
    await expect(get('waits')).rejects.toMatchObject({ name: 'UnreadAnswer', status: 200, cut: true })

    vi.stubGlobal('fetch', vi.fn(async () => new Response('{"waits":[', { status: 200 })))
    await expect(get('waits')).rejects.toMatchObject({ name: 'UnreadAnswer', status: 200, cut: false })
  })

  it('still throws an ApiError for a refusal whose body is not JSON', async () => {
    // A pin: a 502 of a proxy (HTML) is an ApiError with no body.
    vi.stubGlobal('fetch', vi.fn(async () => new Response('<html>Bad gateway</html>', { status: 502 })))
    await expect(put('knowledge/faq', {})).rejects.toMatchObject({ name: 'ApiError', status: 502, body: null })
  })

  it('carries no sentence when a 422 does not give one', async () => {
    vi.stubGlobal('fetch', vi.fn(async () => new Response('not json', { status: 422 })))
    await expect(get('runs')).rejects.toMatchObject({ status: 422, sentence: null })
  })

  it('carries no sentence of any other status', async () => {
    vi.stubGlobal('fetch', vi.fn(async () => new Response('{"message":"Server error."}', { status: 500 })))
    await expect(get('runs')).rejects.toMatchObject({ status: 500, sentence: null })
  })

  it('returns the JSON of a 200, asking the same origin for JSON', async () => {
    const fetchMock = vi.fn(async () => new Response('{"tools":["lookup"]}', { status: 200 }))
    vi.stubGlobal('fetch', fetchMock)
    await expect(get<{ tools: string[] }>('registry')).resolves.toEqual({ tools: ['lookup'] })
    expect(fetchMock).toHaveBeenCalledTimes(1)
    expect(fetchMock).toHaveBeenCalledWith(
      '/plexus/api/registry',
      expect.objectContaining({
        credentials: 'same-origin',
        headers: expect.objectContaining({ Accept: 'application/json' }),
      }),
    )
  })
})

describe('get: the signal', () => {
  it('hands the signal it is given to fetch', async () => {
    // Fails without: the signal given to fetch in get() (api.ts)
    const fetchMock = vi.fn(async () => new Response('{}', { status: 200 }))
    vi.stubGlobal('fetch', fetchMock)
    const signal = new AbortController().signal

    await get('registry', signal)
    expect(fetchMock).toHaveBeenCalledWith('/plexus/api/registry', expect.objectContaining({ signal }))
  })

  it('sends no signal key when it is given none', async () => {
    // A guard: it holds the claim that a get given no signal writes no `signal` key into what it hands to fetch. No mutation of the code as built was seen to turn it red.
    const fetchMock = vi.fn(async (_url: string, _init?: RequestInit) => new Response('{}', { status: 200 }))
    vi.stubGlobal('fetch', fetchMock)

    await get('registry')
    expect(fetchMock.mock.calls[0]?.[1]).not.toHaveProperty('signal')
  })
})

describe('post: the signal', () => {
  it('hands the signal it is given to fetch', async () => {
    // Fails without: the signal given to fetch in post() (api.ts)
    const fetchMock = vi.fn(async (_url: string, _init?: RequestInit) => new Response('{}', { status: 200 }))
    vi.stubGlobal('fetch', fetchMock)
    const signal = new AbortController().signal

    await post('evaluations/3/stop', {}, signal)
    expect(fetchMock).toHaveBeenCalledWith('/plexus/api/evaluations/3/stop', expect.objectContaining({ method: 'POST', signal }))
  })

  it('sends no signal key when it is given none', async () => {
    // A guard: it holds the claim that a post given no signal writes no `signal` key into what it hands to fetch. No mutation of the code as built was seen to turn it red.
    const fetchMock = vi.fn(async (_url: string, _init?: RequestInit) => new Response('{}', { status: 200 }))
    vi.stubGlobal('fetch', fetchMock)

    await post('evaluations/3/stop', {})
    expect(fetchMock.mock.calls[0]?.[1]).not.toHaveProperty('signal')
  })

  it('rejects when the signal is aborted before the answer comes', async () => {
    // Fails without: the signal given to fetch in post() (api.ts)
    vi.stubGlobal(
      'fetch',
      vi.fn(
        (_url: string, init?: RequestInit) =>
          new Promise<Response>((_resolve, reject) => init?.signal?.addEventListener('abort', () => reject(new DOMException('Aborted', 'AbortError')))),
      ),
    )
    const controller = new AbortController()
    const sent = post('evaluations/3/stop', {}, controller.signal)

    controller.abort()
    await expect(sent).rejects.toMatchObject({ name: 'AbortError' })
  })
})

describe('put', () => {
  const answering = (status: number, body: string) => {
    const fetchMock = vi.fn(async (_url: string, _init?: RequestInit) => new Response(body, { status }))
    vi.stubGlobal('fetch', fetchMock)

    return fetchMock
  }

  it('sends JSON to the same origin, asking for JSON, and returns the JSON of a 200', async () => {
    const fetchMock = answering(200, '{"positions":{"start":{"x":10,"y":0}}}')

    await expect(put('versions/1/layout', { positions: { start: { x: 10.4, y: 0 } } })).resolves.toEqual({
      positions: { start: { x: 10, y: 0 } },
    })
    expect(fetchMock).toHaveBeenCalledTimes(1)
    const [url, init] = fetchMock.mock.calls[0]!
    expect(url).toBe('/plexus/api/versions/1/layout')
    expect(init).toMatchObject({
      method: 'PUT',
      credentials: 'same-origin',
      headers: { Accept: 'application/json', 'Content-Type': 'application/json' },
    })
    expect(JSON.parse(init!.body as string)).toEqual({ positions: { start: { x: 10.4, y: 0 } } })
  })

  it('sends the XSRF-TOKEN cookie, URL-decoded, as the X-XSRF-TOKEN header', async () => {
    document.cookie = 'other=1'
    document.cookie = `XSRF-TOKEN=${encodeURIComponent('eyJpdiI6IkFi+/=Q==')}`
    const fetchMock = answering(200, '{}')

    await put('versions/1/layout', { positions: {} })

    expect((fetchMock.mock.calls[0]![1]!.headers as Record<string, string>)['X-XSRF-TOKEN']).toBe('eyJpdiI6IkFi+/=Q==')
  })

  it('sends no X-XSRF-TOKEN header without the cookie', async () => {
    document.cookie = 'other=1'
    const fetchMock = answering(200, '{}')

    await put('versions/1/layout', { positions: {} })

    expect(Object.keys(fetchMock.mock.calls[0]![1]!.headers as Record<string, string>)).not.toContain('X-XSRF-TOKEN')
  })

  it('carries the sentence of a 422', async () => {
    answering(422, '{"message":"nowhere is not a node of this version."}')
    await expect(put('versions/1/layout', { positions: {} })).rejects.toMatchObject({
      name: 'ApiError',
      status: 422,
      sentence: 'nowhere is not a node of this version.',
    })
  })

  it.each([403, 419])('throws a %i with its status and no sentence', async (status) => {
    answering(status, '{"message":"No."}')
    await expect(put('versions/1/layout', { positions: {} })).rejects.toMatchObject({ name: 'ApiError', status, sentence: null })
  })
})

describe('postKeyed', () => {
  it('sends the key as Idempotency-Key and says the status that answered, a 200 apart from a 202', async () => {
    for (const status of [200, 202]) {
      const fetchMock = vi.fn(async (_url: string, _init?: RequestInit) => new Response('{"run":5,"status":"queued"}', { status }))
      vi.stubGlobal('fetch', fetchMock)

      await expect(postKeyed('flows/decide/runs', { input: {} }, 'key-1')).resolves.toEqual({ status, body: { run: 5, status: 'queued' } })
      expect(fetchMock.mock.calls[0]![1]).toMatchObject({
        method: 'POST',
        headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'Idempotency-Key': 'key-1' },
      })
    }
  })

  it('throws an ApiError of a refusal, as post does', async () => {
    vi.stubGlobal('fetch', vi.fn(async () => new Response('{"message":"No."}', { status: 409 })))

    await expect(postKeyed('flows/decide/runs', {}, 'k')).rejects.toMatchObject({ name: 'ApiError', status: 409 })
  })
})

describe('post', () => {
  const answering = (status: number, body: string) => {
    const fetchMock = vi.fn(async (_url: string, _init?: RequestInit) => new Response(body, { status }))
    vi.stubGlobal('fetch', fetchMock)

    return fetchMock
  }

  it('sends JSON to the same origin, asking for JSON, and returns the JSON of a 201', async () => {
    const fetchMock = answering(201, '{"version":{"id":7,"number":3,"hash":"abc","state":"draft"},"created":true}')

    await expect(post('flows/decide/versions', { note: 'n' })).resolves.toEqual({
      version: { id: 7, number: 3, hash: 'abc', state: 'draft' },
      created: true,
    })
    const [url, init] = fetchMock.mock.calls[0]!
    expect(url).toBe('/plexus/api/flows/decide/versions')
    expect(init).toMatchObject({
      method: 'POST',
      credentials: 'same-origin',
      headers: { Accept: 'application/json', 'Content-Type': 'application/json' },
    })
    expect(JSON.parse(init!.body as string)).toEqual({ note: 'n' })
  })

  it('returns the JSON of a 200 too', async () => {
    answering(200, '{"created":false}')
    await expect(post('graphs/check', {})).resolves.toEqual({ created: false })
  })

  it('sends the XSRF-TOKEN cookie, URL-decoded, as the X-XSRF-TOKEN header', async () => {
    document.cookie = `XSRF-TOKEN=${encodeURIComponent('a+b/c==')}`
    const fetchMock = answering(200, '{}')

    await post('graphs/check', {})

    expect((fetchMock.mock.calls[0]![1]!.headers as Record<string, string>)['X-XSRF-TOKEN']).toBe('a+b/c==')
  })

  it('sends no X-XSRF-TOKEN header without the cookie', async () => {
    const fetchMock = answering(200, '{}')

    await post('graphs/check', {})

    expect(Object.keys(fetchMock.mock.calls[0]![1]!.headers as Record<string, string>)).not.toContain('X-XSRF-TOKEN')
  })

  it('carries the sentence and the parsed body of a 422', async () => {
    answering(422, '{"message":"No.","problems":["a"],"nodes":{"x":["b"]}}')
    await expect(post('flows/decide/versions', {})).rejects.toMatchObject({
      name: 'ApiError',
      status: 422,
      sentence: 'No.',
      body: { message: 'No.', problems: ['a'], nodes: { x: ['b'] } },
    })
  })

  it('carries a null body when the refusal is not JSON', async () => {
    answering(422, 'not json')
    await expect(post('graphs/check', {})).rejects.toMatchObject({ status: 422, sentence: null, body: null })
  })

  it.each([403, 419])('throws a %i with its status and no sentence', async (status) => {
    answering(status, '{"message":"No."}')
    await expect(post('graphs/check', {})).rejects.toMatchObject({ name: 'ApiError', status, sentence: null })
  })
})

describe('remove', () => {
  const answering = (status: number, body: string) => {
    const fetchMock = vi.fn(async (_url: string, _init?: RequestInit) => new Response(body, { status }))
    vi.stubGlobal('fetch', fetchMock)

    return fetchMock
  }

  it('sends a DELETE with no body to the same origin, asking for JSON, with the token, and returns the JSON of a 200', async () => {
    document.cookie = `XSRF-TOKEN=${encodeURIComponent('a+b/c==')}`
    const fetchMock = answering(200, '{"changed":true}')

    await expect(remove('evaluations/3/results/12/overrule')).resolves.toEqual({ changed: true })
    const [url, init] = fetchMock.mock.calls[0]!
    expect(url).toBe('/plexus/api/evaluations/3/results/12/overrule')
    expect(init).toMatchObject({ method: 'DELETE', credentials: 'same-origin', headers: { Accept: 'application/json', 'X-XSRF-TOKEN': 'a+b/c==' } })
    expect(init!.body).toBeUndefined()
    expect(Object.keys(init!.headers as Record<string, string>)).not.toContain('Content-Type')
  })

  it('sends the body it is given as JSON, for a route that takes what it removes from (a stamp)', async () => {
    const fetchMock = answering(200, '{"saved":true}')

    await expect(remove('flows/cased/cases/answering-2', { stamp: 'a'.repeat(64) })).resolves.toEqual({ saved: true })
    const [, init] = fetchMock.mock.calls[0]!
    expect(init).toMatchObject({ method: 'DELETE', headers: { 'Content-Type': 'application/json' } })
    expect(JSON.parse(init!.body as string)).toEqual({ stamp: 'a'.repeat(64) })
  })

  it('throws a 409 with its parsed body', async () => {
    answering(409, '{"message":"No."}')
    await expect(remove('evaluations/3/results/12/overrule')).rejects.toMatchObject({ name: 'ApiError', status: 409, body: { message: 'No.' } })
  })
})

describe('postRaw', () => {
  const answering = (status: number, body: string) => {
    const fetchMock = vi.fn(async (_url: string, _init?: RequestInit) => new Response(body, { status }))
    vi.stubGlobal('fetch', fetchMock)

    return fetchMock
  }

  it('sends the very string given, untouched, as JSON, with the token', async () => {
    document.cookie = `XSRF-TOKEN=${encodeURIComponent('t0k')}`
    const fetchMock = answering(201, '{"created":true}')
    const file = '{"a": 1.0,\n "b":[1e2]}'

    await expect(postRaw('flows/import', file)).resolves.toEqual({ created: true })
    const [url, init] = fetchMock.mock.calls[0]!
    expect(url).toBe('/plexus/api/flows/import')
    expect(init!.body).toBe(file)
    expect(init).toMatchObject({
      method: 'POST',
      credentials: 'same-origin',
      headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-XSRF-TOKEN': 't0k' },
    })
  })

  it('passes a Blob straight to fetch', async () => {
    const fetchMock = answering(200, '{}')
    const file = new Blob(['{"n":1.0}'], { type: 'application/json' })

    await postRaw('flows/import', file)

    expect(fetchMock.mock.calls[0]![1]!.body).toBe(file)
  })

  it('throws what post throws, a 422 with its sentence and body', async () => {
    answering(422, '{"message":"The file was not imported.","problems":["a"]}')
    await expect(postRaw('flows/import', '{}')).rejects.toMatchObject({
      name: 'ApiError',
      status: 422,
      sentence: 'The file was not imported.',
      body: { problems: ['a'] },
    })
  })

  it('throws a 413 whose body is not JSON, with a null body', async () => {
    answering(413, '<html>Too large</html>')
    await expect(postRaw('flows/import', '{}')).rejects.toMatchObject({ status: 413, sentence: null, body: null })
  })
})

describe('patch', () => {
  it('sends JSON as a PATCH, with the token, and returns the JSON of a 200', async () => {
    document.cookie = `XSRF-TOKEN=${encodeURIComponent('a+b/c==')}`
    const fetchMock = vi.fn(async (_url: string, _init?: RequestInit) => new Response('{"saved":true}', { status: 200 }))
    vi.stubGlobal('fetch', fetchMock)

    await expect(patch('settings/models/claude-a', { off: true })).resolves.toEqual({ saved: true })
    const [url, init] = fetchMock.mock.calls[0]!
    expect(url).toBe('/plexus/api/settings/models/claude-a')
    expect(init).toMatchObject({ method: 'PATCH', credentials: 'same-origin', headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-XSRF-TOKEN': 'a+b/c==' } })
    expect(JSON.parse(init!.body as string)).toEqual({ off: true })
  })
})

// Fails without: one reading of a failure, the 26 places of "error instanceof ApiError ? X(error.status, error.body) : X(0, null)".
it('reads a refusal as its status and body, and anything else as no answer', () => {
  expect(failureOf(new ApiError(422, 'The name is taken.', { message: 'm' }))).toEqual({ status: 422, body: { message: 'm' } })
  expect(failureOf(new ApiError(500))).toEqual({ status: 500, body: null })
  expect(failureOf(new UnreadAnswer(200))).toEqual({ status: 0, body: null })
  expect(failureOf(new TypeError('Failed to fetch'))).toEqual({ status: 0, body: null })
  expect(failureOf(new DOMException('The operation was aborted.', 'AbortError'))).toEqual({ status: 0, body: null })
})

// Fails without: one reading of an ended session, so a host's 401 and Laravel's 419 are both told apart from other refusals.
it('takes a 401 and a 419 as an ended session and no other status', () => {
  expect(isSessionEnded(401)).toBe(true)
  expect(isSessionEnded(419)).toBe(true)
  expect(isSessionEnded(403)).toBe(false)
  expect(isSessionEnded(0)).toBe(false)
})

// Fails without: one reading of a failed request as the state a control shows: refused, ended or failed.
it('reads a failure as refused, ended or failed', () => {
  expect(stateOf(new ApiError(403))).toBe('refused')
  expect(stateOf(new ApiError(401))).toBe('ended')
  expect(stateOf(new ApiError(419))).toBe('ended')
  expect(stateOf(new ApiError(500))).toBe('failed')
  expect(stateOf(new TypeError('Failed to fetch'))).toBe('failed')
})

// Fails without: one reading of a refusal's message, so an empty or missing one, a list or a scalar body would each be read its own way.
it('reads the message of a body only when it is a sentence', () => {
  expect(messageOf({ message: 'No.' })).toBe('No.')
  expect(messageOf({ message: '' })).toBeNull()
  expect(messageOf({ message: 3 })).toBeNull()
  expect(messageOf(['No.'])).toBeNull()
  expect(messageOf(null)).toBeNull()
})

// Fails without: outcomeOfSend(), or a refusal, a failed fetch or an answer the outcome cannot read thrown at the page.
it('reads the answer of a call as a 200, or as the success it is told, and its failure by its status and body, with the one outcome', async () => {
  const outcome = (status: number, body: unknown) => [status, body]

  expect(await outcomeOfSend(async () => ({ saved: true }), outcome)).toEqual([200, { saved: true }])
  expect(await outcomeOfSend(() => Promise.reject(new ApiError(409, 'No.', { message: 'No.' })), outcome)).toEqual([409, { message: 'No.' }])
  expect(await outcomeOfSend(() => Promise.reject(new TypeError('Failed to fetch')), outcome)).toEqual([0, null])

  expect(await outcomeOfSend(async () => ({ token: 'a' }), outcome, 201)).toEqual([201, { token: 'a' }])

  const strict = (status: number) => {
    if (status === 200) {
      throw new TypeError('Unreadable.')
    }

    return status
  }
  expect(await outcomeOfSend(async () => null, strict)).toBe(0)
})

// Fails without: a success that could not be read said by the writer's own words where it has them, and as no answer where it has none.
it('says a success that could not be read as the writer does, and any other failure by the outcome', async () => {
  const outcome = (status: number): string => `status ${status}`
  const unread = () => Promise.reject(new UnreadAnswer(201))

  expect(await outcomeOfSend(unread, outcome, 201, 'may be made')).toBe('may be made')
  expect(await outcomeOfSend(unread, outcome, 201)).toBe('status 0')
  expect(await outcomeOfSend(() => Promise.reject(new ApiError(409, null, null)), outcome, 201, 'may be made')).toBe('status 409')
  expect(await outcomeOfSend(() => Promise.reject(new TypeError('Failed to fetch')), outcome, 201, 'may be made')).toBe('status 0')
})

// Fails without: stampOf(), or it giving a stamp that is no string, or an empty one as none.
it('reads the stamp of a body only when it is a string', () => {
  expect([{ stamp: 'abc' }, { stamp: '' }, { stamp: 3 }, {}, [], null].map(stampOf)).toEqual(['abc', '', null, null, null, null])
})

// Fails without: told giving a message for a status whose body is the server's own words, which are not a sentence for the reader.
it('tells the message only for a 404, 409 or 422', () => {
  expect(told(422, { message: 'No.' })).toBe('No.')
  expect(told(404, { message: 'Gone.' })).toBe('Gone.')
  expect(told(500, { message: 'No.' })).toBeNull()
})

// Fails without: the problems of the input not read out of the server's answer, or read with their prefix still on.
it('gives the entries under a prefix with the prefix taken off', () => {
  expect(under({ 'input.order': ['x'], input: ['y'], name: ['z'] }, 'input.')).toEqual({ order: ['x'] })
})

// Fails without: gotNoAnswer(), or a status counted as no answer that Plexus itself refuses with.
it('takes a status 0 and every fault of the server for no answer, and nothing else', () => {
  expect([0, 500, 502, 503, 504].map(gotNoAnswer)).toEqual([true, true, true, true, true])
  expect([200, 201, 401, 403, 404, 409, 413, 422, 429, 499].some(gotNoAnswer)).toBe(false)
})

describe('writeRefusal', () => {
  const words = { forbidden: 'forbidden', ended: 'ended', failed: 'failed', lost: 'lost' }

  // Fails without: a step of writeRefusal(), whose status would then be said in the words of another.
  it('gives each status the words of its step', () => {
    const all = { ...words, gone: 'gone', stale: 'stale' }
    const said = { 403: 'forbidden', 401: 'ended', 419: 'ended', 404: 'gone', 409: 'stale', 0: 'lost', 500: 'lost', 503: 'lost', 413: 'failed', 422: 'failed', 429: 'failed' }

    for (const [status, sentence] of Object.entries(said)) {
      expect(writeRefusal(Number(status), all), status).toBe(sentence)
    }
  })

  // Fails without: the lost answer said of a success that a writer cannot read, which would be said as a refusal.
  it('gives a success that a writer hands on the words of a lost answer', () => {
    expect([200, 201, 202].map((status) => writeRefusal(status, words))).toEqual(['lost', 'lost', 'lost'])
  })

  // Fails without: the words that stand in for a gone or a stale the writer does not give.
  it('says the failure where a writer has no words for a 404 or a 409', () => {
    expect(writeRefusal(404, words)).toBe('failed')
    expect(writeRefusal(409, words)).toBe('failed')
  })
})

describe('namesVersion', () => {
  // Fails without: isCount in namesVersion, so a version activated on a host whose driver gives strings is said as not answered.
  it('knows a version by its number, also where the driver gives it as a string of digits', () => {
    expect([{ number: 3 }, { number: '3' }, { number: 'three' }, {}, null].map((version) => namesVersion({ version }))).toEqual([true, true, false, false, false])
  })
})
