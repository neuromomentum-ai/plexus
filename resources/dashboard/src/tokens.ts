import type { ListedToken } from './types'

/**
 * The words of a flow's webhook tokens, and what each answer of `POST flows/{slug}/hook-tokens` and of
 * `DELETE flows/{slug}/hook-tokens/{id}` means for the dialog and the box. A token is in clear in the answer that made it
 * and in the one dialog that shows it: nothing here keeps one.
 */
export const TOKEN = {
  make: 'Make a token',
  nameHeading: (slug: string): string => `Make a token for ${slug}`,
  name: 'Name',
  nameHelp: 'Letters, digits, - and _. The runs it starts are counted under this name.',
  makeButton: 'Make the token',
  making: 'Making…',
  cancel: 'Cancel',
  madeHeading: (name: string): string => `The token ${name} is made`,
  madeText: (slug: string): string =>
    `This is the only time it is shown. Copy it now and give it to the service that will call ${slug}. Plexus keeps no copy it could show you again: a lost token is deleted and a new one made.`,
  copy: 'Copy the token',
  copied: 'Copied.',
  notCopied: 'It could not be copied here: select it and copy it.',
  close: 'I have it, close',
  onlyNow: 'This is the only time the token is shown: copy it, then press "I have it, close".',
  leave: (name: string): string => `Leave? The token ${name} is not shown again.`,
  copyAddress: 'Copy the address',
  deleteWords: (name: string): { heading: string; text: string; button: string; keep: string } => ({
    heading: `Delete the token ${name}?`,
    text: 'Whoever sends with it is refused from now on. This cannot be undone.',
    button: 'Delete the token',
    keep: 'Keep it',
  }),
  deleted: (name: string): string => `${name} is deleted.`,
  notAllowed: "You may not make or delete this flow's tokens.",
  noAnswer: 'No answer came: the token may have been made. Look at the list before making it again.',
} as const

const FAILED = 'The token could not be made.'
const GONE = 'The flow is no longer here.'
const MAKE_SESSION_ENDED = 'Your session has ended: reload the page to make it.'
const DELETE_SESSION_ENDED = 'Your session has ended: reload the page to delete it.'
const DELETE_FAILED = 'It could not be deleted.'

/** The shape of a token, as `Tokens::SHAPE` holds it. */
const SHAPE = /^plx_[0-9A-Za-z]{40}$/

const isObject = (value: unknown): value is Record<string, unknown> => typeof value === 'object' && value !== null && !Array.isArray(value)

const sentences = (value: unknown): string[] => (Array.isArray(value) ? value.filter((item): item is string => typeof item === 'string' && item !== '') : [])

const messageOf = (body: unknown): string | null => (isObject(body) && typeof body.message === 'string' && body.message !== '' ? body.message : null)

/** The row of a made token as the answer gives it; null for anything else. */
function listed(value: unknown): ListedToken | null {
  if (!isObject(value) || typeof value.id !== 'number' || typeof value.name !== 'string' || typeof value.last_four !== 'string') {
    return null
  }

  const text = (key: string): string | null => (typeof value[key] === 'string' ? (value[key] as string) : null)

  return { id: value.id, name: value.name, last_four: value.last_four, author: text('author'), created_at: text('created_at'), last_used_at: text('last_used_at') }
}

export interface MadeOutcome {
  token: string | null
  made: ListedToken | null
  fields: { name: string[] }
  alert: string | null
}

/** What an answer of making a token means: the token, once, or the sentence under the name or in the alert. */
export function madeOutcome(status: number, body: unknown): MadeOutcome {
  const refused = (alert: string | null, name: string[] = []): MadeOutcome => ({ token: null, made: null, fields: { name }, alert })

  if (status === 201) {
    const token = isObject(body) && typeof body.token === 'string' && SHAPE.test(body.token) ? body.token : null

    return token === null ? refused(FAILED) : { token, made: isObject(body) ? listed(body.made) : null, fields: { name: [] }, alert: null }
  }

  if (status === 422) {
    const name = isObject(body) && isObject(body.problems) ? sentences(body.problems.name) : []

    return name.length > 0 ? refused(null, name) : refused(messageOf(body) ?? FAILED)
  }

  if (status === 403) {
    return refused(TOKEN.notAllowed)
  }

  if (status === 401 || status === 419) {
    return refused(MAKE_SESSION_ENDED)
  }

  if (status === 404) {
    return refused(GONE)
  }

  // The route has no failure of its own that says nothing was made: no answer, or a fault of the server or of a proxy, leaves it
  // unknown whether the token was made, so it is not said that it was not.
  if (status === 0 || status >= 500) {
    return refused(TOKEN.noAnswer)
  }

  return refused(FAILED)
}

/** What an answer of a delete means: deleted, or the sentence the dialog says. A 404 is a token another deleted meanwhile: it counts as deleted. */
export function deleteOutcome(status: number, body: unknown): { deleted: boolean; alert: string | null } {
  if ((status === 200 && isObject(body) && body.deleted === true) || status === 404) {
    return { deleted: true, alert: null }
  }

  if (status === 403) {
    return { deleted: false, alert: TOKEN.notAllowed }
  }

  if (status === 401 || status === 419) {
    return { deleted: false, alert: DELETE_SESSION_ENDED }
  }

  return { deleted: false, alert: [415, 422].includes(status) ? (messageOf(body) ?? DELETE_FAILED) : DELETE_FAILED }
}
