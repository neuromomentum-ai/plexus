import { describe, expect, it } from 'vitest'
import { ApiError, UnreadAnswer } from '../api'
import type { ImportedFlow } from '../types'
import { importedWords, importRefusal, isImportedFlow, mayBeImported } from './importFlow'
import { NO_ANSWERS } from '../testing'

const answer = (over: Partial<ImportedFlow> = {}): ImportedFlow => ({
  flow: { slug: 'decide', name: 'Decide', created: false },
  version: { id: 7, number: 3, state: 'draft', hash: 'abc' },
  created: true,
  notes: [],
  evaluation: null,
  ...over,
})

describe('importedWords', () => {
  it('says a version was made, a draft', () => {
    expect(importedWords(answer())).toEqual(['Decide: version 3 was made, a draft.'])
  })

  it('says first that a flow was made', () => {
    expect(importedWords(answer({ flow: { slug: 'decide', name: 'Decide', created: true } }))).toEqual([
      'The flow decide was made.',
      'Decide: version 3 was made, a draft.',
    ])
  })

  it('says a version the flow already holds was not made again', () => {
    expect(importedWords(answer({ created: false }))).toEqual([
      'Decide: the file is version 3, which this flow already holds. No version was made.',
    ])
  })

  it('gives each note, then the evaluation sentence as it is', () => {
    expect(importedWords(answer({ notes: ['One.', 'Two.'], evaluation: 'The evaluation was not taken.' }))).toEqual([
      'Decide: version 3 was made, a draft.',
      'Note: One.',
      'Note: Two.',
      'The evaluation was not taken.',
    ])
  })
})

describe('importRefusal', () => {
  it('gives the API message and its problems', () => {
    expect(importRefusal(new ApiError(422, 'x', { message: 'The file was not imported.', problems: ['a', 'b'] }))).toEqual({
      message: 'The file was not imported.',
      problems: ['a', 'b'],
    })
  })

  it('gives no problems when there are none', () => {
    expect(importRefusal(new ApiError(422, 'The file must be a JSON object.', { message: 'The file must be a JSON object.' }))).toEqual({
      message: 'The file must be a JSON object.',
      problems: [],
    })
  })

  it('says a 413 in its own words whatever the body', () => {
    const own = { message: 'The file is too large for this server to take.', problems: [] }

    expect(importRefusal(new ApiError(413, null, null))).toEqual(own)
    expect(importRefusal(new ApiError(413, null, { message: 'Other' }))).toEqual(own)
  })

  it.each([401, 419])('says an ended session for %i', (status) => {
    expect(importRefusal(new ApiError(status, null, { message: 'Page expired.' }))).toEqual({
      message: 'Your session has ended: reload the page to import the file.',
      problems: [],
    })
  })

  it('never stays silent: an answer it cannot read says the file could not be imported', () => {
    expect(importRefusal(new ApiError(415, null, null)).message).toBe('The file could not be imported.')
    expect(importRefusal(new ApiError(415, null, { message: '' })).message).toBe('The file could not be imported.')
  })

  // Fails without: a fault of the server or of a proxy read as a flow that may be there, for which the list is read again.
  it.each(NO_ANSWERS.filter(([status]) => status !== 0))('says that the flow may have been imported where a %i with %j came', (status, body) => {
    const error = new ApiError(status, null, body)

    expect(importRefusal(error)).toEqual({ message: 'No answer came: the flow may have been imported. Look at the flows before importing it again.', problems: [] })
    expect(mayBeImported(error)).toBe(true)
  })

  // Fails without: the list read again only after an answer that leaves the import open.
  it('takes a refusal, and a file that was not sent, for no import', () => {
    expect([new ApiError(422, null, null), new TypeError('Failed to fetch')].map(mayBeImported)).toEqual([false, false])
    expect(mayBeImported(new UnreadAnswer(200))).toBe(true)
  })

  it('says an answer of success that could not be read as a flow that may have been imported, whatever its status', () => {
    const unread = {
      message: 'The answer could not be read: the flow may have been imported. Look at the flows before you import it again.',
      problems: [],
    }

    expect(importRefusal(new UnreadAnswer(200))).toEqual(unread)
    expect(importRefusal(new UnreadAnswer(201))).toEqual(unread)
  })

  it('says no answer at all as a file that could not be sent, to be chosen again', () => {
    // A browser that cannot read the chosen file (it was changed on disk since) sends nothing and the fetch fails.
    const unsent = { message: 'The file could not be sent: choose it again and import.', problems: [] }

    expect(importRefusal(new TypeError('Failed to fetch'))).toEqual(unsent)
    expect(importRefusal(null)).toEqual(unsent)
  })
})

describe('isImportedFlow', () => {
  it('passes the report of an imported flow, with or without an evaluation sentence', () => {
    expect(isImportedFlow(answer())).toBe(true)
    expect(isImportedFlow(answer({ evaluation: 'The evaluation was not taken.', notes: ['One.'] }))).toBe(true)
  })

  it('passes a report whose version numbers are strings of digits, as a driver that gives numbers as strings answers', () => {
    expect(isImportedFlow({ ...answer(), version: { id: '7', number: '3' } })).toBe(true)
  })

  it('fails what is JSON but no report', () => {
    expect(isImportedFlow({})).toBe(false)
    expect(isImportedFlow(null)).toBe(false)
    expect(isImportedFlow([])).toBe(false)
    expect(isImportedFlow('imported')).toBe(false)
  })

  it('fails a report that lacks what the dialog reads', () => {
    expect(isImportedFlow({ ...answer(), flow: undefined })).toBe(false)
    expect(isImportedFlow({ ...answer(), notes: undefined })).toBe(false)
    expect(isImportedFlow({ ...answer(), flow: { name: 'Decide', created: false } })).toBe(false)
    expect(isImportedFlow({ ...answer(), flow: { slug: 'decide', name: 'Decide' } })).toBe(false)
    expect(isImportedFlow({ ...answer(), version: { id: 7, number: null } })).toBe(false)
    expect(isImportedFlow({ ...answer(), version: { id: 7, number: '' } })).toBe(false)
    expect(isImportedFlow({ ...answer(), version: { id: 7, number: 'x' } })).toBe(false)
    expect(isImportedFlow({ ...answer(), version: { id: '', number: 3 } })).toBe(false)
    expect(isImportedFlow({ ...answer(), created: 'yes' })).toBe(false)
    expect(isImportedFlow({ ...answer(), evaluation: 4 })).toBe(false)
    expect(isImportedFlow({ ...answer(), evaluation: undefined })).toBe(false)
  })
})
