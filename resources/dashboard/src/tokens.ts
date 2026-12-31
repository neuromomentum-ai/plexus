import { computed, onBeforeUnmount, provide, ref, useId, type InjectionKey, type Ref } from 'vue'
import { isObject, sentences } from './plain'
import { DELETE_FAILED, DELETE_UNANSWERED, endedWords, FLOW_GONE, messageOf, outcomeOfSend, problemsIn, remove, writeRefusal } from './api'
import { copyText } from './clipboard'
import type { AskSend, AskWords } from './components/AskFirst.vue'
import type { ModalOptions } from './components/modal'
import { pathId } from './components/fields/ids'
import { deletedSentence } from './writing'

/** A token as an answer lists it: never its hash and never the token. */
export interface ListedToken {
  id: number
  name: string
  last_four: string
  author: string | null
  created_at: string | null
  last_used_at: string | null
}

/** What is said of a token while it is shown; `to` is whom it is given. */
export const givenText = (to: string): string =>
  `This is the only time it is shown. Copy it now and give it to ${to}. Plexus keeps no copy it could show you again: a lost token is deleted and a new one made.`

/** The line under a list of tokens: what deleting one does, or `otherwise` for a reader who may not. */
export const tokensFoot = (may: boolean, otherwise: string): string =>
  `A token is shown once, when it is made. ${may ? 'Deleting one shuts out whoever holds it, at once.' : otherwise}`

/**
 * The words of a flow's webhook tokens, and what each answer of `POST flows/{slug}/hook-tokens` and of
 * `DELETE flows/{slug}/hook-tokens/{id}` means for the dialog and the box. A token is in clear in the answer that made
 * it and in `useShownToken` of the one dialog that shows it, until that closes.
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
  madeText: (slug: string): string => givenText(`the service that will call ${slug}`),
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
  deleted: deletedSentence,
  notAllowed: "You may not make or delete this flow's tokens.",
  noAnswer: 'No answer came: the token may have been made. Look at the list before making it again.',
} as const

/** Copies a text and gives the line that says whether it could; `from` is selected where the clipboard is not there. */
export async function copySaid(text: string, from: HTMLElement | null): Promise<string> {
  return (await copyText(text, from)) ? TOKEN.copied : TOKEN.notCopied
}

/** What `useShownToken` shares with the step that shows the token. */
export const SHOWN_TOKEN: InjectionKey<{ headingId: string; textId: string; said: Ref<string> }> = Symbol('shown token')

/**
 * A token made, to be shown once with `<TokenShown>`: kept in `token` alone, emptied on `pagehide` and on unmount.
 * `holding` gives the options of the dialog's `useModal`, which hold it open and empty the token as it closes.
 */
export function useShownToken() {
  const ids = useId()
  const headingId = pathId(ids, 'heading')
  const textId = pathId(ids, 'text')
  const token = ref('')
  const said = ref('')
  const forget = (): void => {
    token.value = ''
  }

  /** While a request is in flight (`busy`) or the token is shown, only the button leaves; `onlyNow` says why. */
  function holding(busy: () => boolean, onlyNow: string): ModalOptions {
    const holds = (): boolean => busy() || token.value !== ''

    return {
      stays: holds,
      // A closing a browser lets through is undone as long as an Escape is held.
      reopens: holds,
      held: () => {
        if (token.value !== '') {
          said.value = onlyNow
        }
      },
      closing: forget,
    }
  }

  // A page the browser keeps to go back to holds no token.
  window.addEventListener('pagehide', forget)
  onBeforeUnmount(() => {
    window.removeEventListener('pagehide', forget)
    forget()
  })
  provide(SHOWN_TOKEN, { headingId, textId, said })

  return { token, forget, holding, headingId, textId, shown: computed(() => token.value !== '') }
}

/** The page tokens are deleted from. */
interface TokenPage {
  /** The address of the API that deletes the token. */
  at: (token: ListedToken) => string
  /** What a 403 says, where the token is not a webhook's. */
  forbidden?: string
  busy: Readonly<Ref<boolean>>
  writing: Ref<boolean>
  reread: () => Promise<unknown>
  say: (sentence: string) => void
  ask: (words: AskWords, send: AskSend) => void
}

/** Deleting one token of a list: it is asked first, and after a delete the page is read again. */
export function useTokenDelete(page: TokenPage): (token: ListedToken) => void {
  return (token) => {
    if (page.busy.value) {
      return
    }

    const send: AskSend = async () => {
      page.writing.value = true
      const outcome = await outcomeOfSend(
        () => remove<unknown>(page.at(token)),
        (status, body) => deleteOutcome(status, body, page.forbidden),
      )

      page.writing.value = false

      if (outcome.deleted) {
        await page.reread()
      }

      return { done: outcome.deleted, alert: outcome.alert, closed: outcome.deleted ? () => page.say(TOKEN.deleted(token.name)) : undefined }
    }

    page.ask(TOKEN.deleteWords(token.name), send)
  }
}

const FAILED = 'The token could not be made.'
const MAKE_SESSION_ENDED = endedWords('make it')
const DELETE_SESSION_ENDED = endedWords('delete it')

/** The shape of a token, as `Tokens::SHAPE` holds it. */
const SHAPE = /^plx_[0-9A-Za-z]{40}$/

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
  /** `flows` only where something is wrong with the flows chosen for the token. */
  fields: { name: string[]; flows?: string[] }
  alert: string | null
}

/** The refusals a kind of token says in words of its own; without `gone` a 404 is said as a failure. */
type KindWords = Pick<Parameters<typeof writeRefusal>[1], 'forbidden' | 'gone'>

const OF_A_WEBHOOK: KindWords = { forbidden: TOKEN.notAllowed, gone: FLOW_GONE }

/** What an answer of making a token means: the token, once, or the sentences under the fields or in the alert. */
export function madeOutcome(status: number, body: unknown, words: KindWords = OF_A_WEBHOOK): MadeOutcome {
  const refused = (alert: string | null, fields: MadeOutcome['fields'] = { name: [] }): MadeOutcome => ({ token: null, made: null, fields, alert })

  if (status === 201) {
    const token = isObject(body) && typeof body.token === 'string' && SHAPE.test(body.token) ? body.token : null

    return token === null ? refused(TOKEN.noAnswer) : { token, made: isObject(body) ? listed(body.made) : null, fields: { name: [] }, alert: null }
  }

  if (status === 422) {
    const problems = problemsIn(body)
    const [name, flows] = [sentences(problems.name), sentences(problems.flows)]

    return name.length + flows.length > 0 ? refused(null, flows.length > 0 ? { name, flows } : { name }) : refused(messageOf(body) ?? FAILED)
  }

  // The route has no failure of its own that says nothing was made: no answer, or a fault of the server or of a proxy, leaves it
  // unknown whether the token was made, so it is not said that it was not.
  return refused(writeRefusal(status, { ...words, ended: MAKE_SESSION_ENDED, failed: FAILED, lost: TOKEN.noAnswer }))
}

/** What an answer of a delete means: deleted, or the sentence the dialog says. A 404 is a token another deleted meanwhile: it counts as deleted. */
export function deleteOutcome(status: number, body: unknown, forbidden: string = TOKEN.notAllowed): { deleted: boolean; alert: string | null } {
  if ((status === 200 && isObject(body) && body.deleted === true) || status === 404) {
    return { deleted: true, alert: null }
  }

  if (status === 415 || status === 422) {
    return { deleted: false, alert: messageOf(body) ?? DELETE_FAILED }
  }

  const words = { forbidden, ended: DELETE_SESSION_ENDED, failed: DELETE_FAILED, lost: DELETE_UNANSWERED }

  return { deleted: false, alert: writeRefusal(status, words) }
}
