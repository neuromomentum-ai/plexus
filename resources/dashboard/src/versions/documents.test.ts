import { describe, expect, it } from 'vitest'
import {
  activeBehind,
  activeBehindBothWords,
  activeBehindLibraryWords,
  activeBehindWords,
  announceDrafted,
  asNowWords,
  behindLibraryWords,
  behindWords,
  DRAFT_BUTTON,
  draftedWords,
  draftEditsReason,
  draftRefusal,
  documentsLines,
  goneWords,
  mayDraft,
  named,
  takeDrafted,
  unreadableWords,
  wouldAnswerWords,
} from './documents'
import { NO_ANSWERS } from '../testing'

describe('the library, as the documents say it', () => {
  it('says the documents of one base or several have changed in the library', () => {
    expect(behindLibraryWords(['faq'])).toBe('The documents of "faq" have changed in the library since this version was made.')
    expect(behindLibraryWords(['a', 'b', 'c'])).toBe('The documents of "a", "b" and "c" have changed in the library since this version was made.')
  })

  it('says one base or several are no longer in the library, and the version keeps what it was made with', () => {
    expect(goneWords(['faq'])).toBe('"faq" is no longer in the library: this version keeps the documents it was made with.')
    expect(goneWords(['faq', 'prices'])).toBe('"faq" and "prices" are no longer in the library: this version keeps the documents it was made with.')
  })

  it("says who gives the documents a press puts in, as the server's note says it, in its five forms", () => {
    expect(asNowWords(1, false)).toBe('as their source gives them now')
    expect(asNowWords(2, false)).toBe('as their sources give them now')
    expect(asNowWords(0, true)).toBe('as the library holds them now')
    expect(asNowWords(1, true)).toBe('as their source gives and the library holds them now')
    expect(asNowWords(3, true)).toBe('as their sources give and the library holds them now')
  })

  it('says the version a press made as before when the library gave nothing, and as the library holds them when it alone did', () => {
    expect(draftedWords(3, 2, 1)).toBe('Version 3 is version 2 with the documents as their source gives them now.')
    expect(draftedWords(3, 2, 0, true)).toBe('Version 3 is version 2 with the documents as the library holds them now.')
    expect(draftedWords(3, 2, 2, true)).toBe('Version 3 is version 2 with the documents as their sources give and the library holds them now.')
  })

  // Fails without: the words handed in carried as they are, for the version made alone.
  it('carries the words of a press to the page of the version made, once', () => {
    announceDrafted('flow', 3, 'Made.')
    expect(takeDrafted('flow', '2')).toBeNull()
    announceDrafted('flow', 3, 'Made.')
    expect(takeDrafted('flow', '3')).toBe('Made.')
    expect(takeDrafted('flow', '3')).toBeNull()
  })

  it('says, in order, behind its source, behind the library, unreadable, gone', () => {
    expect(documentsLines({ behind: ['a'], unreadable: ['b'], library: { behind: ['c'], gone: ['d'] } })).toEqual([
      'The documents of "a" have changed at their source since this version was made.',
      'The documents of "c" have changed in the library since this version was made.',
      'The source of "b" cannot be read here, so it cannot be told whether its documents have changed.',
      '"d" is no longer in the library: this version keeps the documents it was made with.',
    ])
  })

  it('says exactly what it said for an answer with no library, or an empty one', () => {
    const plain = { behind: ['a'], unreadable: ['b'] }

    expect(documentsLines({ ...plain, library: { behind: [], gone: [] } })).toEqual(documentsLines(plain))
    expect(documentsLines({ behind: [], unreadable: [], library: { behind: [], gone: [] } })).toEqual([])
  })

  it('may be drafted when behind in either place and nothing is unreadable', () => {
    const library = (behind: string[], gone: string[] = []) => ({ behind, gone })

    expect(mayDraft({ behind: ['a'], unreadable: [] })).toBe(true)
    expect(mayDraft({ behind: [], unreadable: [], library: library(['c']) })).toBe(true)
    expect(mayDraft({ behind: ['a'], unreadable: [], library: library(['c']) })).toBe(true)
    expect(mayDraft({ behind: ['a'], unreadable: ['b'] })).toBe(false)
    expect(mayDraft({ behind: [], unreadable: ['b'], library: library(['c']) })).toBe(false)
    expect(mayDraft({ behind: [], unreadable: [] })).toBe(false)
    expect(mayDraft({ behind: [], unreadable: [], library: library([], ['d']) })).toBe(false)
    expect(mayDraft(undefined)).toBe(false)
    expect(mayDraft(null)).toBe(false)
  })
})

describe('named', () => {
  it('quotes one base, joins two with "and", and three with commas and "and"', () => {
    expect(named(['documents'])).toBe('"documents"')
    expect(named(['a', 'b'])).toBe('"a" and "b"')
    expect(named(['a', 'b', 'c'])).toBe('"a", "b" and "c"')
  })
})

describe('behindWords', () => {
  it('says one base has changed at its source', () => {
    expect(behindWords(['documents'])).toBe('The documents of "documents" have changed at their source since this version was made.')
  })

  it('says several bases have changed at their sources', () => {
    expect(behindWords(['a', 'b'])).toBe('The documents of "a" and "b" have changed at their sources since this version was made.')
    expect(behindWords(['a', 'b', 'c'])).toBe('The documents of "a", "b" and "c" have changed at their sources since this version was made.')
  })
})

describe('unreadableWords', () => {
  it('says the source of one base cannot be read, in the singular', () => {
    expect(unreadableWords(['documents'])).toBe('The source of "documents" cannot be read here, so it cannot be told whether its documents have changed.')
  })

  it('says the sources of several cannot be read, in the plural', () => {
    expect(unreadableWords(['a', 'b'])).toBe('The sources of "a" and "b" cannot be read here, so it cannot be told whether their documents have changed.')
    expect(unreadableWords(['a', 'b', 'c'])).toBe('The sources of "a", "b" and "c" cannot be read here, so it cannot be told whether their documents have changed.')
  })
})

describe('documentsLines', () => {
  it('says nothing when both lists are empty, or no documents were answered', () => {
    expect(documentsLines({ behind: [], unreadable: [] })).toEqual([])
    expect(documentsLines(undefined)).toEqual([])
    expect(documentsLines(null)).toEqual([])
  })

  it('says what is behind, then what cannot be read', () => {
    expect(documentsLines({ behind: ['a'], unreadable: ['b', 'c'] })).toEqual([
      'The documents of "a" have changed at their source since this version was made.',
      'The sources of "b" and "c" cannot be read here, so it cannot be told whether their documents have changed.',
    ])
    expect(documentsLines({ behind: [], unreadable: ['b'] })).toEqual([
      'The source of "b" cannot be read here, so it cannot be told whether its documents have changed.',
    ])
  })
})

describe('activeBehindWords', () => {
  it('says the active version answers with the documents it was made with', () => {
    expect(activeBehindWords(4, ['documents'])).toBe('Version 4 answers with the documents it was made with; those of "documents" have changed at their source since.')
  })

  it('names several bases and their sources', () => {
    expect(activeBehindWords(4, ['a', 'b'])).toBe('Version 4 answers with the documents it was made with; those of "a" and "b" have changed at their sources since.')
    expect(activeBehindWords(2, ['a', 'b', 'c'])).toBe('Version 2 answers with the documents it was made with; those of "a", "b" and "c" have changed at their sources since.')
  })
})

describe('activeBehindLibraryWords', () => {
  it('says those of the base have changed in the library', () => {
    expect(activeBehindLibraryWords(2, ['harbour-office'])).toBe('Version 2 answers with the documents it was made with; those of "harbour-office" have changed in the library since.')
    expect(activeBehindLibraryWords(2, ['a', 'b', 'c'])).toBe('Version 2 answers with the documents it was made with; those of "a", "b" and "c" have changed in the library since.')
  })
})

describe('activeBehindBothWords', () => {
  it('says it in one sentence, the sources first', () => {
    expect(activeBehindBothWords(2, ['site'], ['harbour-office'])).toBe(
      'Version 2 answers with the documents it was made with; those of "site" have changed at their source and those of "harbour-office" in the library since.',
    )
    expect(activeBehindBothWords(2, ['a', 'b'], ['c', 'd'])).toBe(
      'Version 2 answers with the documents it was made with; those of "a" and "b" have changed at their sources and those of "c" and "d" in the library since.',
    )
  })
})

describe('activeBehind', () => {
  const at = (documents: { behind: string[]; unreadable: string[]; library?: { behind: string[]; gone: string[] } }) => ({ active_version: { id: 7, number: 2, documents } })

  it('says the library alone, the source alone byte for byte, or both', () => {
    expect(activeBehind(at({ behind: [], unreadable: [], library: { behind: ['harbour-office'], gone: [] } }))).toEqual({
      sentence: activeBehindLibraryWords(2, ['harbour-office']),
      number: 2,
    })
    expect(activeBehind(at({ behind: ['site'], unreadable: [], library: { behind: [], gone: ['x'] } }))?.sentence).toBe(activeBehindWords(2, ['site']))
    expect(activeBehind(at({ behind: ['site'], unreadable: [], library: { behind: ['harbour-office'], gone: [] } }))).toEqual({
      sentence: activeBehindBothWords(2, ['site'], ['harbour-office']),
      number: 2,
    })
  })

  it('says nothing of a base the library no longer has, or of an empty library answer', () => {
    expect(activeBehind(at({ behind: [], unreadable: [], library: { behind: [], gone: ['x'] } }))).toBeNull()
    expect(activeBehind(at({ behind: [], unreadable: [], library: { behind: [], gone: [] } }))).toBeNull()
  })

  it('is the sentence and the number of the version to open when the active version is behind', () => {
    expect(activeBehind({ active_version: { id: 7, number: 4, documents: { behind: ['documents'], unreadable: [] } } })).toEqual({
      sentence: 'Version 4 answers with the documents it was made with; those of "documents" have changed at their source since.',
      number: 4,
    })
  })

  it('is null with no active version, nothing behind, or no documents answered', () => {
    expect(activeBehind({ active_version: null })).toBeNull()
    expect(activeBehind({ active_version: { id: 7, number: 4, documents: { behind: [], unreadable: ['documents'] } } })).toBeNull()
    expect(activeBehind({ active_version: { id: 7, number: 4 } })).toBeNull()
  })
})

describe('wouldAnswerWords', () => {
  it('says the version would answer with the documents it was made with', () => {
    expect(wouldAnswerWords(4)).toBe('Version 4 would answer with the documents it was made with.')
  })
})

describe('the press', () => {
  it('is worded once', () => {
    expect(DRAFT_BUTTON).toBe('Draft with the current documents')
    expect(draftEditsReason(DRAFT_BUTTON)).toBe('Save or discard your edits to draft with the current documents.')
  })

  it('says what the new version is, with one source or several', () => {
    expect(draftedWords(8, 4, 1)).toBe('Version 8 is version 4 with the documents as their source gives them now.')
    expect(draftedWords(8, 4, 2)).toBe('Version 8 is version 4 with the documents as their sources give them now.')
    expect(draftedWords(3, 1, 0)).toBe('Version 3 is version 1 with the documents as their source gives them now.')
  })

  it('words an ended session in the page\'s own words', () => {
    expect(draftRefusal(419, { message: 'CSRF token mismatch.' }, DRAFT_BUTTON)).toBe('Your session has ended: reload the page to draft with the current documents.')
    expect(draftRefusal(401, null, DRAFT_BUTTON)).toBe('Your session has ended: reload the page to draft with the current documents.')
  })

  it('says the server\'s sentence for a refusal, and a sentence of its own when there is none', () => {
    expect(draftRefusal(409, { message: 'The source of "documents" cannot be read here, so no draft was made.' }, DRAFT_BUTTON)).toBe(
      'The source of "documents" cannot be read here, so no draft was made.',
    )
    expect(draftRefusal(409, { message: 'This application cannot run version 3, so no draft can be made of it here.' }, DRAFT_BUTTON)).toBe(
      'This application cannot run version 3, so no draft can be made of it here.',
    )
    expect(draftRefusal(403, { message: 'This action is unauthorized.' }, DRAFT_BUTTON)).toBe('You may not draft a version.')
    expect(draftRefusal(404, null, DRAFT_BUTTON)).toBe('No draft could be made.')
    expect(draftRefusal(409, { message: '' }, DRAFT_BUTTON)).toBe('No draft could be made.')
  })

  // Fails without: the server's sentence at every status that is a refusal, and a sentence of its own where there is none.
  it.each([404, 409, 413, 422, 429])('says a %i in the server\'s sentence, else in its own', (status) => {
    expect(draftRefusal(status, { message: 'As the server says it.' }, DRAFT_BUTTON)).toBe('As the server says it.')
    expect(draftRefusal(status, null, DRAFT_BUTTON)).toBe('No draft could be made.')
  })

  // Fails without: a lost answer read as a draft that may be there.
  it.each(NO_ANSWERS)('says that the draft may have been made where no answer came (%i, %j)', (status, body) => {
    expect(draftRefusal(status, body, DRAFT_BUTTON)).toBe("No answer came: the draft may have been made. Look at the flow's versions before making it again.")
  })
})
