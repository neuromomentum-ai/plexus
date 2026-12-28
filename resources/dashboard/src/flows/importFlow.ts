import { ApiError, endedWords, gotNoAnswer, isSessionEnded, messageOf, UnreadAnswer } from '../api'
import type { ImportedFlow } from '../types'
import { isCount, isObject, sentences } from '../plain'

const FAILED = 'The file could not be imported.'
const UNSENT = 'The file could not be sent: choose it again and import.'
const UNREAD = 'The answer could not be read: the flow may have been imported. Look at the flows before you import it again.'
const UNANSWERED = 'No answer came: the flow may have been imported. Look at the flows before importing it again.'

/**
 * Whether a body of success is the report of an imported flow: exactly what the dialog and `importedWords` read. Any
 * other JSON (`{}` from a proxy, for one) is no report, and is said as an answer that could not be read. A version's
 * id and number pass as a string of digits too, as `ImportedFlow` says.
 */
export function isImportedFlow(value: unknown): value is ImportedFlow {
  if (!isObject(value) || !isObject(value.flow) || !isObject(value.version)) {
    return false
  }

  return (
    typeof value.flow.slug === 'string' &&
    typeof value.flow.name === 'string' &&
    typeof value.flow.created === 'boolean' &&
    isCount(value.version.id) &&
    isCount(value.version.number) &&
    typeof value.created === 'boolean' &&
    Array.isArray(value.notes) &&
    (typeof value.evaluation === 'string' || value.evaluation === null)
  )
}

/** What the dialog says once a file was imported: the flow if it was made, the version, each note, and the evaluation's sentence as the API gave it. */
export function importedWords(answer: ImportedFlow): string[] {
  const { flow, version } = answer

  return [
    ...(flow.created ? [`The flow ${flow.slug} was made.`] : []),
    answer.created
      ? `${flow.name}: version ${version.number} was made, a draft.`
      : `${flow.name}: the file is version ${version.number}, which this flow already holds. No version was made.`,
    ...answer.notes.map((note) => `Note: ${note}`),
    ...(answer.evaluation === null || answer.evaluation === '' ? [] : [answer.evaluation]),
  ]
}

/** Whether a send that failed may have stored the flow: a success that could not be read, or a fault of the server or of a proxy. */
export const mayBeImported = (error: unknown): boolean => error instanceof UnreadAnswer || (error instanceof ApiError && gotNoAnswer(error.status))

/**
 * A refusal as said: the API's message and problems. A 413 comes from the host's own server, whose body may not be JSON. An
 * unreadable success or a fault is no refusal: the import may have been stored. No answer at all is most often a file changed on disk
 * since it was chosen; choosing it again sends it.
 */
export function importRefusal(error: unknown): { message: string; problems: string[] } {
  if (error instanceof UnreadAnswer) {
    return { message: UNREAD, problems: [] }
  }

  if (!(error instanceof ApiError)) {
    return { message: UNSENT, problems: [] }
  }

  if (mayBeImported(error)) {
    return { message: UNANSWERED, problems: [] }
  }

  if (error.status === 413) {
    return { message: 'The file is too large for this server to take.', problems: [] }
  }

  if (isSessionEnded(error.status)) {
    return { message: endedWords('import the file'), problems: [] }
  }

  return { message: messageOf(error.body) ?? FAILED, problems: sentences(isObject(error.body) ? error.body.problems : null) }
}
