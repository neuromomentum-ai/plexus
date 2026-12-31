import { messageOf } from './api'
import { sentence, sentences } from './plain'

/** What the pages that save a named thing share: the refusal of the name `new` and of half of a character, the page a name has, and what is said after a save or a delete. */

export const NAME_IS_ADDRESS = '"new" is the address of this form: choose another name.'

/** What the page refuses of a name before sending it: only `new`, the address of the form itself. */
export function nameRefusal(name: string): string | null {
  return name === 'new' ? NAME_IS_ADDRESS : null
}

/** The id the edits of a library thing's form are kept under: `new` for a new one; null for a thing named `new`, which has no form. */
export const keptName = (name: string | undefined): string | null => (name === undefined ? 'new' : hasPage(name) ? name : null)

/** Whether the library's page may link a thing by its name: `new` is the form's address, and no thing's page. */
export function hasPage(name: string): boolean {
  return name !== 'new'
}

/** The words of the button that opens a long text in a wide view. */
export const OPEN_WIDE = 'Open wide'

/** The words of the button that reads a thing anew after an answer that left it old or unknown. */
export const READ_AGAIN = 'Read it again'

export const savedSentence = (name: string): string => `${name} is saved.`
export const deletedSentence = (name: string): string => `${name} is deleted.`

/** Who a save is credited to; `saved` is what is said to be saved without a name when none can be read. */
export function whoseName(actor: string | null | undefined, saved: string): string {
  const name = sentence(actor)

  return name !== null ? `It is saved under your name, ${name}.` : `Your name could not be read: ${saved} is saved without one.`
}

/** Gives each problem of a field to `put` and returns the sentences of every other key, in key order. */
export function placeProblems(problems: Record<string, unknown>, isField: (key: string) => boolean, put: (key: string, lines: string[]) => void): string[] {
  const others: string[] = []

  for (const [key, value] of Object.entries(problems)) {
    if (isField(key)) {
      put(key, sentences(value))
    } else {
      others.push(...sentences(value))
    }
  }

  return others
}

/**
 * The alert of a 422 beside its fields: the sentences of no field; none where a field has its own (`named`); else the
 * refusal's message, or `failed`, so that no refusal is silent.
 */
export function problemsAlert(others: string[], named: boolean, body: unknown, failed: string): string | null {
  if (others.length > 0) {
    return others.join(' ')
  }

  return named ? null : (messageOf(body) ?? failed)
}

/** Whether a text holds half of a character (a lone surrogate, as a stray paste may leave): the server refuses it, and the page does not send it. */
export function brokenText(text: string): boolean {
  return /[\uD800-\uDBFF](?![\uDC00-\uDFFF])|(?<![\uD800-\uDBFF])[\uDC00-\uDFFF]/.test(text)
}

/** The rule for the name of a skill and of a knowledge base, as the server says it (src/Skills/Library.php, problemsOf). */
export const NAME_RULE = 'name must be lower-case letters and digits in words joined by single hyphens, at most 64 characters'

/**
 * The UTF-8 sentence under each given field whose text holds half of a character, and nothing under the others: the
 * server's own for every field but the name of a skill or a knowledge base, which `brokenNamed` says.
 */
export function brokenFields<Field extends string>(fields: Record<Field, string>): Record<Field, string[]> {
  const problems = {} as Record<Field, string[]>

  for (const field of Object.keys(fields) as Field[]) {
    problems[field] = brokenText(fields[field]) ? [`${field} must be valid UTF-8`] : []
  }

  return problems
}

/** What `brokenFields` says of a skill or a knowledge base: the server holds its name to the rule of names, and says that rule of it. */
export function brokenNamed<Field extends string>(fields: Record<Field | 'name', string>): Record<Field | 'name', string[]> {
  const broken = brokenFields(fields)

  return { ...broken, name: broken.name.length > 0 ? [NAME_RULE] : [] }
}

/** How many characters a text has, by code point, as the server counts them (`mb_strlen`). */
export function characters(text: string): number {
  let length = 0

  for (const _character of text) {
    length++
  }

  return length
}

/** The count under a line of text, which follows the text; `over` past the limit, said in the failing ink. */
export function countLine(text: string, limit: number): { text: string; over: boolean } {
  const length = characters(text)

  return { text: `${length} of ${limit} characters.`, over: length > limit }
}
