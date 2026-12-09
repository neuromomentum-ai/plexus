import { describe, expect, it } from 'vitest'
import { BASE_PAGE, basePageOf, documentsWords, EMPTY_LIBRARY, heldByWords, holderWords, LIBRARY_LEAD, NO_DESCRIPTION, NO_DOCUMENT, SOURCES_NOTE, sentWords, UNKNOWN_BASE } from './library'

describe('the sentences said as they are', () => {
  it('says what the library is, and what it says when it is empty or a base has nothing', () => {
    expect(LIBRARY_LEAD).toBe(
      'Documents an agent is given whole, with its instructions, on every call. A version keeps its own copy of each base it uses, so nothing here goes live until a new version is drafted and evaluated.',
    )
    expect(EMPTY_LIBRARY).toBe('There are no knowledge bases yet.')
    expect(NO_DESCRIPTION).toBe('No description.')
    expect(NO_DOCUMENT).toBe('This base has no document yet. No node is offered it until it has one.')
    expect(UNKNOWN_BASE).toBe('There is no knowledge base of that name in the library.')
  })

  it('says, under the list, where the other documents come from', () => {
    expect(SOURCES_NOTE).toBe(
      "Documents can also come from the application's own code, as a source it registers. Those are listed on Components and are not edited here.",
    )
  })

  it("says the headings and leads of one base's page", () => {
    expect(BASE_PAGE).toEqual({
      documents: 'Documents',
      text: 'Its text',
      holders: 'Versions that hold it',
      holdersLead:
        'Each keeps the documents it was made with. Changing them here changes none of them: "Draft with the current documents", on a version, makes a draft with these.',
      noHolder: 'No version holds it yet.',
    })
  })
})

describe('documentsWords', () => {
  it('says None for a base with no document, else the count and the size', () => {
    expect(documentsWords(0, 0)).toBe('None')
    expect(documentsWords(1, 2048)).toBe('1 document, 2 KiB')
    expect(documentsWords(3, 12288)).toBe('3 documents, 12 KiB')
  })
})

describe('heldByWords', () => {
  const held = (over: Partial<{ versions: number; flows: number; flow: string | null; behind: number }>) => ({ versions: 0, flows: 0, flow: null, behind: 0, ...over })

  it('says no version yet when none holds it', () => {
    expect(heldByWords(held({}))).toBe('No version yet')
  })

  it("says the versions and the flow's name when it is one flow", () => {
    expect(heldByWords(held({ versions: 1, flows: 1, flow: 'Informed' }))).toBe('1 version of Informed')
    expect(heldByWords(held({ versions: 2, flows: 1, flow: 'Harbour assistant' }))).toBe('2 versions of Harbour assistant')
  })

  it('says the number of flows when they are several, or when the one has no name', () => {
    expect(heldByWords(held({ versions: 3, flows: 2 }))).toBe('3 versions of 2 flows')
    expect(heldByWords(held({ versions: 2, flows: 1, flow: null }))).toBe('2 versions of 1 flow')
  })

  it('says how many are behind the library: one, or the number', () => {
    expect(heldByWords(held({ versions: 1, flows: 1, flow: 'Informed', behind: 1 }))).toBe('1 version of Informed, one behind the library')
    expect(heldByWords(held({ versions: 3, flows: 1, flow: 'Harbour assistant', behind: 2 }))).toBe('3 versions of Harbour assistant, 2 behind the library')
    expect(heldByWords(held({ versions: 3, flows: 2, behind: 1 }))).toBe('3 versions of 2 flows, one behind the library')
    expect(heldByWords(held({ versions: 3, flows: 2, behind: 2 }))).toBe('3 versions of 2 flows, 2 behind the library')
  })
})

describe('sentWords', () => {
  it('says what a node given the base is sent', () => {
    expect(sentWords(3, 12288)).toBe('A node given this base is sent all of it, in this order, with every call: 3 documents, 12 KiB.')
    expect(sentWords(1, 2048)).toBe('A node given this base is sent all of it, in this order, with every call: 1 document, 2 KiB.')
  })
})

describe('holderWords', () => {
  it('says a version that holds the documents as the library has them, in the muted ink, of any state', () => {
    for (const state of ['draft', 'passed', 'active', 'retired']) {
      expect(holderWords({ state, library: 'same' })).toEqual({ text: 'Holds the documents as the library has them.', warn: false })
    }
  })

  it('says a version behind: in the warning ink only of the active one, which answers with them', () => {
    expect(holderWords({ state: 'active', library: 'behind' })).toEqual({
      text: "Its documents are not the library's any more, and it answers with them.",
      warn: true,
    })

    for (const state of ['draft', 'passed', 'retired']) {
      expect(holderWords({ state, library: 'behind' })).toEqual({ text: "Its documents are not the library's any more.", warn: false })
    }
  })

  it('says a version whose base now has no document: in the warning ink only of the active one', () => {
    expect(holderWords({ state: 'active', library: 'gone' })).toEqual({
      text: 'Keeps the documents it was made with, and answers with them; the library has none now.',
      warn: true,
    })

    for (const state of ['draft', 'passed', 'retired']) {
      expect(holderWords({ state, library: 'gone' })).toEqual({ text: 'Keeps the documents it was made with; the library has none now.', warn: false })
    }
  })

  it('reads a word it does not know as behind', () => {
    expect(holderWords({ state: 'active', library: 'elsewhere' })).toEqual(holderWords({ state: 'active', library: 'behind' }))
    expect(holderWords({ state: 'draft', library: '' })).toEqual(holderWords({ state: 'draft', library: 'behind' }))
  })
})

describe('basePageOf', () => {
  it("is the route of a base's page, with the name as its parameter", () => {
    expect(basePageOf('harbour-office')).toEqual({ name: 'knowledge-base', params: { name: 'harbour-office' } })
  })

  it("is none for a name the library cannot be asked for, as it is for a skill's: the page would only say there is no such base", () => {
    for (const name of ['Not_A_Name', 'a--b', '-a', 'a-', '12', '', 'a b', 'x'.repeat(65)]) {
      expect(basePageOf(name), name).toBeNull()
    }
    expect(basePageOf('x'.repeat(64))).not.toBeNull()
    expect(basePageOf('a1-b2')).not.toBeNull()
  })

  it("is none for the name new, the address of the form of a new base: a base of that name has no page", () => {
    expect(basePageOf('new')).toBeNull()
    expect(basePageOf('news')).not.toBeNull()
    expect(basePageOf('new-base')).not.toBeNull()
  })
})
