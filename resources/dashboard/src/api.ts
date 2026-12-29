import { config } from './config'
import { isCount, isObject, isStrings, sentence, sentences } from './plain'

export class ApiError extends Error {
  readonly status: number
  /** What the API said was wrong with the request: only a 422 gives it (a refused filter or layout), in a sentence of its own. */
  readonly sentence: string | null
  /** The parsed JSON of the refusal when it had one (a save's problems come in it), null otherwise. */
  readonly body: unknown

  constructor(status: number, sentence: string | null = null, body: unknown = null) {
    super(`The API answered ${status}.`)
    this.name = 'ApiError'
    this.status = status
    this.sentence = sentence
    this.body = body
  }
}

/**
 * A success (a 2xx) whose body was not JSON or did not come whole: a proxy that answers HTML, an empty body. The write it
 * answers may have been made. It is no `ApiError`, so what is said of a refusal is never said of it.
 */
export class UnreadAnswer extends Error {
  readonly status: number
  /** The body did not come whole (the connection was lost, or the request given up), so what it held is not known. */
  readonly cut: boolean

  constructor(status: number, cut = false) {
    super(`The API answered ${status} with a body that could not be read.`)
    this.name = 'UnreadAnswer'
    this.status = status
    this.cut = cut
  }
}

/** What a request that failed answered: an `ApiError`'s status and body; anything else (no answer, an aborted fetch, an answer that could not be read) as status 0 and no body. */
export function failureOf(error: unknown): { status: number; body: unknown } {
  return error instanceof ApiError ? { status: error.status, body: error.body } : { status: 0, body: null }
}

/**
 * What a write came to, by the writer's one outcome: a resolved call is `success` with its answer, a failure its status and
 * body. A success that could not be read is `unread`; a writer that gives none has it said as no answer.
 */
export async function outcomeOfSend<Said>(call: () => Promise<unknown>, outcome: (status: number, body: unknown) => Said, success = 200, unread?: Said): Promise<Said> {
  try {
    return outcome(success, await call())
  } catch (error) {
    if (unread !== undefined && error instanceof UnreadAnswer) {
      return unread
    }

    const { status, body } = failureOf(error)

    return outcome(status, body)
  }
}

/** A host's own middleware may answer an ended session with 401 rather than Laravel's 419: both are an ended session. */
export const isSessionEnded = (status: number): boolean => status === 401 || status === 419

/** What is said of a write whose session has ended: the page is reloaded to do `does`. */
export const endedWords = (does: string): string => `Your session has ended: reload the page to ${does}.`

/** Said of a write whose session has ended, where the page saves. */
export const SESSION_ENDED = endedWords('save')

/** Said where the flow a page reads or writes is not found. */
export const FLOW_GONE = 'The flow is no longer here.'

/** The sentence a refusal's body says in its `message`, or null. */
export const messageOf = (body: unknown): string | null => (isObject(body) ? sentence(body.message) : null)

/** The code a refusal of the package's own carries in `reason`, or null: no answer of the framework's holds one. */
export const reasonOf = (body: unknown): string | null => (isObject(body) && typeof body.reason === 'string' ? body.reason : null)

/** The stamp a saved body gives, an empty one as it came, or null when it gives none. */
export const stampOf = (body: unknown): string | null => (isObject(body) && typeof body.stamp === 'string' ? body.stamp : null)

/** The keyed problems of a refusal's body; none when it has no keyed ones. */
export const problemsIn = (body: unknown): Record<string, unknown> => (isObject(body) && isObject(body.problems) ? body.problems : {})

/** The message of a 404, 409 or 422, whose words are the server's own for the reader. */
export const told = (status: number, body: unknown): string | null => ([404, 409, 422].includes(status) ? messageOf(body) : null)

/** Whether a success says which version it speaks of, by its number: what a page says of a save or an activation. */
export const namesVersion = (value: unknown): value is { version: { number: number } } => isObject(value) && isObject(value.version) && isCount(value.version.number)

/** Whether a write got no answer that says what came of it: none at all (status 0), or a fault of the server or of a proxy. */
// The flags `lost`, `readAgain` and `reread` ask this alone; the sentence `lost` of `writeRefusal` is also for a 2xx it is handed.
export const gotNoAnswer = (status: number): boolean => status === 0 || status >= 500

/** What a refused delete says when the server gave no sentence of its own. */
export const DELETE_FAILED = 'It could not be deleted.'

/** What a delete that got no answer says: the second press finds the thing gone, or deletes it. */
export const DELETE_UNANSWERED = 'No answer came: it may have been deleted. Press again to make sure.'

/**
 * What a writer says of each refusal. `lost` is for no answer, a fault of the server among them, and for a success the
 * writer could not read. A writer that leaves out `gone` has a 404 said as `failed`; one that leaves out `stale`, a 409.
 */
interface WriteWords {
  forbidden: string
  ended: string
  failed: string
  lost: string
  gone?: string
  stale?: string
}

/** What a page that reads again after no answer says: while it reads, where that reading does not show the change, and where there is none to look in. */
export interface LostWords {
  reading: string
  unshown: string
  unread: string
}

/** What is said once the page has read again, `made` null where the reading does not tell: null where it shows the write made. */
export const wordsAfterReading = (words: LostWords, made: boolean | null): string | null => (made === true ? null : made === null ? words.unread : words.unshown)

/** The sentence of a refused write, chosen by its status from the writer's own words. A 422 is the writer's to read. */
export function writeRefusal(status: number, words: WriteWords): string {
  if (status === 403) {
    return words.forbidden
  }

  if (isSessionEnded(status)) {
    return words.ended
  }

  if (status === 404) {
    return words.gone ?? words.failed
  }

  if (status === 409) {
    return words.stale ?? words.failed
  }

  if (gotNoAnswer(status) || (status >= 200 && status < 300)) {
    return words.lost
  }

  return words.failed
}

/** The entries of the problems under `prefix`, the prefix taken off. */
export function under(problems: Record<string, string[]>, prefix: string): Record<string, string[]> {
  return Object.fromEntries(Object.entries(problems).flatMap(([key, lines]) => (key.startsWith(prefix) ? [[key.slice(prefix.length), lines]] : [])))
}

/** Every list of sentences in a 422's problems by its path: a list of rows arrives as an array or as an object of indexes, and both are walked the same. */
export function faultsOf(body: unknown): Record<string, string[]> {
  const fields: Record<string, string[]> = {}

  collect(isObject(body) ? body.problems : null, '', fields)

  return fields
}

function collect(value: unknown, path: string, into: Record<string, string[]>): void {
  if (isStrings(value)) {
    const lines = sentences(value)

    if (lines.length > 0) {
      into[path] = [...(into[path] ?? []), ...lines]
    }

    return
  }

  const entries: [string, unknown][] = Array.isArray(value) ? value.map((item, index) => [String(index), item]) : isObject(value) ? Object.entries(value) : []

  for (const [key, item] of entries) {
    collect(item, path === '' ? key : `${path}.${key}`, into)
  }
}

/** What a failed write or check shows: refused (403), the session ended, or failed. */
export function stateOf(error: unknown): 'refused' | 'ended' | 'failed' {
  if (!(error instanceof ApiError)) {
    return 'failed'
  }

  return error.status === 403 ? 'refused' : isSessionEnded(error.status) ? 'ended' : 'failed'
}

export function apiUrl(path: string): string {
  return `${config().path.replace(/\/+$/, '')}/api/${path.replace(/^\/+/, '')}`
}

export function get<T>(path: string, signal?: AbortSignal): Promise<T> {
  return request<T>(path, { headers: { Accept: 'application/json' }, ...(signal === undefined ? {} : { signal }) })
}

/**
 * Sends JSON. Laravel's `web` group checks a write against the XSRF-TOKEN cookie it sets on every answer, so its value
 * goes back as a header; a host that runs the dashboard under other middleware sets no such cookie, and none is sent.
 */
export function put<T>(path: string, body: unknown): Promise<T> {
  return send<T>('PUT', path, body)
}

/**
 * Sends JSON as `put` does, for a route that takes a POST; a 200 and a 201 both resolve. A signal, when given, goes to
 * `fetch`, so the request can be aborted: it has no time limit of its own.
 */
export function post<T>(path: string, body: unknown, signal?: AbortSignal): Promise<T> {
  return send<T>('POST', path, body, signal)
}

export function patch<T>(path: string, body: unknown): Promise<T> {
  return send<T>('PATCH', path, body)
}

/**
 * Sends JSON as `post` does, with a key in `Idempotency-Key`, and says the status that answered: a route that answers a
 * press it has seen before with a 200, and a new one with a 202, is told apart by it. The key is sent as a header only.
 */
export async function postKeyed<T>(path: string, body: unknown, key: string): Promise<{ status: number; body: T }> {
  const token = cookie('XSRF-TOKEN')

  return requestStatus<T>(path, {
    method: 'POST',
    headers: {
      Accept: 'application/json',
      'Content-Type': 'application/json',
      'Idempotency-Key': key,
      ...(token === null ? {} : { 'X-XSRF-TOKEN': token }),
    },
    body: JSON.stringify(body),
  })
}

/**
 * Sends the bytes it is given as they are, as JSON: a file is never parsed and written again, since a number written
 * `1.0` would come back `1` and the file's hash covers it.
 */
export function postRaw<T>(path: string, body: Blob | string): Promise<T> {
  return sendBody<T>('POST', path, body)
}

/**
 * Sends a DELETE with no body, and the token as `put` sends it: a route that takes something away needs nothing more. A
 * route that takes away from what the page read (a case, from the cases' stamp) is given that as a JSON body.
 */
export function remove<T>(path: string, body?: unknown): Promise<T> {
  return body === undefined ? sendBody<T>('DELETE', path, null) : send<T>('DELETE', path, body)
}

function send<T>(method: string, path: string, body: unknown, signal?: AbortSignal): Promise<T> {
  return sendBody<T>(method, path, JSON.stringify(body), signal)
}

function sendBody<T>(method: string, path: string, body: Blob | string | null, signal?: AbortSignal): Promise<T> {
  const token = cookie('XSRF-TOKEN')

  return request<T>(path, {
    method,
    headers: {
      Accept: 'application/json',
      ...(body === null ? {} : { 'Content-Type': 'application/json' }),
      ...(token === null ? {} : { 'X-XSRF-TOKEN': token }),
    },
    ...(body === null ? {} : { body }),
    ...(signal === undefined ? {} : { signal }),
  })
}

async function request<T>(path: string, init: RequestInit): Promise<T> {
  return (await requestStatus<T>(path, init)).body
}

async function requestStatus<T>(path: string, init: RequestInit): Promise<{ status: number; body: T }> {
  const response = await fetch(apiUrl(path), { credentials: 'same-origin', ...init })

  if (!response.ok) {
    const body = await bodyOf(response)

    throw new ApiError(response.status, response.status === 422 ? messageOf(body) : null, body)
  }

  try {
    return { status: response.status, body: (await response.json()) as T }
  } catch (error) {
    // A body read to its end that is no JSON is a SyntaxError; anything else ended the reading of it.
    throw new UnreadAnswer(response.status, (error as Error).name !== 'SyntaxError')
  }
}

/** A cookie's value, URL-decoded; null when there is none, or when it cannot be decoded. */
function cookie(name: string): string | null {
  const found = document.cookie
    .split(';')
    .map((part) => part.trim())
    .find((part) => part.startsWith(`${name}=`))

  if (found === undefined) {
    return null
  }

  try {
    return decodeURIComponent(found.slice(name.length + 1))
  } catch {
    return null
  }
}

async function bodyOf(response: Response): Promise<unknown> {
  try {
    return (await response.json()) as unknown
  } catch {
    return null
  }
}
