import { VERSION_STATE } from '../evaluations/names'
import { date } from '../format'

/**
 * What the dashboard says of the library of skills and of one skill: the section's two pages. Names of skills, tools
 * and files stand in the monospaced face where the page draws them; the sentences here hold them as plain text.
 */

export const LIBRARY_LEAD =
  'Instructions an agent loads when a task calls for them. A version keeps its own copy of each skill it uses, so nothing here goes live until a new version is saved and evaluated.'

export const EMPTY_LIBRARY = 'There are no skills yet.'

/** A skill saved here whose name a file has: the file is read in its place. */
export const HIDDEN = 'A file of this name is read in its place, so this one is not used.'

/** What the page of a name the library does not have says. */
export const UNKNOWN_SKILL = 'There is no skill of that name in the library.'

/** The headings and leads of one skill's page, and what it says when a part is empty. */
export const SKILL_PAGE = {
  instructions: 'Instructions',
  instructionsLead: 'What the model reads once it has loaded the skill, or from its first turn on an agent given it at once. Until then it sees the name and the line above.',
  tools: 'Tools it brings',
  toolsLead: 'An agent given this skill has these tools without anyone ticking them.',
  noTool: 'It brings no tool.',
  turns:
    'A skill that brings a tool needs three model turns on its agent, one to load it, one to call the tool and one to answer, unless the agent is given it at once.',
  holders: 'Versions that hold it',
  holdersLead: 'Each keeps the text it was saved with. Changing the skill changes none of them.',
  noHolder: 'No version holds it yet.',
} as const

/** Where a skill is from: saved in the dashboard, or read from a SKILL.md of the application's code. */
export function originWord(origin: string): string {
  return origin === 'database' ? 'Written here' : 'From files'
}

/** Names as a sentence joins them: `a`, `a and b`, `a, b and c`. */
export function joined(names: readonly string[]): string {
  const all = [...names]
  const last = all.pop() ?? ''

  return all.length === 0 ? last : `${all.join(', ')} and ${last}`
}

/** The tools a skill brings, as the library's row lists them. */
export function toolsWords(tools: readonly string[]): string {
  return tools.length === 0 ? 'None' : joined(tools)
}

/**
 * How many versions hold a skill under its name, of which flows, and how many of their copies are not the library's (its
 * description, instructions or tools differ; a carried copy may be newer than the library's, so it is not said older).
 */
export function heldWords(held: { versions: number; flows: number; flow: string | null; older: number }): string {
  if (held.versions === 0) {
    return 'No version yet'
  }

  const versions = `${held.versions.toLocaleString('en-US')} ${held.versions === 1 ? 'version' : 'versions'}`
  const of =
    held.flows === 1 && held.flow !== null
      ? held.flow
      : `${held.flows.toLocaleString('en-US')} ${held.flows === 1 ? 'flow' : 'flows'}`
  const older = held.older === 0 ? '' : held.older === 1 ? ', one with another copy' : `, ${held.older.toLocaleString('en-US')} with another copy`

  return `${versions} of ${of}${older}`
}

/** When and by whom a skill saved here was saved last; null when neither is known. */
export function savedWords(savedAt: string | null, author: string | null): string | null {
  const when = date(savedAt)
  const who = author === null || author === '' ? null : author

  if (when === '') {
    return who
  }

  return who === null ? when : `${when}, by ${who}`
}

/** The same, as a sentence of the skill's page. */
export function savedLine(savedAt: string | null, author: string | null): string | null {
  const when = date(savedAt)
  const who = author === null || author === '' ? null : `by ${author}`

  if (when === '') {
    return who === null ? null : `Saved ${who}.`
  }

  return who === null ? `Saved on ${when}.` : `Saved on ${when}, ${who}.`
}

/** Why a skill cannot be given to an agent, as the library said it. */
export function problemWords(problem: string): string {
  return `This skill cannot be used: ${problem.replace(/\.+$/, '')}. No agent is offered it until it is mended.`
}

export interface NotePart {
  text: string
  /** Drawn in the monospaced face: a file's or a directory's name. */
  code: boolean
}

/** What the library says under its list of the skills that arrive as files; null when no directory is configured. */
export function filesNote(paths: readonly string[]): NotePart[] | null {
  if (paths.length === 0) {
    return null
  }

  const directories = paths.flatMap((path, index): NotePart[] => {
    const joint = index === 0 ? [] : [{ text: index === paths.length - 1 ? ' and ' : ', ', code: false }]

    return [...joint, { text: path, code: true }]
  })

  return [
    { text: "A skill also arrives as a file in the application's code: a directory with a ", code: false },
    { text: 'SKILL.md', code: true },
    { text: ' in it, under ', code: false },
    ...directories,
    { text: '. Those are read here and edited in the code.', code: false },
  ]
}

/** What the skill's page says beside a tool it brings: its description, or why there is none. */
export function toolLine(tool: { name: string; description: string | null; registered: boolean }): { text: string; missing: boolean } {
  if (!tool.registered) {
    return { text: 'not registered here', missing: true }
  }

  return tool.description === null ? { text: 'Its description cannot be read here.', missing: true } : { text: tool.description, missing: false }
}

/** A version that holds the skill, by its flow's name and its number. */
export function holderName(version: { number: number; flow: { slug: string; name: string } }): string {
  return `${version.flow.name}, version ${version.number}`
}

/** Names as a sentence joins them, each in the monospaced face. */
function joinedCode(names: readonly string[]): NotePart[] {
  return names.flatMap((name, index): NotePart[] => {
    const joint = index === 0 ? [] : [{ text: index === names.length - 1 ? ' and ' : ', ', code: false }]

    return [...joint, { text: name, code: true }]
  })
}

/** The tools a skill brings, as the agent's form says them under its tick. */
export function bringsWords(tools: readonly string[]): NotePart[] {
  return tools.length === 0 ? [{ text: 'Brings no tool.', code: false }] : [{ text: 'Brings ', code: false }, ...joinedCode(tools), { text: '.', code: false }]
}

/**
 * Under a ticked skill whose copy, held by the open version, differs from the library's: its description, instructions
 * or tools, so it is not said to be its text.
 */
export function changedSinceWords(number: number): string {
  return `It has changed in the library since version ${number} took it. Saving takes it as it is now.`
}

/** Under a ticked skill the open version holds a copy of that the library lacks: a save keeps a copy a node names. */
export function keptCopyWords(number: number): string {
  return `Version ${number} holds its copy, and a save keeps it.`
}

/** The same, unticked: a save keeps a copy only while a node names it. */
export function droppedCopyWords(number: number): string {
  return `Version ${number} holds its copy; a save that leaves it unticked drops it.`
}

export const READ_THE_SKILL = 'Read the skill'

/**
 * A line the agent's form says under a skill's tick; `link`: the line ends with the way to the skill's page. `clamp`: a
 * text that may run long (a skill's description), kept to three lines with its line breaks; when it is cut, the way to
 * the skill's page stands beside it, where the rest is read.
 */
export interface OptionLine {
  parts: NotePart[]
  warn: boolean
  link: boolean
  clamp: boolean
}

/** Joins a last plain part to the parts before it, so a line of parts reads as one sentence after another. */
function followedBy(parts: NotePart[], text: string): NotePart[] {
  const last = parts[parts.length - 1]

  return last !== undefined && !last.code ? [...parts.slice(0, -1), { text: `${last.text} ${text}`, code: false }] : [...parts, { text: ` ${text}`, code: false }]
}

/** Said after what a ticked skill brings, when the node is given its instructions with its own. */
export const GIVEN_AT_ONCE = 'Given at once.'

/**
 * What the agent's form says under a skill it offers, as S4 draws it. A copy the open version (number `number`) holds
 * that the library lacks: what the copy brings, and that a save keeps it while ticked; unticked, that a save drops it,
 * unless another node of the graph as it is being edited names it (`namedElsewhere`), since a save keeps a copy while any
 * node names it: then only that the version holds it. Else, ticked: what the library's skill brings, and when the
 * version's copy differs from it, that a save takes it as it is now. Unticked: its description.
 * A name neither has (stored, but offered by nobody) gets nothing: what it would bring cannot be known.
 * A ticked skill the node is given at once (`givenAtOnce`) says so after what it brings, in the same line.
 */
export function skillOptionLines(option: {
  ticked: boolean
  library: { description: string; tools: readonly string[] } | null
  held: { tools: readonly string[]; library: string } | null
  number: number
  namedElsewhere?: boolean
  givenAtOnce?: boolean
}): OptionLine[] {
  const { ticked, library, held, number } = option
  const once = ticked && option.givenAtOnce === true

  if (library === null) {
    const kept = ticked ? keptCopyWords(number) : option.namedElsewhere === true ? heldCopyWords(number) : droppedCopyWords(number)

    return held === null ? [] : [{ parts: followedBy(bringsWords(held.tools), once ? `${kept} ${GIVEN_AT_ONCE}` : kept), warn: false, link: false, clamp: false }]
  }

  if (!ticked) {
    return library.description === '' ? [] : [{ parts: [{ text: library.description, code: false }], warn: false, link: false, clamp: true }]
  }

  return [
    { parts: once ? followedBy(bringsWords(library.tools), GIVEN_AT_ONCE) : bringsWords(library.tools), warn: false, link: false, clamp: false },
    ...(held?.library === 'changed' ? [{ parts: [{ text: changedSinceWords(number), code: false }], warn: true, link: true, clamp: false }] : []),
  ]
}

/** The read-only panel's sentence of a held copy that differs from the library's: nothing is saved there. */
export function changedSinceTakenWords(number: number): string {
  return `It has changed in the library since version ${number} took it.`
}

/** What stands after the name of a held skill the library does not list, on the form and in the read-only panel. */
export const NOT_IN_LIBRARY = '(not in the library)'

/** What stands after the name of a held skill the library lists and cannot use (it has a problem). */
export const CANNOT_BE_USED = '(cannot be used from the library)'

/** The read-only panel's sentence of a held copy the library lacks or cannot use. */
export function heldCopyWords(number: number): string {
  return `Version ${number} holds its copy.`
}

/**
 * What the read-only panel says under an agent's stored `skills`, for one who may not edit or a version this application
 * cannot run, from what the open version holds alone (the registry is not read there): for each name the node lists
 * that the version holds, in the order listed and once, what its copy brings, and that it has changed in the library
 * since (in the warning ink, with the way to the skill's page), or that the library lacks it or cannot use it and the
 * version holds it. Nothing of a name the
 * version does not hold, of an item that is no name, or of a value that is no list.
 */
export function storedSkillLines(
  names: unknown,
  held: readonly { name: string; tools: readonly string[]; library: string }[] | null | undefined,
  number: number,
): { name: string; aside: string | null; lines: OptionLine[] }[] {
  if (!Array.isArray(names) || held === null || held === undefined) {
    return []
  }

  const listed = [...new Set(names.filter((name): name is string => typeof name === 'string'))]

  return listed.flatMap((name): { name: string; aside: string | null; lines: OptionLine[] }[] => {
    const copy = held.find((skill) => skill.name === name)

    if (copy === undefined) {
      return []
    }

    const brings = bringsWords(copy.tools)

    if (copy.library === 'missing' || copy.library === 'unusable') {
      return [
        {
          name,
          aside: copy.library === 'missing' ? NOT_IN_LIBRARY : CANNOT_BE_USED,
          lines: [{ parts: followedBy(brings, heldCopyWords(number)), warn: false, link: false, clamp: false }],
        },
      ]
    }

    return [
      {
        name,
        aside: null,
        lines: [
          { parts: brings, warn: false, link: false, clamp: false },
          ...(copy.library === 'changed' ? [{ parts: [{ text: changedSinceTakenWords(number), code: false }], warn: true, link: true, clamp: false }] : []),
        ],
      },
    ]
  })
}

/** What Components says under a tool of the usable library skills that bring it; null when none does. */
export function broughtByWords(skills: readonly string[]): string | null {
  return skills.length === 0 ? null : `Brought by ${joined(skills)}.`
}

/** A tool's description as the model is given it, or why there is none: it cannot be made here, or its description throws. */
export function toolDescription(description: string | null): { text: string; missing: boolean } {
  return description === null ? { text: 'Its description cannot be read here.', missing: true } : { text: description, missing: false }
}

/** What a run's step says of the skills its agent loaded; null when it loaded none. */
export function loadedWords(names: readonly string[]): string | null {
  return names.length === 0 ? null : `Loaded the ${names.length > 1 ? 'skills' : 'skill'} ${joined(names)}.`
}

/** What a run's step says of the skills its agent had from earlier turns of the thread; null when it had none. */
export function keptWords(names: readonly string[] | null | undefined): string | null {
  return names === null || names === undefined || names.length === 0 ? null : `Had the ${names.length > 1 ? 'skills' : 'skill'} ${joined(names)} from an earlier turn.`
}

/**
 * What a version's card and its canvas say of the skills it holds: their names, then those whose copy differs from the
 * library's (its description, instructions or tools), then those the library lists and cannot use (the skill it would
 * give has a problem), then those the library no longer has, the last three as warnings; nothing of a version that holds none.
 */
export function heldSkillsLines(held: readonly { name: string; library: string }[] | null | undefined): { text: string; warn: boolean }[] {
  if (held === null || held === undefined || held.length === 0) {
    return []
  }

  const names = held.map((skill) => skill.name)
  const changed = held.filter((skill) => skill.library === 'changed').map((skill) => skill.name)
  const unusable = held.filter((skill) => skill.library === 'unusable').map((skill) => skill.name)
  const missing = held.filter((skill) => skill.library === 'missing').map((skill) => skill.name)
  const several = (of: readonly string[]) => of.length > 1

  return [
    { text: `Holds ${held.length.toLocaleString('en-US')} ${several(names) ? 'skills' : 'skill'}: ${joined(names)}.`, warn: false },
    ...(changed.length > 0 ? [{ text: `${joined(changed)} ${several(changed) ? 'have' : 'has'} changed in the library since.`, warn: true }] : []),
    ...(unusable.length > 0 ? [{ text: `${joined(unusable)} cannot be used from the library now.`, warn: true }] : []),
    ...(missing.length > 0 ? [{ text: `${joined(missing)} ${several(missing) ? 'are' : 'is'} no longer in the library.`, warn: true }] : []),
  ]
}

/**
 * How a version's copy stands to the library's skill: its description, instructions and tools, any of which may differ,
 * and a carried copy may be newer than the library's. Only the active version is live, so only its other copy
 * is a warning; another version's is said quietly.
 */
export function holdsWords(version: { same: boolean; state: string }): { text: string; warn: boolean } {
  if (version.same) {
    return { text: 'Holds it as the library has it.', warn: false }
  }

  return version.state === VERSION_STATE.active
    ? { text: "Holds another copy than the library's, and answers with it. A new version takes the library's when it is saved.", warn: true }
    : { text: "Holds another copy than the library's. A new version takes the library's when it is saved.", warn: false }
}
