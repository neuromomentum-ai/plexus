import type { MadeFlow } from '../types'
import { endedWords, messageOf, namesVersion, writeRefusal } from '../api'
import { sentence } from '../plain'

/** What the dialog does with an answer: where to go, what to say under each field, and what to say in its status region. */
export interface Outcome {
  go: { slug: string; number: number } | null
  fields: { slug: string | null; name: string | null }
  status: string
}

const FAILED = 'The flow could not be made.'
const UNANSWERED = 'No answer came: the flow may have been made. Look at the flows before making it again.'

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

function made(body: unknown): { slug: string; number: number } | null {
  if (!namesVersion(body)) {
    return null
  }

  const slug = (body as Partial<MadeFlow>).flow?.slug

  return typeof slug === 'string' ? { slug, number: body.version.number } : null
}

/**
 * What an answer of `POST flows` means: its status and its parsed body (null when it had none). The server says what is
 * wrong with a field, in its own words; this says nothing of the rules. Status 0 is a request that did not get an answer.
 */
export function outcomeOf(status: number, body: unknown): Outcome {
  const fields: Outcome['fields'] = { slug: null, name: null }

  const go = status === 201 ? made(body) : null

  if (go !== null) {
    return { go, fields, status: '' }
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

  const words = { forbidden: 'You may not make a flow.', ended: endedWords('make a flow'), failed: messageOf(body) ?? FAILED, lost: UNANSWERED }

  return { go: null, fields, status: writeRefusal(status, words) }
}
