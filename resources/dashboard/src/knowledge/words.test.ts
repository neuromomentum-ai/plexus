import { describe, expect, it } from 'vitest'
import { FROM_LIBRARY, GONE_FROM_LIBRARY, holdsWords, knowledgeOptionLines, READ_THE_BASE, storedKnowledgeLines } from './words'

describe('READ_THE_BASE', () => {
  it('is the words of the link', () => {
    expect(READ_THE_BASE).toBe('Read the base')
  })
})

describe('storedKnowledgeLines', () => {
  const copy = (name: string, library: 'same' | 'behind' | 'gone' | null, documents = 3, bytes = 12288) => ({ name, documents, bytes, library })
  const said = (rows: ReturnType<typeof storedKnowledgeLines>) =>
    rows.map((row) => ({ name: row.name, aside: row.aside, lines: row.lines.map((line) => ({ text: line.parts.map((part) => part.text).join(''), warn: line.warn, link: line.link })) }))

  it('says what a copy of the library holds, as the library has it', () => {
    expect(said(storedKnowledgeLines(['faq'], [copy('faq', 'same')], 2))).toEqual([{ name: 'faq', aside: null, lines: [{ text: '3 documents, 12 KiB.', warn: false, link: false }] }])
  })

  it('says, in the warning ink with the way to the base, that the library has moved on, and not the press the reader cannot make', () => {
    expect(said(storedKnowledgeLines(['faq'], [copy('faq', 'behind')], 2))).toEqual([
      {
        name: 'faq',
        aside: null,
        lines: [
          { text: '3 documents, 12 KiB.', warn: false, link: false },
          { text: 'Its documents have changed in the library since this copy was taken.', warn: true, link: true },
        ],
      },
    ])
  })

  it('names a copy the library no longer has, and says the version holds it', () => {
    expect(said(storedKnowledgeLines(['faq'], [copy('faq', 'gone', 1, 2048)], 4))).toEqual([
      { name: 'faq', aside: '(no longer in the library)', lines: [{ text: 'Version 4 holds it: 1 document, 2 KiB.', warn: false, link: false }] },
    ])
  })

  it("says nothing of a base that is not the library's, of a name the version does not hold, or of what is neither a list nor a map", () => {
    expect(storedKnowledgeLines(['faq'], [copy('faq', null)], 2)).toEqual([])
    expect(storedKnowledgeLines(['other'], [copy('faq', 'same')], 2)).toEqual([])
    expect(storedKnowledgeLines('faq', [copy('faq', 'same')], 2)).toEqual([])
    expect(storedKnowledgeLines(null, [copy('faq', 'same')], 2)).toEqual([])
    expect(storedKnowledgeLines(['faq'], null, 2)).toEqual([])
    expect(storedKnowledgeLines(['faq'], undefined, 2)).toEqual([])
  })

  it('reads the names of a `knowledge` stored as a list or as a map as the server and the form do, and of nothing else', () => {
    const held = [copy('a', 'same'), copy('prices', 'behind')]
    const names = (stored: unknown) => storedKnowledgeLines(stored, held, 2).map((row) => row.name)

    expect(names(['prices'])).toEqual(['prices'])
    expect(names({ a: 'prices' })).toEqual(['prices'])
    expect(names({ x: 'a', y: 'prices', z: 3 })).toEqual(['a', 'prices'])
    expect(names('prices')).toEqual([])
    expect(names(null)).toEqual([])
    expect(names(7)).toEqual([])
  })

  it('goes by the order the node lists, once for a name listed twice, and passes over an item that is no name', () => {
    expect(storedKnowledgeLines(['b', 3, 'a', 'b', null], [copy('a', 'same'), copy('b', 'same')], 2).map((row) => row.name)).toEqual(['b', 'a'])
  })
})

describe('the sentences said as they are', () => {
  it('says what stands after the name of a base of the library, and of one it no longer holds', () => {
    expect(FROM_LIBRARY).toBe('(from the library)')
    expect(GONE_FROM_LIBRARY).toBe('(no longer in the library)')
  })
})

describe('holdsWords', () => {
  it('says the documents and their size, one or several', () => {
    expect(holdsWords(3, 12288)).toBe('3 documents, 12 KiB')
    expect(holdsWords(1, 2048)).toBe('1 document, 2 KiB')
    expect(holdsWords(2, 10)).toBe('2 documents, 1 KiB')
  })
})

describe('knowledgeOptionLines', () => {
  const said = (lines: ReturnType<typeof knowledgeOptionLines>) => lines.map((line) => ({ text: line.parts.map((part) => part.text).join(''), warn: line.warn, link: line.link }))
  const held = (library: 'same' | 'behind' | 'gone' | null, documents = 3, bytes = 12288) => ({ name: 'faq', documents, bytes, library })
  const offered = (documents = 1, bytes = 2048) => ({ name: 'faq', description: null, documents, bytes })
  const LEFT_OUT = 'A save that leaves it unticked leaves it out of the version.'
  const LEFT_OUT_GONE = 'A save that leaves it unticked leaves it out of the version, and the library has none to take again.'

  it('says what a base of the library the version holds comes to', () => {
    expect(said(knowledgeOptionLines({ held: held('same'), offered: offered(), number: 2, ticked: true, namedElsewhere: false }))).toEqual([{ text: '3 documents, 12 KiB.', warn: false, link: false }])
  })

  it('says besides, in the warning ink, that the library has moved on, of a copy taken at any version', () => {
    expect(said(knowledgeOptionLines({ held: held('behind'), offered: offered(), number: 2, ticked: true, namedElsewhere: false }))).toEqual([
      { text: '3 documents, 12 KiB.', warn: false, link: false },
      {
        text: 'Its documents have changed in the library since this copy was taken. "Draft with the current documents" makes a draft with them.',
        warn: true,
        link: true,
      },
    ])
  })

  it('leads to the base from that warning alone, whatever else is said', () => {
    const linked: string[] = []

    for (const library of ['same', 'behind', 'gone', null] as const) {
      for (const [ticked, namedElsewhere] of [[true, false], [false, false], [false, true]] as const) {
        for (const offer of [offered(), null]) {
          for (const line of knowledgeOptionLines({ held: held(library), offered: offer, number: 2, ticked, namedElsewhere })) {
            if (line.link) {
              linked.push(`${library}: ${line.parts.map((part) => part.text).join('')}`)
            }
          }
        }
      }
    }

    expect(new Set(linked)).toEqual(new Set(['behind: Its documents have changed in the library since this copy was taken. "Draft with the current documents" makes a draft with them.']))
  })

  it("says a base the version holds that is not the library's, or that the library no longer has, is the version's", () => {
    expect(said(knowledgeOptionLines({ held: held(null, 2, 1024), offered: null, number: 2, ticked: true, namedElsewhere: false }))).toEqual([
      { text: 'Version 2 holds it: 2 documents, 1 KiB.', warn: false, link: false },
    ])
    expect(said(knowledgeOptionLines({ held: held('gone', 1, 100), offered: null, number: 5, ticked: true, namedElsewhere: false }))).toEqual([
      { text: 'Version 5 holds it: 1 document, 1 KiB.', warn: false, link: false },
    ])
  })

  it('says the same of a base the version holds under a name the library holds too, and never that a save leaves it out', () => {
    expect(said(knowledgeOptionLines({ held: held(null, 2, 1024), offered: offered(), number: 2, ticked: false, namedElsewhere: false }))).toEqual([
      { text: 'Version 2 holds it: 2 documents, 1 KiB.', warn: false, link: false },
    ])
  })

  it.each([
    [true, false, 'Saving takes a copy of it.'],
    [true, true, 'Saving takes a copy of it.'],
    [false, true, 'Saving takes a copy of it.'],
    [false, false, 'Ticked, a save takes a copy of it.'],
  ])('says of a base of the library not held, ticked %s and named by another node %s, what a save does: %s', (ticked, namedElsewhere, sentence) => {
    expect(said(knowledgeOptionLines({ held: null, offered: offered(), number: 2, ticked, namedElsewhere }))).toEqual([{ text: `1 document, 2 KiB. ${sentence}`, warn: false, link: false }])
  })

  it('says nothing of a name neither holds', () => {
    expect(knowledgeOptionLines({ held: null, offered: null, number: 2, ticked: true, namedElsewhere: false })).toEqual([])
  })

  it('draws no part in the monospaced face and cuts no line', () => {
    const lines = knowledgeOptionLines({ held: held('behind'), offered: offered(), number: 2, ticked: false, namedElsewhere: false })

    expect(lines.every((line) => !line.clamp && line.parts.every((part) => !part.code))).toBe(true)
  })

  describe('a copy of the library that a save would leave out', () => {
    it.each(['same', 'behind'] as const)('says, in the muted ink, that a save leaves out a %s copy unticked and named by no other node', (library) => {
      const lines = said(knowledgeOptionLines({ held: held(library), offered: offered(), number: 2, ticked: false, namedElsewhere: false }))

      expect(lines[lines.length - 1]).toEqual({ text: LEFT_OUT, warn: false, link: false })
    })

    it('says, when the library no longer has it, that it has none to take again', () => {
      const lines = said(knowledgeOptionLines({ held: held('gone'), offered: null, number: 2, ticked: false, namedElsewhere: false }))

      expect(lines).toEqual([
        { text: 'Version 2 holds it: 3 documents, 12 KiB.', warn: false, link: false },
        { text: LEFT_OUT_GONE, warn: false, link: false },
      ])
    })

    it.each(['same', 'behind', 'gone'] as const)('says nothing of it when it is ticked, or when another node names it: a %s copy', (library) => {
      for (const [ticked, namedElsewhere] of [[true, false], [true, true], [false, true]] as const) {
        const texts = said(knowledgeOptionLines({ held: held(library), offered: null, number: 2, ticked, namedElsewhere })).map((line) => line.text)

        expect(texts.some((text) => text.includes('leaves it out'))).toBe(false)
      }
    })

    it("never says it of a base that is not the library's, whatever is ticked", () => {
      for (const [ticked, namedElsewhere] of [[true, false], [false, false], [false, true]] as const) {
        const texts = said(knowledgeOptionLines({ held: held(null), offered: null, number: 2, ticked, namedElsewhere })).map((line) => line.text)

        expect(texts.some((text) => text.includes('leaves it out'))).toBe(false)
      }
    })
  })
})
