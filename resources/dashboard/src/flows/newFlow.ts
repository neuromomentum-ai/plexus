import type { MadeFlow } from '../types'

/** What the dialog does with an answer: where to go, what to say under each field, and what to say in its status region. */
export interface Outcome {
  go: { slug: string; number: number } | null
  fields: { slug: string | null; name: string | null }
  status: string
}

const FAILED = 'The flow could not be made.'

/** What the submit button and the status line say while the request is in flight. */
export const MAKING = 'Making the flow…'

/** The status line: "Making the flow…" in a muted tone while the request is in flight, else the answer's sentence in the failing tone, if it has one. */
export function statusLine(busy: boolean, status: string): { text: string; tone: 'none' | 'muted' | 'failing' } {
  if (busy) {
    return { text: MAKING, tone: 'muted' }
  }

  return { text: status, tone: status === '' ? 'none' : 'failing' }
}

const LETTERS: Record<string, string> = { ł: 'l', ß: 'ss', đ: 'd', ð: 'd', ø: 'o', æ: 'ae', œ: 'oe', þ: 'th', ı: 'i' }

/**
 * A slug made of a name, as a suggestion: letters lose their diacritics, and the letters that have none to lose (`ł`, `ß`,
 * `đ`, `ð`, `ø`, `æ`, `œ`, `þ`, `ı`) are written in Latin letters, the rest is lower case, every run of other
 * characters is one hyphen, none at either end, at most 64 characters. A name with no usable character gives ''.
 */
export function slugOf(name: string): string {
  return name
    .normalize('NFD')
    .replace(/[\u0300-\u036f]/g, '')
    .toLowerCase()
    .replace(/[łßđðøæœþı]/g, (letter) => LETTERS[letter]!)
    .replace(/[^a-z0-9]+/g, '-')
    .replace(/^-+|-+$/g, '')
    .slice(0, 64)
    .replace(/-+$/, '')
}

const sentence = (value: unknown): string | null => (typeof value === 'string' && value !== '' ? value : null)

const messageOf = (body: unknown): string | null =>
  typeof body === 'object' && body !== null ? sentence((body as { message?: unknown }).message) : null

function made(body: unknown): { slug: string; number: number } | null {
  const found = body as Partial<MadeFlow> | null

  return typeof found?.flow?.slug === 'string' && typeof found.version?.number === 'number'
    ? { slug: found.flow.slug, number: found.version.number }
    : null
}

/**
 * What an answer of `POST flows` means: its status and its parsed body (null when it had none). The server says what is
 * wrong with a field, in its own words; this says nothing of the rules. Status 0 is a request that did not get an answer.
 */
export function outcomeOf(status: number, body: unknown): Outcome {
  const fields: Outcome['fields'] = { slug: null, name: null }

  if (status === 201) {
    const go = made(body)

    return { go, fields, status: go === null ? FAILED : '' }
  }

  if (status === 422) {
    const named = (body as { fields?: { slug?: unknown; name?: unknown } | null } | null)?.fields

    if (typeof named === 'object' && named !== null) {
      fields.slug = sentence(named.slug)
      fields.name = sentence(named.name)
    }

    // A refusal that names no field is said whole, so it is never silent.
    return { go: null, fields, status: fields.slug === null && fields.name === null ? (messageOf(body) ?? FAILED) : '' }
  }

  if (status === 403) {
    return { go: null, fields, status: 'You may not make a flow.' }
  }

  if (status === 401 || status === 419) {
    return { go: null, fields, status: 'Your session has ended: reload the page to make a flow.' }
  }

  return { go: null, fields, status: messageOf(body) ?? FAILED }
}
