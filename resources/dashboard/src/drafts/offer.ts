import { when } from '../format'
import { same } from '../plain'
import type { Entry, Place } from './store'

export type Offer =
  | { line: 'here'; since: null | { saved: number; next: number } }
  | { line: 'elsewhere'; number: number }
  | { line: 'form'; since: boolean }
  | { line: 'new' }
  | { line: 'shape' }
  | { line: 'gone' }
  | { line: 'rights' }

export type Button = 'continue' | 'discard' | 'show' | 'open'

/**
 * What a version's page reads now, as `against`: the id of the draft it shows (`shown`), the number of the version the
 * draft was made on (`draft`), the newest version, and the number a save would make (`next`).
 */
export interface VersionNow {
  shown: string
  draft: number
  newest: { id: string; number: number }
  next: number
}

export interface Now {
  shape: number
  exists: boolean
  mayChange: boolean
  /** A version's page gives a `VersionNow`; any other place gives what its save is checked against. */
  against: unknown
}

const THIS_THING: Record<Place, string> = {
  version: 'this version',
  time: 'this time',
  case: 'this case',
  'case-set': 'the runs, groups and judge',
  fences: 'these fences',
  skill: 'this skill',
  'knowledge-base': 'this knowledge base',
  document: 'this document',
  settings: 'the settings',
}

/** What a save since then changed, as a form's line names it. A version's line has a sentence of its own. */
const WHAT_MOVED: Partial<Record<Place, string>> = {
  time: "This flow's times have",
  case: "This flow's cases have",
  'case-set': "This flow's cases have",
  fences: 'These fences have',
  skill: 'This skill has',
  'knowledge-base': 'This knowledge base has',
  document: 'This document has',
  settings: 'The settings have',
}

const THING: Record<Place, string> = {
  version: 'version',
  time: 'time',
  case: 'case',
  'case-set': 'case set',
  fences: 'fences',
  skill: 'skill',
  'knowledge-base': 'knowledge base',
  document: 'document',
  settings: 'settings',
}

const KINDS: Record<Place, (of: string | null) => string> = {
  version: () => "A flow's version",
  time: (of) => `A time of ${of}`,
  case: (of) => `A case of ${of}`,
  'case-set': (of) => `The case set of ${of}`,
  fences: (of) => `The fences of ${of}`,
  skill: () => 'A skill',
  'knowledge-base': () => 'A knowledge base',
  document: (of) => `A document of ${of}`,
  settings: () => 'The settings',
}

/** Every sentence and label of the kept edits that is no line of an offer. */
export const KEPT = {
  buttons: { continue: 'Continue', discard: 'Discard', show: 'Show them', open: 'Open' },
  openVersion: (number: number): string => `Open version ${number}`,
  discardQuestion: (written: string): string => `Discard the unsaved edits from ${written}? They cannot be brought back.`,
  shownHeading: 'The edits, as they were kept',
  shownNote: 'Shown to be read and copied. Nothing here is typed.',
  keptAt: (time: string): string => `Kept in this browser at ${time}.`,
  notKept: 'This browser could not keep these edits: its storage is full or turned off. They are held only while this page is open.',
  anotherTabWrote: (place: Place, time: string): string => `Another tab changed the kept edits of ${THIS_THING[place]} at ${time}. What is kept is that tab's.`,
  anotherTabRemoved: (place: Place): string => `The kept edits of ${THIS_THING[place]} were removed in another tab. This page still holds them.`,
  leaving: 'Leaving with changes unsaved asks first.',
  head: 'Unsaved edits',
  listHeading: 'Unsaved edits',
  listNote: 'Edits you made and did not save, kept in this browser for 30 days. They are not on the server: another browser and another person do not have them.',
  keptUntil: (date: string): string => `kept until ${date}`,
  none: 'No unsaved edits are kept in this browser.',
  kind: (place: Place, of: string | null): string => KINDS[place](of),
  newThing: (place: Place): string => `A new ${THING[place]}`,
}

const SHAPE_SAID = 'They were made before the dashboard was updated and cannot be continued here.'

/** The rule: another shape, then a thing gone, then rights lost, then a new thing, else by the place. */
export function offered(entry: Entry, now: Now): Offer {
  if (entry.shape !== now.shape) {
    return { line: 'shape' }
  }

  if (!now.exists) {
    return { line: 'gone' }
  }

  if (!now.mayChange) {
    return { line: 'rights' }
  }

  if (isNewDraft(entry)) {
    return { line: 'new' }
  }

  if (entry.place === 'version') {
    const version = now.against as VersionNow

    if (version.shown !== entry.id) {
      return { line: 'elsewhere', number: version.draft }
    }

    return { line: 'here', since: entry.against === version.newest.id ? null : { saved: version.newest.number, next: version.next } }
  }

  return { line: 'form', since: !same(entry.against, now.against) }
}

/** What stands for the name of a time not stored yet, in a draft's id and in an address: a time may itself be named `new`, and none may hold `~`. */
export const NEW_TIME = '~new'

/** What the draft of a new thing has as its id, after its flow's or base's. A place left out has no new thing. */
const NEW_ID: Partial<Record<Place, string>> = { case: 'new', document: 'new', skill: 'new', 'knowledge-base': 'new', time: NEW_TIME }

export const isNewDraft = ({ place, id }: Pick<Entry, 'place' | 'id'>): boolean => id.slice(id.indexOf('/') + 1) === NEW_ID[place]

/** The line of a draft that can be continued, in the words of its place. */
function first(entry: Entry, at: Date): string {
  const written = when(entry.written, at)

  if (isNewDraft(entry)) {
    return `There is an unsaved new ${THING[entry.place]} from ${written}, kept in this browser.`
  }

  return `There are unsaved edits to ${THIS_THING[entry.place]} from ${written}, kept in this browser.`
}

/** What the line of an offer says, whole. */
export function sentence(entry: Entry, offer: Offer, at: Date): string {
  switch (offer.line) {
    case 'here':
      return offer.since === null ? first(entry, at) : `${first(entry, at)} Version ${offer.since.saved} has been saved since. Saving these edits makes version ${offer.since.next}.`
    case 'elsewhere':
      return `Version ${offer.number} has unsaved edits from ${when(entry.written, at)}.`
    case 'form':
      return offer.since
        ? `${first(entry, at)} ${WHAT_MOVED[entry.place]} been saved since. Continuing shows it as you left it, and saving that puts it in the place of what was saved since.`
        : first(entry, at)
    case 'new':
      return first(entry, at)
    case 'shape':
      return `${first(entry, at)} ${SHAPE_SAID}`
    case 'gone':
      // Fences are many: no "a".
      return `Unsaved edits from ${when(entry.written, at)} to ${entry.place === 'fences' ? 'fences' : `a ${THING[entry.place]}`} no longer there.`
    case 'rights':
      return `${first(entry, at)} You may no longer change it.`
  }
}

/** Such a line says what "not found" would, or a refusal: it stands in the place of the page's words. */
export const standsForPage = (offer: Offer): boolean => offer.line === 'gone' || offer.line === 'rights'

/** The buttons an offer shows, in order. */
export function buttons(offer: Offer): Button[] {
  switch (offer.line) {
    case 'shape':
    case 'gone':
    case 'rights':
      return ['show', 'discard']
    case 'elsewhere':
      return ['open', 'discard']
    default:
      return ['continue', 'discard']
  }
}
