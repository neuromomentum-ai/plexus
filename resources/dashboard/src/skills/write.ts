import { VERSION_STATE } from '../evaluations/names'
import type { ResourceState } from '../resource'
import { toolDescription } from './words'

/**
 * What the dashboard says while one who may edit writes the library: the form of a new skill and of an edit, the
 * question before a delete, and what each answer of the three routes (`POST skills`, `PUT skills/{name}`,
 * `DELETE skills/{name}`) gives the page. The server holds every rule of a skill; the page says its sentences, under
 * the field they are of. The one thing the page refuses itself is the name `new`, which is the form's own address: a
 * skill of that name is neither made, edited nor deleted here.
 */

export const WRITE = {
  newSkill: 'New skill',
  edit: 'Edit',
  delete: 'Delete',
  newHeading: 'New skill',
  editHeading: 'Edit the skill',
  save: 'Save the skill',
  saving: 'Saving…',
  cancel: 'Cancel',
  nameLabel: 'Name',
  nameHelp:
    'Lower-case letters, digits and single hyphens, at most 64 characters, not digits only. A name is fixed once the skill is made: versions hold their copies under it.',
  nameFixed: 'A name is fixed once the skill is made: versions hold their copies under it.',
  descriptionLabel: 'What it is for, and when to load it',
  descriptionHelp: 'The one line the model always sees, beside the name. It decides from this whether to load the skill.',
  instructionsLabel: 'Instructions',
  instructionsHelp: "Loaded only when a task calls for it, unless an agent is given it at once. A rule that must always hold belongs in the agent's own instructions, not here.",
  toolsLegend: 'Tools it brings',
  toolsHelp: 'The tools the application registers. An agent given this skill has the ticked ones without anyone ticking them on the agent.',
  noTool: 'The application registers no tool.',
  notRegistered: 'not registered here',
  newNote: 'No version holds a skill until an agent is given it and a version is saved.',
  reaches: 'What you save goes live only through a new version that is saved, evaluated and activated.',
  notAllowed: 'You may not write a skill.',
  backToLibrary: 'Back to the skills',
  filesSkill: 'It is read from files, and edited in the code.',
  deleteSkill: 'Delete the skill',
  deleting: 'Deleting…',
  deleteAfter: 'No agent can be given it afterwards. This cannot be undone.',
  nameIsAddress: '"new" is the address of this form: choose another name.',
  readNow: 'Read it as it is now',
  newTab: '(opens in a new tab)',
  saveOver: 'Save my text over it',
} as const

/** The routes' own refusals, as the server says them (src/Http/Controllers/SkillsController.php). */
export const REFUSED = {
  filesSkill: 'This skill is read from files: it is edited in the code.',
  hiddenRow: 'A file of this name is read in its place: this one can only be deleted.',
  notFound: 'Not found.',
  stale: 'This skill has been saved since you opened it: your text is kept here; read the skill again before you save.',
} as const

/** Why an edit's address offers no form, of the page's own: the name `new`, and a stored name that breaks the rule. */
export const NOT_HERE = {
  newName: '"new" is the address of the form for a new skill: a skill of that name is not edited or deleted here.',
  brokenName: 'Its name breaks the rule for names: this skill can only be deleted.',
} as const

/** What an edit's save answered 404 says: the skill was deleted after the page read it. */
export const DELETED_MEANWHILE = 'This skill has been deleted since you opened it: your text is kept here; copy it, and write the skill again as a new one.'

const LIMIT = 1024
const SAVE_FAILED = 'The skill could not be saved.'
const STALE_DELETE = 'This skill was deleted and made again since you opened it, so it was not deleted: open it again to delete the new one.'
const DELETE_FAILED = 'The skill could not be deleted.'

/** How many characters a text has, by code point, as the server counts them (`mb_strlen`). */
export function characters(text: string): number {
  let length = 0

  for (const _character of text) {
    length++
  }

  return length
}

/** The count under the line, which follows the text; `over` past 1024, said in the failing ink. */
export function lineCount(text: string): { text: string; over: boolean } {
  const length = characters(text)

  return { text: `${length} of ${LIMIT} characters.`, over: length > LIMIT }
}

/**
 * What an edit says under the line when the description it read holds a line break: the field is one line, so a save
 * flattens it. Null when it holds none.
 */
export function lineBreaksNote(description: string): string | null {
  return /[\r\n]/.test(description) ? 'Its line breaks will be lost when you save: this is one line.' : null
}

/**
 * The description as the form holds it: the field is one line, so each run of line breaks of the text read becomes one
 * space. What is shown, counted and sent is then the same, and no two words are fused.
 */
export function flattenLines(text: string): string {
  return text.replace(/[\r\n]+/g, ' ')
}

/**
 * Whether a name keeps the library's rule for names (src/Skills/Library.php, problemsOf): lower-case letters and digits
 * in words joined by single hyphens, at most 64 characters, not digits only.
 */
export function keepsNameRule(name: string): boolean {
  return name.length <= 64 && /^[a-z0-9]+(-[a-z0-9]+)*$/.test(name) && !/^[0-9]+$/.test(name)
}

/** What the page refuses of a name before sending it: only `new`, the address of the form itself. */
export function nameRefusal(name: string): string | null {
  return name === 'new' ? WRITE.nameIsAddress : null
}

/** Whether the library's page may link a skill by its name: `new` is the form's address, and no skill's page. */
export function hasPage(name: string): boolean {
  return name !== 'new'
}

/** The way to a skill's page, wherever the dashboard links a name to it; none for `new`, the form's own address. */
export function skillPageOf(name: string): { name: 'skill'; params: { name: string } } | null {
  return hasPage(name) ? { name: 'skill', params: { name } } : null
}

/**
 * What the note under an edit's form says, from the versions that hold the skill: that saving changes none, how many
 * hold it as it was, each active one that is live with it, and how what is saved goes live.
 */
export function editNote(versions: readonly { number: number; state: string; flow: { name: string } }[]): string[] {
  if (versions.length === 0) {
    return ['Saving changes no version: no version holds this skill yet.']
  }

  const held =
    versions.length === 1
      ? 'Saving changes no version. 1 version holds it as it was, and keeps it.'
      : `Saving changes no version. ${versions.length.toLocaleString('en-US')} versions hold it as it was, and keep it.`
  const active = versions.filter((version) => version.state === VERSION_STATE.active).map((version) => `Version ${version.number} of ${version.flow.name} is live with it as it was.`)

  return [held, ...active, WRITE.reaches]
}

/** Whose name a save is credited to, as the form says it beside its buttons. */
export function whoseName(actor: string | null | undefined): string {
  return typeof actor === 'string' && actor !== '' ? `It is saved under your name, ${actor}.` : 'Your name could not be read: the skill is saved without one.'
}

export const savedSentence = (name: string): string => `${name} is saved.`
export const deletedSentence = (name: string): string => `${name} is deleted.`

/**
 * The question before a delete: its heading, how many versions hold the skill, and what it does. `versions` is null for
 * a row a file hides: the versions of its name may hold its copy or the file's, which the page cannot tell, so nothing
 * is counted.
 */
export function deleteQuestion(name: string, versions: number | null): { heading: string; held: string; after: string } {
  const held =
    versions === null
      ? 'Versions that hold a skill of this name keep their copies.'
      : versions === 0
        ? 'No version holds it.'
        : versions === 1
          ? '1 version holds it and keeps its copy.'
          : `${versions.toLocaleString('en-US')} versions hold it and keep their copies.`

  return { heading: `Delete ${name}?`, held, after: WRITE.deleteAfter }
}

/**
 * How many versions hold a library row, as the question before its delete counts them: null for a row a file hides,
 * since a version of its name may hold this row's copy (saved before the file came) or the file's, and the page cannot
 * know which.
 */
export function heldByRow(skill: { hidden: boolean; held: { versions: number } }): number | null {
  return skill.hidden ? null : skill.held.versions
}

/** What "Delete" on the library's row of a skill a file hides is named to assistive technology. */
export const hiddenDeleteLabel = (name: string): string => `Delete ${name}, the one written here`

/** What the reader is asked on leaving the form with edits not saved; null when nothing is asked (none, or the form goes on after a save). */
export function leaveSkillQuestion(leaving: { edited: boolean; own: boolean }): string | null {
  return leaving.edited && !leaving.own ? 'Leave without saving? Your edits to this skill are not stored.' : null
}

/** What the form holds: a new skill's name is typed, an edit's is the address's. */
export interface Draft {
  name: string
  description: string
  instructions: string
  tools: string[]
}

/** Whether the form holds anything but what it opened with; the order the tools were ticked in is no edit. */
export function isEdited(opened: Draft, now: Draft): boolean {
  const tools = (draft: Draft) => [...new Set(draft.tools)].sort().join('\n')

  return opened.name !== now.name || opened.description !== now.description || opened.instructions !== now.instructions || tools(opened) !== tools(now)
}

/**
 * The body of a save, as typed: a new skill's names itself; an edit's says when the page read the skill and which row
 * it read (its id, when it has one), never its name.
 */
export function saveBody(draft: Draft, edit: { savedAt: string | null; id?: number | null } | null): Record<string, unknown> {
  const fields = { description: draft.description, instructions: draft.instructions, tools: [...draft.tools] }

  if (edit === null) {
    return { name: draft.name, ...fields }
  }

  return typeof edit.id === 'number' ? { ...fields, saved_at: edit.savedAt, id: edit.id } : { ...fields, saved_at: edit.savedAt }
}

/** The body of a delete: the id of the row the page read when it has one, else none (a delete needs no body). */
export function deleteBody(id: number | null | undefined): { id: number } | undefined {
  return typeof id === 'number' ? { id } : undefined
}

/** One tool the form offers to tick: a registered one with its description, or one the skill names that is not registered. */
export interface ToolChoice {
  name: string
  text: string
  /** Said in the warning ink: a description that cannot be read, or a tool not registered here. */
  missing: boolean
  registered: boolean
}

/**
 * The tools to tick: every tool the registry has, in its order, with its description; then each tool the skill names
 * that is not registered, said so, so that unticking it is the way to save.
 */
export function toolChoices(registered: readonly { name: string; description: string | null }[], named: readonly string[]): ToolChoice[] {
  const known = new Set(registered.map((tool) => tool.name))
  const choices: ToolChoice[] = registered.map((tool) => ({ name: tool.name, ...toolDescription(tool.description), registered: true }))

  for (const name of new Set(named)) {
    if (!known.has(name)) {
      choices.push({ name, text: WRITE.notRegistered, missing: true, registered: false })
    }
  }

  return choices
}

/**
 * The tools a problem of the tools names as not registered (`no tool is registered as "x"`, the server's sentence),
 * once each, in its order: their boxes are the ones refused. Another sentence names none.
 */
export function refusedTools(lines: readonly string[]): string[] {
  const named = lines.map((line) => /^no tool is registered as "(.*)"$/.exec(line)?.[1]).filter((name): name is string => name !== undefined)

  return [...new Set(named)]
}

export type SkillField = 'name' | 'description' | 'instructions' | 'tools'

export const FIELDS: readonly SkillField[] = ['name', 'description', 'instructions', 'tools']

/** What the form does with an answer of a save: where to go (the skill's name), what to say under each field, and what in its alert. */
export interface SaveOutcome {
  go: string | null
  fields: Record<SkillField, string[]>
  alert: string | null
}

const noProblems = (): Record<SkillField, string[]> => ({ name: [], description: [], instructions: [], tools: [] })

const sentence = (value: unknown): string | null => (typeof value === 'string' && value !== '' ? value : null)

const messageOf = (body: unknown): string | null => (typeof body === 'object' && body !== null ? sentence((body as { message?: unknown }).message) : null)

/** The server's own sentence, said only of the answers that carry one meant for the reader: a 404, a 409 and a 422. */
const told = (status: number, body: unknown): string | null => ([404, 409, 422].includes(status) ? messageOf(body) : null)

const sentences = (value: unknown): string[] => (Array.isArray(value) ? value.filter((item): item is string => typeof item === 'string' && item !== '') : [])

/**
 * What an answer of `POST skills` or `PUT skills/{name}` means: its status and its parsed body (null when it had none;
 * status 0 is a request that got no answer). A 422's problems are said under the fields they are of; one of no field
 * (`saved_at`) in the alert, as is a refusal that names no field, so none is ever silent; so is a problem of the name in
 * an edit (`edit`), whose name is text and no field. A 409 is said in the alert, and the form keeps what was typed.
 */
export function saveOutcome(status: number, body: unknown, edit = false): SaveOutcome {
  const fields = noProblems()

  if (status === 200 || status === 201) {
    const name = sentence((body as { skill?: { name?: unknown } } | null)?.skill?.name)

    return { go: name, fields, alert: name === null ? SAVE_FAILED : null }
  }

  if (status === 422) {
    const problems = (body as { problems?: unknown } | null)?.problems
    const others: string[] = []

    if (typeof problems === 'object' && problems !== null && !Array.isArray(problems)) {
      for (const [key, value] of Object.entries(problems)) {
        if ((FIELDS as readonly string[]).includes(key) && !(edit && key === 'name')) {
          fields[key as SkillField] = sentences(value)
        } else {
          others.push(...sentences(value))
        }
      }
    }

    const named = FIELDS.some((field) => fields[field].length > 0)

    return { go: null, fields, alert: others.length > 0 ? others.join(' ') : named ? null : (messageOf(body) ?? SAVE_FAILED) }
  }

  if (status === 403) {
    return { go: null, fields, alert: WRITE.notAllowed }
  }

  if (status === 401 || status === 419) {
    return { go: null, fields, alert: 'Your session has ended: reload the page to save the skill.' }
  }

  if (status === 404 && edit) {
    return { go: null, fields, alert: DELETED_MEANWHILE }
  }

  return { go: null, fields, alert: told(status, body) ?? SAVE_FAILED }
}

/**
 * Whether an answer is the refusal of an edit's save after another's: a 409 of the route's own sentence, the one way the
 * answer tells it from the other 409s of an edit. After it the form offers to read the skill and to save over it.
 */
export function isStale(status: number, body: unknown, edit: boolean): boolean {
  return edit && status === 409 && messageOf(body) === REFUSED.stale
}

/**
 * What an answer of `DELETE skills/{name}` means: deleted, or the sentence the dialog says. A 404 is a skill another
 * deleted meanwhile: what was asked is so, and it counts as deleted.
 */
export function deleteOutcome(status: number, body: unknown): { deleted: boolean; alert: string | null } {
  if ((status === 200 && (body as { deleted?: unknown } | null)?.deleted === true) || status === 404) {
    return { deleted: true, alert: null }
  }

  // The route's stale refusal: the row the page read was deleted and made again under its name.
  if (status === 409 && messageOf(body) === REFUSED.stale) {
    return { deleted: false, alert: STALE_DELETE }
  }

  if (status === 403) {
    return { deleted: false, alert: WRITE.notAllowed }
  }

  if (status === 401 || status === 419) {
    return { deleted: false, alert: 'Your session has ended: reload the page to delete the skill.' }
  }

  return { deleted: false, alert: told(status, body) ?? DELETE_FAILED }
}

/**
 * Why an edit's address offers no form, from the skill its name reads (null when the library has none) and the library's
 * list (read only for a file's skill, to know whether a row hides under it): the route's own sentence, or the page's for
 * the name `new` (the form's address) and for a row whose name breaks the rule, decided from the name itself; null when
 * it may be edited.
 */
export function editRefusal(
  skill: { name: string; origin: string; hidden: boolean } | null,
  library: readonly { name: string; origin: string }[] | null,
): string | null {
  if (skill === null) {
    return REFUSED.notFound
  }

  if (!hasPage(skill.name)) {
    return NOT_HERE.newName
  }

  if (skill.origin === 'database') {
    return skill.hidden ? REFUSED.hiddenRow : keepsNameRule(skill.name) ? null : NOT_HERE.brokenName
  }

  return library?.some((entry) => entry.name === skill.name && entry.origin === 'database') === true ? REFUSED.hiddenRow : REFUSED.filesSkill
}

/**
 * What the form's page shows in place of the form, from the states of what it read, whether the reader may edit and
 * why an edit cannot be made here: reading, failing, a name not found or a refusal; the form once all is read.
 */
export function formPlace(input: { reads: readonly ResourceState[]; canEdit: boolean; refusal: string | null }): { state: ResourceState; sentence: string | null } {
  const { reads } = input

  if (reads.includes('loading')) {
    return { state: 'loading', sentence: null }
  }

  for (const state of ['failed', 'forbidden'] as const) {
    if (reads.includes(state)) {
      return { state, sentence: null }
    }
  }

  if (reads.includes('missing')) {
    return { state: 'missing', sentence: REFUSED.notFound }
  }

  if (!input.canEdit) {
    return { state: 'forbidden', sentence: WRITE.notAllowed }
  }

  return input.refusal === null ? { state: 'ready', sentence: null } : { state: 'forbidden', sentence: input.refusal }
}

/**
 * A save or a delete is said by the page it leads to (the skill's, or the library's): carried here once, keyed by the
 * page's path, and taken by the first page to ask, so it is heard once and never comes back on a reload or a return.
 */
let announced: { path: string; text: string } | null = null

export function announceSkill(path: string, text: string): void {
  announced = { path, text }
}

export function takeSkillAnnouncement(path: string): string | null {
  const found = announced
  announced = null

  return found !== null && found.path === path ? found.text : null
}
