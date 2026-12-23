import { describe, expect, it } from 'vitest'
import { buttons, KEPT, offered, sentence, type Now, type Offer } from './offer'
import type { Entry, Place } from './store'
import { draftEntry } from './testing'

// Written without a zone: the line says the browser's clock, so these read the same in every zone.
const AT = new Date('2026-12-14T10:00:00')
const WRITTEN = '2026-12-14T14:32:00'

const entry = (place: Place, over: Partial<Entry> = {}): Entry => draftEntry(place, '7', { written: WRITTEN, against: 'stamp', ...over })

const NOW: Now = { shape: 1, exists: true, mayChange: true, against: 'stamp' }
const SHAPE_LINE = 'They were made before the dashboard was updated and cannot be continued here.'
const SAVED_SINCE = 'Continuing shows it as you left it, and saving that puts it in the place of what was saved since.'

type Row = [string, Entry, Partial<Now>, Offer, string, string[]]

const versionNow = (over: Record<string, unknown> = {}) => ({ shown: 'news/v5', draft: 5, newest: { id: 'v5', number: 5 }, next: 6, ...over })

const rows: Row[] = [
  ['the version the draft was made on', entry('version', { id: 'news/v5', against: 'v5' }), { against: versionNow() }, { line: 'here', since: null }, 'There are unsaved edits to this version from today, 14:32, kept in this browser.', ['continue', 'discard']],
  ['that version with a newer one saved since', entry('version', { id: 'news/v5', against: 'v5' }), { against: versionNow({ newest: { id: 'v8', number: 8 }, next: 9 }) }, { line: 'here', since: { saved: 8, next: 9 } }, 'There are unsaved edits to this version from today, 14:32, kept in this browser. Version 8 has been saved since. Saving these edits makes version 9.', ['continue', 'discard']],
  ['another version of the flow', entry('version', { id: 'news/v5', against: 'v5' }), { against: versionNow({ shown: 'news/v7', draft: 5 }) }, { line: 'elsewhere', number: 5 }, 'Version 5 has unsaved edits from today, 14:32.', ['open', 'discard']],
  ['a case', entry('case'), {}, { line: 'form', since: false }, 'There are unsaved edits to this case from today, 14:32, kept in this browser.', ['continue', 'discard']],
  ['a case, saved since', entry('case'), { against: 'newer' }, { line: 'form', since: true }, `There are unsaved edits to this case from today, 14:32, kept in this browser. This flow's cases have been saved since. ${SAVED_SINCE}`, ['continue', 'discard']],
  ['the settings, saved since', entry('settings', { against: { at: 1 } }), { against: { at: 2 } }, { line: 'form', since: true }, `There are unsaved edits to the settings from today, 14:32, kept in this browser. The settings have been saved since. ${SAVED_SINCE}`, ['continue', 'discard']],
  ['a new time', entry('time', { id: 'news/~new' }), {}, { line: 'new' }, 'There is an unsaved new time from today, 14:32, kept in this browser.', ['continue', 'discard']],
  ['a draft of another shape', entry('skill', { shape: 1 }), { shape: 2 }, { line: 'shape' }, `There are unsaved edits to this skill from today, 14:32, kept in this browser. ${SHAPE_LINE}`, ['show', 'discard']],
  ['fences that are gone', entry('fences'), { exists: false }, { line: 'gone' }, 'Unsaved edits from today, 14:32 to fences no longer there.', ['show', 'discard']],
  ['a thing that is gone', entry('document'), { exists: false }, { line: 'gone' }, 'Unsaved edits from today, 14:32 to a document no longer there.', ['show', 'discard']],
  ['a thing the person may no longer change', entry('knowledge-base'), { mayChange: false }, { line: 'rights' }, 'There are unsaved edits to this knowledge base from today, 14:32, kept in this browser. You may no longer change it.', ['show', 'discard']],
]

describe('offered: every line of a kept draft', () => {
  // Fails without: offered(), sentence() and buttons() in drafts/offer.ts.
  it.each(rows)('%s', (_, kept, over, offer, said, pressed) => {
    expect(offered(kept, { ...NOW, ...over })).toEqual(offer)
    expect(sentence(kept, offer, AT)).toBe(said)
    expect(buttons(offer)).toEqual(pressed)
  })

  // Fails without: the order of the rule, another shape first, then gone, then rights, then a new thing.
  it('reads another shape before a thing gone, rights lost and a new thing', () => {
    const all = { shape: 2, exists: false, mayChange: false }

    expect(offered(entry('time', { id: '~new' }), { ...NOW, ...all }).line).toBe('shape')
    expect(offered(entry('time', { id: '~new' }), { ...NOW, ...all, shape: 1 }).line).toBe('gone')
    expect(offered(entry('time', { id: '~new' }), { ...NOW, ...all, shape: 1, exists: true }).line).toBe('rights')
    expect(offered(entry('time', { id: '~new' }), { ...NOW, ...all, shape: 1, exists: true, mayChange: true }).line).toBe('new')
  })

  // Fails without: the new thing's own line standing in front of the sentence of a shape or rights it cannot be continued by.
  it('says a new thing in its own line even where it cannot be continued', () => {
    expect(sentence(entry('case', { id: 'news/new' }), { line: 'rights' }, AT)).toBe('There is an unsaved new case from today, 14:32, kept in this browser. You may no longer change it.')
  })

  // Fails without: the rule of a new thing asked by place, so that a flow or a time called "new" is never told what was saved since.
  it.each<[Place, string, Offer['line']]>([
    ['case', 'news/new', 'new'],
    ['document', 'manual/new', 'new'],
    ['skill', 'new', 'new'],
    ['knowledge-base', 'new', 'new'],
    ['time', '~new', 'new'],
    ['time', 'news/~new', 'new'],
    ['time', 'news/new', 'form'],
    ['case', 'new/one', 'form'],
    ['case', 'news/a/new', 'form'],
    ['case-set', 'new', 'form'],
    ['fences', 'new', 'form'],
    ['settings', 'settings', 'form'],
  ])('of a %s with the id %s, saved since, says the line %s', (place, id, line) => {
    const kept = entry(place, { id })

    expect(offered(kept, { ...NOW, against: 'newer' }).line).toBe(line)
    expect(sentence(kept, { line: 'shape' }, AT).startsWith('There is an unsaved new ')).toBe(line === 'new')
  })

  // Fails without: the place's own words for what moved and what it is.
  it.each<[Place, string, string]>([
    ['case-set', 'the runs, groups and judge', "This flow's cases have"],
    ['fences', 'these fences', 'These fences have'],
    ['skill', 'this skill', 'This skill has'],
    ['knowledge-base', 'this knowledge base', 'This knowledge base has'],
    ['document', 'this document', 'This document has'],
    ['time', 'this time', "This flow's times have"],
  ])('names a %s in its own words', (place, thing, what) => {
    expect(sentence(entry(place), { line: 'form', since: true }, AT)).toBe(`There are unsaved edits to ${thing} from today, 14:32, kept in this browser. ${what} been saved since. ${SAVED_SINCE}`)
  })
})

describe('the words that are no line', () => {
  // Fails without: KEPT in drafts/offer.ts, which holds every label and sentence beside the lines.
  it('holds the labels and sentences', () => {
    expect(KEPT.discardQuestion('yesterday, 16:05')).toBe('Discard the unsaved edits from yesterday, 16:05? They cannot be brought back.')
    expect(KEPT.openVersion(5)).toBe('Open version 5')
    expect(KEPT.keptAt('14:32')).toBe('Kept in this browser at 14:32.')
    expect(KEPT.anotherTabWrote('version', '14:32')).toBe("Another tab changed the kept edits of this version at 14:32. What is kept is that tab's.")
    expect(KEPT.anotherTabWrote('settings', '14:32')).toBe("Another tab changed the kept edits of the settings at 14:32. What is kept is that tab's.")
    expect(KEPT.anotherTabRemoved('fences')).toBe('The kept edits of these fences were removed in another tab. This page still holds them.')
    expect(KEPT.kind('document', 'Manual')).toBe('A document of Manual')
    expect(KEPT.kind('settings', null)).toBe('The settings')
    expect(KEPT.kind('time', 'news')).toBe('A time of news')
    expect(KEPT.keptUntil('13 Jan 2027')).toBe('kept until 13 Jan 2027')
  })
})
