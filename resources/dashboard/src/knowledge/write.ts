import { onScopeDispose, type Ref } from 'vue'
import { ApiError, UnreadAnswer } from '../api'
import type { ResourceState } from '../resource'
import { LINE } from '../limits'
import { characters, flattenLines } from '../skills/write'
import type { BaseDetail } from '../types'
import { FILE_REFUSALS, type FileRefusal, MAX_BYTES, phpTrim, storedBytes, storedText } from './files'
import { UNKNOWN_BASE } from './library'

/**
 * What the dashboard says while one who may edit writes the library of knowledge: the form of a base, the questions
 * before a delete, and what each answer of the routes (`POST knowledge`, `PUT knowledge/{name}`, the documents' writes
 * and `DELETE`) gives the page. The server holds every rule of a base and a document; the page says its sentences, under
 * the field they are of. The one thing the page refuses itself is the name `new`, which is the form's own address: a
 * base of that name is neither made, edited nor deleted here.
 */

export const WRITE = {
  /** The link on the library and the heading of the form it leads to. */
  newBase: 'New knowledge base',
  editHeading: 'Edit the description',
  edit: 'Edit the description',
  delete: 'Delete',
  nameLabel: 'Name',
  nameHelp:
    'Lower-case letters, digits and single hyphens, at most 64 characters, not digits only. A name is fixed once the base is made: versions hold their copies under it.',
  nameFixed: 'A name is fixed once the base is made: versions hold their copies under it.',
  descriptionLabel: 'Description',
  descriptionHelp: 'One line for people who read the library. It is never sent to a model.',
  newNote: 'A node is offered the base once it holds a document. No version holds it until a node is given it and a version is saved.',
  editNote: 'Saving changes no version: a description is for people, and no copy holds it.',
  save: 'Save the knowledge base',
  saving: 'Saving…',
  cancel: 'Cancel',
  nameIsAddress: '"new" is the address of this form: choose another name.',
  readNow: 'Read it as it is now',
  newTab: '(opens in a new tab)',
  saveOver: 'Save my description over it',
  notAllowed: 'You may not write the library of knowledge.',
  backToLibrary: 'Back to the knowledge bases',
  deleteBase: 'Delete the knowledge base',
  deleteDocument: 'Delete the document',
  deleting: 'Deleting…',
  readAgain: 'Read it again',
  deletedMeanwhile: 'This knowledge base has been deleted since you opened it: your text is kept here; copy it.',
  documentGone: 'This document is no longer in the library: your text is kept here; copy it, and add it again as a new document.',
  baseGoneWithDocument: 'This knowledge base has been deleted since you opened it, with its documents: your text is kept here; copy it.',
} as const

/** The words of a document's form: the second of the two forms, after K3. */
export const DOCUMENT = {
  newHeading: 'New document',
  editHeading: 'Edit a document',
  add: 'Add a document',
  edit: 'Edit',
  lead: (base: string): string =>
    `Saving changes the library and nothing else. A version that holds ${base} keeps the documents it was made with until a draft is made with these.`,
  nameLabel: 'Name',
  nameHelp: 'The model sees it above the text, as a heading. One line, and no other document of this base may bear it.',
  textLabel: 'Text',
  fill: 'Fill from a file',
  openWide: 'Open wide',
  textHelp:
    'Sent to the model as it stands here: Markdown is kept as text. "Fill from a file" reads a .txt or .md file from your computer into this box, in place of what it holds; nothing is saved until you save.',
  save: 'Save the document',
  saveOver: 'Save my text over it',
  noteHeading: 'What a node is sent',
  noteLead: 'After its instructions, each document of the base in order, under a line of its name:',
  read: (name: string): string => `${name} is read into the text.`,
  noSuchDocument: 'There is no such document in this knowledge base.',
} as const

/** The server's own sentences that the page tells apart (src/Knowledge/KnowledgeLibrary.php). */
export const REFUSED = {
  staleBase: 'This knowledge base has been changed since you opened it: read it again before you save.',
  staleDocument: 'This document has been saved since you opened it: your text is kept here; read the document again before you save.',
  staleBaseDelete: 'This knowledge base has been changed since you opened it: read it again before you delete it.',
  staleDocumentDelete: 'This document has been saved since you opened it: read it again before you delete it.',
} as const

/** Why an address offers no form, of the page's own: the name `new`, which is the form of a new base. */
export const NOT_HERE = {
  newName: '"new" is the address of the form for a new knowledge base: a base of that name is not written here.',
} as const

/** Said of a write whose session has ended, wherever a page saves. */
const SESSION_ENDED = 'Your session has ended: reload the page to save.'

/** What the page refuses of a name before sending it: only `new`, the address of the form itself. */
export function nameRefusal(name: string): string | null {
  return name === 'new' ? WRITE.nameIsAddress : null
}

/** Whether a base's name may stand in an address of a page: `new` is the form's, and no base's page. */
export function hasPage(name: string): boolean {
  return name !== 'new'
}

/**
 * The body of a save, as typed: a new base's names itself; an edit's says which stamp the page read and which row it
 * read (its id, when it has one), never the name.
 */
export function baseBody(draft: { name: string; description: string }, edit: { stamp: number | null; id?: number | null } | null): Record<string, unknown> {
  if (edit === null) {
    return { name: draft.name, description: draft.description }
  }

  return typeof edit.id === 'number' ? { description: draft.description, stamp: edit.stamp, id: edit.id } : { description: draft.description, stamp: edit.stamp }
}

/** The count under the description, which follows the text by character as the server counts; `over` past 255. */
export function descriptionCount(text: string): { text: string; over: boolean } {
  const length = characters(text)

  return { text: `${length} of ${LINE} characters.`, over: length > LINE }
}

/** Whether the form holds anything but what it opened with. */
export function isEdited<T extends Record<string, string>>(opened: T, now: T): boolean {
  return Object.keys(opened).some((key) => opened[key] !== now[key])
}

/** What the reader is asked on leaving a form with edits not saved; null when nothing is asked. */
export function leaveQuestion(what: 'base' | 'document', leaving: { edited: boolean; own: boolean }): string | null {
  return leaving.edited && !leaving.own ? `Leave without saving? Your edits to this ${what === 'base' ? 'knowledge base' : 'document'} are not stored.` : null
}

/** Whose name a save is credited to, as the form says it beside its buttons. */
export function whoseName(actor: string | null | undefined): string {
  return typeof actor === 'string' && actor !== '' ? `It is saved under your name, ${actor}.` : 'Your name could not be read: it is saved without one.'
}

export const savedSentence = (name: string): string => `${name} is saved.`
export const deletedSentence = (name: string): string => `${name} is deleted.`

export type Field = 'name' | 'description' | 'text'

const noProblems = (): Record<Field, string[]> => ({ name: [], description: [], text: [] })

/** What a form says of a save. `stale` is only the refusal of the save after another's, which offers the two ways on. */
export interface SaveOutcome {
  saved: boolean
  fields: Record<Field, string[]>
  alert: string | null
  stale: boolean
}

const sentence = (value: unknown): string | null => (typeof value === 'string' && value !== '' ? value : null)

const messageOf = (body: unknown): string | null => (typeof body === 'object' && body !== null ? sentence((body as { message?: unknown }).message) : null)

/** The server's own sentence, said only of the answers that carry one meant for the reader: a 404, a 409 and a 422. */
const told = (status: number, body: unknown): string | null => ([404, 409, 422].includes(status) ? messageOf(body) : null)

const sentences = (value: unknown): string[] => (Array.isArray(value) ? value.filter((item): item is string => typeof item === 'string' && item !== '') : [])

const isObject = (value: unknown): value is Record<string, unknown> => typeof value === 'object' && value !== null && !Array.isArray(value)

/** What a 404 of the library says is gone, its base or its document; null of any other body, and of a 404 that names nothing (a malformed address). */
export function goneOf(body: unknown): 'base' | 'document' | null {
  const gone = isObject(body) ? body.gone : null

  return gone === 'base' || gone === 'document' ? gone : null
}

/** The fields each kind of save has a place for; a problem of another is said in the alert. */
const FIELDS: Record<'base' | 'description' | 'document' | 'new-document', readonly Field[]> = {
  base: ['name', 'description'],
  description: ['description'],
  document: ['name', 'text'],
  'new-document': ['name', 'text'],
}

const FAILED = {
  base: 'The knowledge base could not be saved.',
  description: 'The knowledge base could not be saved.',
  document: 'The document could not be saved.',
  'new-document': 'The document could not be saved.',
} as const

/**
 * What an answer of a save means: its status and its parsed body (null when it had none; status 0 is a request that got no
 * answer). A 422's problems are said under the fields they are of; one of no field here (the stamp, a name where it is
 * text, a list of documents) in the alert, as is a refusal that names no field, so none is ever silent. A new document is
 * the first of a list, so its problems are read at place 0. A 409 is said in the alert, and the form keeps what was typed.
 */
export function saveOutcome(status: number, body: unknown, what: 'base' | 'description' | 'document' | 'new-document'): SaveOutcome {
  const fields = noProblems()

  if (status === 200 || status === 201) {
    return { saved: true, fields, alert: null, stale: false }
  }

  if (status === 422) {
    const problems = (body as { problems?: unknown } | null)?.problems
    const others: string[] = []

    if (isObject(problems)) {
      for (const [key, value] of Object.entries(problems)) {
        if (what === 'new-document' && key === '0' && isObject(value)) {
          for (const [field, lines] of Object.entries(value)) {
            if (FIELDS[what].includes(field as Field)) {
              fields[field as Field] = sentences(lines)
            } else {
              others.push(...sentences(lines))
            }
          }
        } else if (what !== 'new-document' && FIELDS[what].includes(key as Field)) {
          fields[key as Field] = sentences(value)
        } else {
          others.push(...sentences(value))
        }
      }
    }

    const named = (Object.keys(fields) as Field[]).some((field) => fields[field].length > 0)

    return { saved: false, fields, alert: others.length > 0 ? others.join(' ') : named ? null : (messageOf(body) ?? FAILED[what]), stale: false }
  }

  if (status === 403) {
    return { saved: false, fields, alert: WRITE.notAllowed, stale: false }
  }

  if (status === 401 || status === 419) {
    return { saved: false, fields, alert: SESSION_ENDED, stale: false }
  }

  // A new document is saved under its base's address: a 404 is the base gone, and the text typed is kept.
  if (status === 404 && (what === 'description' || what === 'new-document')) {
    return { saved: false, fields, alert: WRITE.deletedMeanwhile, stale: false }
  }

  if (status === 404 && what === 'document') {
    return { saved: false, fields, alert: goneOf(body) === 'base' ? WRITE.baseGoneWithDocument : WRITE.documentGone, stale: false }
  }

  const message = messageOf(body)
  const stale = status === 409 && ((what === 'description' && message === REFUSED.staleBase) || (what === 'document' && message === REFUSED.staleDocument))

  return { saved: false, fields, alert: told(status, body) ?? FAILED[what], stale }
}

/** What is said when a write's success could not be read: the write may have been made, so each says what to do next. */
export const UNREAD = {
  document: 'The answer to the save could not be read: the document may be saved. Read the knowledge base again before you save again.',
  base: 'The answer to the save could not be read: the knowledge base may be saved. Read the knowledge base again before you save again.',
  add: 'The answer could not be read: the documents may be added. Read the knowledge base again before you add them again.',
  delete: 'The answer could not be read: it may be deleted.',
  order: 'The answer could not be read: the order may be saved. It is read again as it is now.',
} as const

/** What a save that threw means: a refusal as `saveOutcome` reads it, an answer that could not be read as a save that may be made, no answer as status 0. */
export function saveFailure(error: unknown, what: 'base' | 'description' | 'document' | 'new-document'): SaveOutcome {
  if (error instanceof ApiError) {
    return saveOutcome(error.status, error.body, what)
  }

  if (error instanceof UnreadAnswer) {
    return { saved: false, fields: noProblems(), alert: what === 'document' || what === 'new-document' ? UNREAD.document : UNREAD.base, stale: false }
  }

  return saveOutcome(0, null, what)
}

/** What an upload that threw means, as `saveFailure` says it of a save. */
export function addFailure(error: unknown): ReturnType<typeof addOutcome> {
  if (error instanceof ApiError) {
    return addOutcome(error.status, error.body)
  }

  return error instanceof UnreadAnswer ? { places: {}, alert: UNREAD.add } : addOutcome(0, null)
}

/** What a delete that threw means; an answer that could not be read is `stale`, so the dialog offers "Read it again". */
export function deleteFailure(error: unknown): ReturnType<typeof deleteOutcome> {
  if (error instanceof ApiError) {
    return deleteOutcome(error.status, error.body)
  }

  return error instanceof UnreadAnswer ? { deleted: false, alert: UNREAD.delete, stale: true } : deleteOutcome(0, null)
}

/** What a move that threw means; an answer that could not be read has the base read again, under its sentence. */
export function orderFailure(error: unknown): ReturnType<typeof orderOutcome> {
  if (error instanceof ApiError) {
    return orderOutcome(error.status, error.body)
  }

  return error instanceof UnreadAnswer ? { moved: false, reread: true, alert: UNREAD.order } : orderOutcome(0, null)
}

/** What a question is asked of: a base with how many documents and versions it has, or a document with the base it is of. */
export type DeleteQuestionTarget = { kind: 'base'; name: string; documents: number; versions: number } | { kind: 'document'; name: string; base: string }

/**
 * What the dialog deletes: the same, a document with its id, which its address is made of, and each with the stamp the
 * page read of it, which the delete sends: a base's is {@link deleteStamp}, a document's its own.
 */
export type DeleteTarget =
  | { kind: 'base'; name: string; documents: number; versions: number; stamp: number | null; baseId?: number | null; byId?: boolean }
  | { kind: 'document'; name: string; base: string; id: number; stamp: number | null }

/**
 * The stamp a base's delete sends: the latest of the base's own and its documents', so a base, or a document of it, written
 * after the page read it makes the delete stale. A stamp that could not be read is passed over; null when none could.
 */
export function deleteStamp(base: Pick<BaseDetail, 'stamp' | 'contents'>): number | null {
  const stamps = [base.stamp, ...base.contents.map((document) => document.stamp)].filter((stamp): stamp is number => typeof stamp === 'number')

  return stamps.length === 0 ? null : Math.max(...stamps)
}

/**
 * The body of a delete: the stamp the page read of what it deletes, and for a base the id of the row it read; a base deleted
 * by its id (one whose name breaks the rule) is addressed by it, so it sends the stamp alone.
 */
export function deleteBody(target: DeleteTarget): { stamp: number | null; id?: number } {
  return target.kind === 'base' && target.byId !== true && typeof target.baseId === 'number' ? { stamp: target.stamp, id: target.baseId } : { stamp: target.stamp }
}

/** The address of a delete: a base by its id when it has no name an address can hold, a base by its name, a document under its base. */
export function deletePath(target: DeleteTarget): string {
  if (target.kind === 'document') {
    return `knowledge/${encodeURIComponent(target.base)}/documents/${target.id}`
  }

  return target.byId === true && typeof target.baseId === 'number' ? `knowledge-rows/${target.baseId}` : `knowledge/${encodeURIComponent(target.name)}`
}

/** The words of a rename: the dialog of a base whose stored name breaks the rule, and the card that offers it. */
export const RENAME = {
  rename: 'Rename',
  heading: (name: string): string => `Rename ${name}`,
  lead: 'This name breaks the rule, so the base has no page. Give it one that keeps the rule. Versions that hold it keep their copies under the old name, and say it is no longer in the library.',
  nameLabel: 'Name',
  nameHelp:
    'Lower-case letters, digits and single hyphens, at most 64 characters, not digits only. The new name is fixed once it is given: versions made after it hold their copies under it.',
  button: 'Rename the knowledge base',
  busy: 'Renaming…',
  broken: 'This name breaks the rule, so the base has no page.',
  renamed: (old: string, now: string): string => `${old} is renamed ${now}.`,
  fixed: 'A name that keeps the rule is fixed once the base is made: versions hold their copies under it.',
  newName: '"new" is the address of the form for a new knowledge base: choose another name.',
  failed: 'It could not be renamed.',
  unread: 'The answer could not be read: it may be renamed.',
  gone: 'This knowledge base has been deleted since you opened it: nothing is renamed.',
  sessionEnded: 'Your session has ended: reload the page to rename.',
} as const

/** The body of a rename: the new name and the stamp of the base's own row the page read. */
export function renameBody(name: string, stamp: number | null): { name: string; stamp: number | null } {
  return { name, stamp }
}

export interface RenameOutcome {
  renamed: boolean
  name: string | null
  problems: string[]
  alert: string | null
  reread: boolean
}

/**
 * What an answer of a rename means: renamed, with the name the server wrote; a problem of the name, said under the field
 * (any other problem, and a refusal that names none, is the alert); or a sentence in the alert. A base changed since the
 * page read it, a name that keeps the rule and a base that is gone are said with "Read it again" (`reread`).
 */
export function renameOutcome(status: number, body: unknown): RenameOutcome {
  const none = { renamed: false, name: null, problems: [] as string[], alert: null, reread: false }

  if (status === 200) {
    const written = isObject(body) && isObject(body.written) ? body.written : null

    return { ...none, renamed: true, name: written !== null && typeof written.name === 'string' ? written.name : null }
  }

  if (status === 422) {
    const problems = isObject(body) && isObject(body.problems) ? body.problems : {}
    const named = sentences(problems.name)
    const others = Object.entries(problems).flatMap(([key, value]) => (key === 'name' ? [] : sentences(value)))

    return { ...none, problems: named, alert: others.length > 0 ? others.join(' ') : named.length > 0 ? null : (messageOf(body) ?? RENAME.failed) }
  }

  if (status === 409) {
    const message = messageOf(body)

    return { ...none, alert: message ?? RENAME.failed, reread: message === REFUSED.staleBase || message === RENAME.fixed }
  }

  if (status === 404) {
    return { ...none, alert: RENAME.gone, reread: true }
  }

  if (status === 403) {
    return { ...none, alert: WRITE.notAllowed }
  }

  if (status === 401 || status === 419) {
    return { ...none, alert: RENAME.sessionEnded }
  }

  return { ...none, alert: RENAME.failed }
}

/** What a rename that threw means: a refusal as `renameOutcome` reads it, an answer that could not be read as a rename that may be made, no answer as status 0. */
export function renameFailure(error: unknown): RenameOutcome {
  if (error instanceof ApiError) {
    return renameOutcome(error.status, error.body)
  }

  return error instanceof UnreadAnswer ? { renamed: false, name: null, problems: [], alert: RENAME.unread, reread: true } : renameOutcome(0, null)
}

/** `document` or `documents`, as the number says it. */
const noun = (n: number): string => (n === 1 ? 'document' : 'documents')

/**
 * The question before a delete: its heading, what it does and the button. A base says how many documents go with it
 * and how many versions hold it and keep their copies; a document says where it is taken from.
 */
export function deleteQuestion(target: DeleteQuestionTarget): { heading: string; text: string; button: string } {
  const heading = `Delete ${target.name}?`

  if (target.kind === 'document') {
    return {
      heading,
      text: `It is taken out of ${target.base}. A version that holds the base keeps the documents it was made with. This cannot be undone.`,
      button: WRITE.deleteDocument,
    }
  }

  const goes =
    target.documents === 0
      ? 'It holds no document.'
      : target.documents === 1
        ? 'Its document is deleted with it.'
        : `Its ${target.documents.toLocaleString('en-US')} ${noun(target.documents)} are deleted with it.`
  const held =
    target.versions === 0
      ? 'No version holds it.'
      : target.versions === 1
        ? '1 version holds it and keeps its copy.'
        : `${target.versions.toLocaleString('en-US')} versions hold it and keep their copies.`

  return { heading, text: `${goes} ${held} This cannot be undone.`, button: WRITE.deleteBase }
}

/**
 * What an answer of a delete means: deleted, or the sentence the dialog says. A base's answers `{deleted: true}` and a
 * document's the base it was taken out of as `written` (a server older than the page answered the base itself, which is
 * read as done too). A 404 is a thing another deleted meanwhile: what was asked is so, and it
 * counts as deleted. `stale` is only the refusal of a delete of something written since the page read it (a base renamed
 * meanwhile included: its delete by id is refused with the rename's sentence, which says the stale one here), which offers
 * to read it again.
 */
export function deleteOutcome(status: number, body: unknown): { deleted: boolean; alert: string | null; stale: boolean } {
  const answered = isObject(body) && (body.deleted === true || isObject(body.written) || isObject(body.base))

  if ((status === 200 && answered) || status === 404) {
    return { deleted: true, alert: null, stale: false }
  }

  if (status === 403) {
    return { deleted: false, alert: WRITE.notAllowed, stale: false }
  }

  if (status === 401 || status === 419) {
    return { deleted: false, alert: 'Your session has ended: reload the page to delete.', stale: false }
  }

  const message = messageOf(body)

  if (status === 409 && message === RENAME.fixed) {
    return { deleted: false, alert: REFUSED.staleBaseDelete, stale: true }
  }

  const stale = status === 409 && (message === REFUSED.staleBaseDelete || message === REFUSED.staleDocumentDelete)

  return { deleted: false, alert: told(status, body) ?? 'It could not be deleted.', stale }
}

/**
 * What a form's page shows in place of the form, from the states of what it read, whether the reader may edit and why the
 * address offers no form: reading, failing, a base that is not there or a refusal; the form once all is read. A read that
 * says its 404 is of the document (`gone`) says there is no such document, whether or not the reader may write.
 */
export function formPlace(input: {
  reads: readonly ResourceState[]
  canEdit: boolean
  refusal: string | null
  gone?: 'base' | 'document' | null
}): { state: ResourceState; sentence: string | null } {
  const { reads } = input

  if (reads.includes('loading')) {
    return { state: 'loading', sentence: null }
  }

  for (const state of ['failed', 'forbidden'] as const) {
    if (reads.includes(state)) {
      return { state, sentence: null }
    }
  }

  if (input.gone === 'document') {
    return { state: 'forbidden', sentence: DOCUMENT.noSuchDocument }
  }

  if (reads.includes('missing')) {
    return { state: 'missing', sentence: UNKNOWN_BASE }
  }

  if (!input.canEdit) {
    return { state: 'forbidden', sentence: WRITE.notAllowed }
  }

  return input.refusal === null ? { state: 'ready', sentence: null } : { state: 'forbidden', sentence: input.refusal }
}

/** The body of a document's save, as typed: a new document is the one of a list; an edit says which stamp the page read. */
export function documentBody(draft: { name: string; text: string }, edit: { stamp: number | null } | null): Record<string, unknown> {
  return edit === null ? { documents: [{ name: draft.name, text: draft.text }] } : { name: draft.name, text: draft.text, stamp: edit.stamp }
}

/**
 * The name "Save my text over it" sends, and what the page says of it. A name left as it was opened follows a rename another
 * made meanwhile (`stored` is the name the document bears now); a name typed is kept, and when another renamed the document
 * to something else the page says whose name stands.
 */
export function overName(opened: string, typed: string, stored: string): { name: string; said: string | null } {
  const renamed = stored !== opened

  if (phpTrim(typed) === opened) {
    return { name: stored, said: renamed ? `${stored} is saved: your text, under the name it was given meanwhile.` : null }
  }

  return {
    name: typed,
    said: renamed && phpTrim(typed) !== stored ? `${phpTrim(typed)} is saved under the name you typed; another had renamed it ${stored}.` : null,
  }
}

/** The count under the text: whole KiB of what the server will store, rounded up; `over` past 256 KiB. */
export function textCount(text: string): { text: string; over: boolean } {
  const bytes = storedBytes(storedText(text))

  return { text: `${Math.ceil(bytes / 1024).toLocaleString('en-US')} of ${MAX_BYTES / 1024} KiB`, over: bytes > MAX_BYTES }
}

/**
 * What "Fill from a file" gives the form of a file it has read: why the file is refused, if it is, and the name the form
 * holds after it. A blank name field is named by the file, each run of line breaks of its name made one space: the field is one
 * line, and what is seen must be what is sent. A name that is typed is kept, and then the file's own name is not
 * used, so a file whose name is over 255 bytes is not refused for it.
 */
export function fillOfFile(read: { name: string; refusal: FileRefusal | null }, typed: string): { refusal: FileRefusal | null; name: string } {
  const blank = phpTrim(typed) === ''

  return { refusal: read.refusal === 'name' && !blank ? null : read.refusal, name: blank ? flattenLines(read.name) : typed }
}

const PREVIEW_LINES = 3

/**
 * What a node is sent of this document: the line of its name over the text's first three lines, `…` when there are more.
 * None until the form holds a name and a text the server would not call blank.
 */
export function sentPreview(name: string, text: string): string | null {
  const stored = storedText(text)
  const shown = phpTrim(name)

  if (shown === '' || phpTrim(stored) === '') {
    return null
  }

  // A text's last line break ends its last line; it does not begin another.
  const lines = (stored.endsWith('\n') ? stored.slice(0, -1) : stored).split('\n')
  const kept = lines.slice(0, PREVIEW_LINES)

  return [`=== ${shown} ===`, ...kept, ...(lines.length > PREVIEW_LINES ? ['…'] : [])].join('\n')
}

/** The words of the upload's dialog (K4) and of the documents' order (K2). */
export const UPLOAD = {
  open: 'Upload files',
  heading: (base: string): string => `Upload files to ${base}`,
  lead: 'Each .txt or .md file becomes a document named as the file, added after the documents the base holds. All are added, or none.',
  choose: 'Choose files',
  chooseAgain: 'Choose files again',
  adding: 'Adding…',
  takeOut: 'Take out',
  /** What the dialog says to one who does not see the list, while every file listed is sound. */
  listedSentence: (n: number): string => (n === 1 ? '1 file is listed.' : `${n.toLocaleString('en-US')} files are listed.`),
} as const

export const ORDER = { up: 'Move up', down: 'Move down' } as const

/** A control's accessible name: its visible words first, then the document it acts on, as `Edit Opening hours.md`. */
export const named = (word: string, name: string): string => `${word} ${name}`

/**
 * What the upload says of the files it lists: the button, which counts them, and the alert while some cannot be read, which
 * says that nothing is added. The alert is K4's for several files, and says "it" for one of several and "this file" for one.
 */
export function uploadWords(chosen: number, refused: number): { alert: string | null; add: string } {
  // The button is drawn only once a file is listed: before that there is no sentence to say.
  const add = chosen === 0 ? '' : `Add ${chosen.toLocaleString('en-US')} ${noun(chosen)}`

  if (refused === 0) {
    return { alert: null, add }
  }

  if (chosen === 1) {
    return { alert: 'Nothing is added: this file cannot be read as a document. Choose again.', add }
  }

  const of = `${refused.toLocaleString('en-US')} of the ${chosen.toLocaleString('en-US')} files`

  return {
    alert:
      refused === 1
        ? `Nothing is added: ${of} cannot be read as a document. Take it out, or choose again.`
        : `Nothing is added: ${of} cannot be read as documents. Take them out, or choose again.`,
    add,
  }
}

/** The server's own sentences about a document's name or text, as the reason the upload says of a file it let through. */
const OF_SENTENCE: Record<string, FileRefusal> = {
  'name is taken by another document of this knowledge base': 'held',
  'name must be at most 255 bytes': 'name',
  'text must not be blank': 'empty',
  'text must be valid UTF-8': 'encoding',
  'text must be at most 256 KiB': 'large',
}

/** The reason the page says for a sentence of the server about a file, or null for one it does not know. */
export function refusalOfSentence(sentence: string): FileRefusal | null {
  return Object.hasOwn(OF_SENTENCE, sentence) ? OF_SENTENCE[sentence]! : null
}

/**
 * What an answer of the upload means: added (a 200 or 201, whatever its body: the page reads the base again), or why
 * nothing was added. A 422 names each place of the list under the reason the page says for the server's sentence, or the
 * sentence as it is when the page does not know it; the alert over them is the page's (`uploadWords`), which knows how many
 * files were listed. A problem of no place, and any other refusal, is the alert. The body may be a string, HTML or nothing:
 * a host's own proxy answers a 413 before the application is asked.
 */
export function addOutcome(status: number, body: unknown): { places: Record<number, string>; alert: string | null } {
  const none: Record<number, string> = {}

  if (status === 200 || status === 201) {
    return { places: none, alert: null }
  }

  if (status === 422) {
    const problems = isObject(body) ? body.problems : null
    const places: Record<number, string> = {}
    const others: string[] = []

    if (typeof problems === 'object' && problems !== null) {
      for (const [key, value] of Object.entries(problems)) {
        if (/^\d+$/.test(key) && typeof value === 'object' && value !== null) {
          const said = Object.values(value).flatMap(sentences)
          const reasons = said.map((one) => {
            const reason = refusalOfSentence(one)

            return reason === null ? one : FILE_REFUSALS[reason]
          })

          places[Number(key)] = [...new Set(reasons)].join(' ')
        } else {
          others.push(...sentences(value))
        }
      }
    }

    const alert = others.length > 0 ? others.join(' ') : Object.keys(places).length > 0 ? null : (messageOf(body) ?? 'The documents could not be added.')

    return { places, alert }
  }

  const alert =
    status === 404
      ? 'This knowledge base has been deleted since you opened it: nothing is added.'
      : status === 413
        ? 'The files are too large together for one request: nothing is added. Choose fewer at a time.'
        : status === 403
          ? WRITE.notAllowed
          : status === 401 || status === 419
            ? SESSION_ENDED
            : (told(status, body) ?? 'The documents could not be added.')

  return { places: none, alert }
}

/** The first sentence of a refusal's problems, which says what is wrong better than the message over them; null when there is none. */
function firstProblem(body: unknown): string | null {
  const problems = isObject(body) ? body.problems : null

  return isObject(problems) ? (Object.values(problems).flatMap(sentences)[0] ?? null) : null
}

/** The ids in the order a move makes them: the id one place up or down, or null at either end, or for an id the list lacks. */
export function moved(ids: readonly number[], id: number, by: -1 | 1): number[] | null {
  const at = ids.indexOf(id)
  const to = at + by

  if (at === -1 || to < 0 || to >= ids.length) {
    return null
  }

  const next = [...ids]

  next[at] = ids[to]!
  next[to] = id

  return next
}

/** The body of a move: every id in the order the page wants, the stamp of the base it read and the id of its row. */
export function orderBody(ids: readonly number[], stamp: number | null, id?: number | null): Record<string, unknown> {
  return typeof id === 'number' ? { order: [...ids], stamp, id } : { order: [...ids], stamp }
}

const ORDER_STALE = 'The documents of this base have changed since you opened it. They are read again as they are now: nothing was moved.'

/**
 * What an answer of a move means: moved, whatever a 200's body (the page reads the base again); or that the page reads the
 * base again alone (a stale order, which says its sentence over the list, and a base that is gone, which the page's own
 * reading says); or the sentence of a failure.
 */
export function orderOutcome(status: number, body: unknown): { moved: boolean; reread: boolean; alert: string | null } {
  if (status === 200) {
    return { moved: true, reread: true, alert: null }
  }

  if (status === 404) {
    return { moved: false, reread: true, alert: null }
  }

  if (status === 409 && messageOf(body) === REFUSED.staleBase) {
    return { moved: false, reread: true, alert: ORDER_STALE }
  }

  const alert =
    status === 403
      ? WRITE.notAllowed
      : status === 401 || status === 419
        ? SESSION_ENDED
        : ((status === 422 ? firstProblem(body) : null) ?? told(status, body) ?? 'The order could not be saved.')

  return { moved: false, reread: false, alert }
}

/** Whether a text holds half of a character (a lone surrogate, as a stray paste may leave): the server refuses it, and the page does not send it. */
export function brokenText(text: string): boolean {
  return /[\uD800-\uDBFF](?![\uDC00-\uDFFF])|(?<![\uD800-\uDBFF])[\uDC00-\uDFFF]/.test(text)
}

/** The server's own sentence under each given field whose text holds half of a character, and nothing under the others. */
export function brokenFields(fields: Partial<Record<Field, string>>): Record<Field, string[]> {
  const problems = noProblems()

  for (const field of Object.keys(problems) as Field[]) {
    const text = fields[field]

    if (text !== undefined && brokenText(text)) {
      problems[field] = [`${field} must be valid UTF-8`]
    }
  }

  return problems
}

/** The reason the upload lists for a file whose name or text holds half of a character, said as an answer of the server would say it; null for a sound one. */
export function brokenFile(file: { name: string; text: string | null }): string | null {
  const reasons: string[] = []

  if (brokenText(file.name)) {
    reasons.push('name must be valid UTF-8')
  }

  if (file.text !== null && brokenText(file.text)) {
    const reason = refusalOfSentence('text must be valid UTF-8')

    reasons.push(reason === null ? 'text must be valid UTF-8' : FILE_REFUSALS[reason])
  }

  return reasons.length > 0 ? reasons.join(' ') : null
}

/** How long a status line stays empty before the same sentence is set again, so that a screen reader sees it change. */
const SAY_AGAIN_MS = 100

/**
 * The way a page says a sentence on its status line, which is one element whose words must change to be said again. A
 * sentence the line does not hold is set at once. The one it holds is emptied, and set after 100 ms: a microtask is too
 * short for a screen reader to see. A later call cancels the one pending, so the latest wins and the line is never left
 * empty; the same sentence said again while its second saying is pending keeps it pending and restarts its 100 ms;
 * `null` empties the line and cancels. Made in a component, it stops with it: a pending sentence is dropped and a
 * later call does nothing.
 */
export function useSay(status: Ref<string | null>): (sentence: string | null) => void {
  let pending: ReturnType<typeof setTimeout> | null = null
  let pendingSentence: string | null = null
  let left = false

  const cancel = (): void => {
    if (pending !== null) {
      clearTimeout(pending)
      pending = null
    }
  }

  /** Empties the line and sets the sentence after the silence: the one place a sentence said again is set. */
  const sayAgain = (sentence: string): void => {
    status.value = null
    pendingSentence = sentence
    pending = setTimeout(() => {
      pending = null
      status.value = sentence
    }, SAY_AGAIN_MS)
  }

  onScopeDispose(() => {
    left = true
    cancel()
  })

  return (sentence) => {
    if (left) {
      return
    }

    // The sentence whose second saying is pending, said again: it stays pending, and its silence starts anew, so that
    // the line is never empty for less than the 100 ms.
    const again = sentence !== null && pending !== null && pendingSentence === sentence

    cancel()

    if (again || (sentence !== null && status.value === sentence)) {
      sayAgain(sentence!)

      return
    }

    status.value = sentence
  }
}

/** What the page says once documents are added: `2 documents are added.` */
export const addedSentence = (n: number): string => (n === 1 ? '1 document is added.' : `${n.toLocaleString('en-US')} documents are added.`)

/** What the page says of a document it moved: where it stands now. */
export const movedSentence = (name: string, place: number, of: number): string => `${name} is now ${place} of ${of}.`
