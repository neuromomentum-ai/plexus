import { describe, expect, it } from 'vitest'
import {
  bringsWords,
  broughtByWords,
  changedSinceTakenWords,
  changedSinceWords,
  droppedCopyWords,
  EMPTY_LIBRARY,
  filesNote,
  heldCopyWords,
  heldSkillsLines,
  heldWords,
  HIDDEN,
  holderName,
  holdsWords,
  joined,
  keptWords,
  keptCopyWords,
  LIBRARY_LEAD,
  loadedWords,
  originWord,
  problemWords,
  READ_THE_SKILL,
  savedLine,
  savedWords,
  SKILL_PAGE,
  skillOptionLines,
  storedSkillLines,
  toolDescription,
  toolLine,
  toolsWords,
  UNKNOWN_SKILL,
} from './words'

describe('the sentences said as they are', () => {
  it("says the library's lead, its empty state, a hidden row and an unknown name", () => {
    expect(LIBRARY_LEAD).toBe(
      'Instructions an agent loads when a task calls for them. A version keeps its own copy of each skill it uses, so nothing here goes live until a new version is saved and evaluated.',
    )
    expect(EMPTY_LIBRARY).toBe('There are no skills yet.')
    expect(HIDDEN).toBe('A file of this name is read in its place, so this one is not used.')
    expect(UNKNOWN_SKILL).toBe('There is no skill of that name in the library.')
  })

  it("says the headings and leads of one skill's page", () => {
    expect(SKILL_PAGE).toEqual({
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
    })
  })
})

describe('originWord', () => {
  it('says where a skill is from', () => {
    expect(originWord('database')).toBe('Written here')
    expect(originWord('files')).toBe('From files')
  })
})

describe('joined', () => {
  it('joins names as a sentence does: one, two with "and", three with commas and "and"', () => {
    expect(joined([])).toBe('')
    expect(joined(['send_message'])).toBe('send_message')
    expect(joined(['send_message', 'lookup'])).toBe('send_message and lookup')
    expect(joined(['a', 'b', 'c'])).toBe('a, b and c')
  })
})

describe('toolsWords', () => {
  it('names the tools a skill brings, or says none', () => {
    expect(toolsWords(['send_message'])).toBe('send_message')
    expect(toolsWords(['send_message', 'lookup'])).toBe('send_message and lookup')
    expect(toolsWords([])).toBe('None')
  })
})

describe('heldWords', () => {
  const held = (versions: number, flows: number, flow: string | null, older = 0) => ({ versions, flows, flow, older })

  it('says no version holds it', () => {
    expect(heldWords(held(0, 0, null))).toBe('No version yet')
  })

  it('counts the versions of one flow by its name', () => {
    expect(heldWords(held(1, 1, 'Support'))).toBe('1 version of Support')
    expect(heldWords(held(2, 1, 'Support'))).toBe('2 versions of Support')
  })

  it('counts the flows when there are several', () => {
    expect(heldWords(held(3, 2, null))).toBe('3 versions of 2 flows')
  })

  it("says how many hold another copy than the library's", () => {
    expect(heldWords(held(2, 1, 'Support', 1))).toBe('2 versions of Support, one with another copy')
    expect(heldWords(held(3, 2, null, 2))).toBe('3 versions of 2 flows, 2 with another copy')
    expect(heldWords(held(1, 1, 'Support', 1))).toBe('1 version of Support, one with another copy')
  })

  it('writes counts in the thousands with a separator', () => {
    expect(heldWords(held(12345, 1200, null, 2500))).toBe('12,345 versions of 1,200 flows, 2,500 with another copy')
  })

  it('counts one flow without a name as a flow', () => {
    expect(heldWords(held(2, 1, null))).toBe('2 versions of 1 flow')
  })
})

describe('savedWords', () => {
  it('says when and by whom a skill was saved', () => {
    expect(savedWords('2026-12-02T14:20:00+00:00', 'ada@example.com')).toBe('2 Dec 2026, 14:20 UTC, by ada@example.com')
  })

  it('says the time alone when no name was kept', () => {
    expect(savedWords('2026-12-02T14:20:00+00:00', null)).toBe('2 Dec 2026, 14:20 UTC')
    expect(savedWords('2026-12-02T14:20:00+00:00', '')).toBe('2 Dec 2026, 14:20 UTC')
  })

  it('says who alone when the time cannot be read, and nothing when neither is known', () => {
    expect(savedWords(null, 'ada@example.com')).toBe('ada@example.com')
    expect(savedWords('not a time', 'ada@example.com')).toBe('ada@example.com')
    expect(savedWords('not a time', null)).toBeNull()
    expect(savedWords(null, null)).toBeNull()
  })
})

describe('savedLine', () => {
  it("says it as a sentence on the skill's page", () => {
    expect(savedLine('2026-12-02T14:20:00+00:00', 'ada@example.com')).toBe('Saved on 2 Dec 2026, 14:20 UTC, by ada@example.com.')
    expect(savedLine('2026-12-02T14:20:00+00:00', null)).toBe('Saved on 2 Dec 2026, 14:20 UTC.')
    expect(savedLine(null, 'ada@example.com')).toBe('Saved by ada@example.com.')
    expect(savedLine(null, null)).toBeNull()
  })
})

describe('problemWords', () => {
  it('says why a skill cannot be used and that no agent is offered it', () => {
    expect(problemWords('description must be a non-empty string')).toBe(
      'This skill cannot be used: description must be a non-empty string. No agent is offered it until it is mended.',
    )
  })

  it('does not stop a problem twice', () => {
    expect(problemWords('SKILL.md cannot be read.')).toBe('This skill cannot be used: SKILL.md cannot be read. No agent is offered it until it is mended.')
  })
})

describe('filesNote', () => {
  const text = (parts: { text: string; code: boolean }[] | null) => parts?.map((part) => part.text).join('') ?? null

  it('names the configured directory, and SKILL.md, in code', () => {
    const parts = filesNote(['resources/skills'])
    expect(text(parts)).toBe(
      "A skill also arrives as a file in the application's code: a directory with a SKILL.md in it, under resources/skills. Those are read here and edited in the code.",
    )
    expect(parts!.filter((part) => part.code).map((part) => part.text)).toEqual(['SKILL.md', 'resources/skills'])
  })

  it('joins several directories as names are joined', () => {
    const parts = filesNote(['resources/skills', 'vendor/acme/skills'])
    expect(text(parts)).toBe(
      "A skill also arrives as a file in the application's code: a directory with a SKILL.md in it, under resources/skills and vendor/acme/skills. Those are read here and edited in the code.",
    )
    expect(parts!.filter((part) => part.code).map((part) => part.text)).toEqual(['SKILL.md', 'resources/skills', 'vendor/acme/skills'])
  })

  it('joins three directories with commas and "and", each in code', () => {
    const parts = filesNote(['a', 'b', 'c'])
    expect(text(parts)).toBe(
      "A skill also arrives as a file in the application's code: a directory with a SKILL.md in it, under a, b and c. Those are read here and edited in the code.",
    )
    expect(parts!.filter((part) => part.code).map((part) => part.text)).toEqual(['SKILL.md', 'a', 'b', 'c'])
  })

  it('says nothing when no directory is configured', () => {
    expect(filesNote([])).toBeNull()
  })
})

describe('toolLine', () => {
  it("says a registered tool's description", () => {
    expect(toolLine({ name: 'send_message', description: 'Sends a message.', registered: true })).toEqual({ text: 'Sends a message.', missing: false })
  })

  it('says a tool not registered here', () => {
    expect(toolLine({ name: 'gone', description: null, registered: false })).toEqual({ text: 'not registered here', missing: true })
  })

  it('says a registered tool whose description cannot be read', () => {
    expect(toolLine({ name: 'broken', description: null, registered: true })).toEqual({ text: 'Its description cannot be read here.', missing: true })
  })
})

describe('holderName', () => {
  it("names a version by its flow's name and its number", () => {
    expect(holderName({ number: 9, flow: { slug: 'support', name: 'Support' } })).toBe('Support, version 9')
  })
})

describe('holdsWords', () => {
  it('says a version holds it as the library has it', () => {
    expect(holdsWords({ same: true, state: 'draft' })).toEqual({ text: 'Holds it as the library has it.', warn: false })
    expect(holdsWords({ same: true, state: 'active' })).toEqual({ text: 'Holds it as the library has it.', warn: false })
  })

  it("says a version holds another copy than the library's, which a new version replaces, quietly: nothing live reads it", () => {
    for (const state of ['draft', 'passed', 'retired']) {
      expect(holdsWords({ same: false, state })).toEqual({
        text: "Holds another copy than the library's. A new version takes the library's when it is saved.",
        warn: false,
      })
    }
  })

  it('says the active version answers with its other copy, as a warning', () => {
    expect(holdsWords({ same: false, state: 'active' })).toEqual({
      text: "Holds another copy than the library's, and answers with it. A new version takes the library's when it is saved.",
      warn: true,
    })
  })
})

describe('bringsWords', () => {
  const text = (tools: string[]) => bringsWords(tools).map((part) => part.text).join('')

  it('says the tools a skill brings, each in the monospaced face', () => {
    expect(text(['send_message'])).toBe('Brings send_message.')
    expect(text(['send_message', 'lookup'])).toBe('Brings send_message and lookup.')
    expect(text(['a', 'b', 'c'])).toBe('Brings a, b and c.')
    expect(bringsWords(['send_message', 'lookup'])).toEqual([
      { text: 'Brings ', code: false },
      { text: 'send_message', code: true },
      { text: ' and ', code: false },
      { text: 'lookup', code: true },
      { text: '.', code: false },
    ])
  })

  it('says when it brings none', () => {
    expect(bringsWords([])).toEqual([{ text: 'Brings no tool.', code: false }])
  })
})

describe("the agent's form, of a held copy", () => {
  it('says a copy that has changed in the library since, by the number of the version that took it', () => {
    expect(changedSinceWords(8)).toBe('It has changed in the library since version 8 took it. Saving takes it as it is now.')
    expect(READ_THE_SKILL).toBe('Read the skill')
  })

  it('says a copy the library lacks is kept while a node names it, and dropped by a save that leaves it unticked', () => {
    expect(keptCopyWords(8)).toBe('Version 8 holds its copy, and a save keeps it.')
    expect(droppedCopyWords(8)).toBe('Version 8 holds its copy; a save that leaves it unticked drops it.')
  })
})

describe('skillOptionLines', () => {
  const library = { description: 'Drafts a message.', tools: ['send_message'] }
  const said = (lines: ReturnType<typeof skillOptionLines>) => lines.map((line) => ({ text: line.parts.map((part) => part.text).join(''), warn: line.warn, link: line.link }))

  it('says what a ticked skill of the library brings', () => {
    expect(said(skillOptionLines({ ticked: true, library, held: { tools: ['send_message'], library: 'same' }, number: 8 }))).toEqual([
      { text: 'Brings send_message.', warn: false, link: false },
    ])
    expect(said(skillOptionLines({ ticked: true, library: { description: 'Says it.', tools: [] }, held: null, number: 8 }))).toEqual([
      { text: 'Brings no tool.', warn: false, link: false },
    ])
  })

  it("says what the library's skill brings, not the held copy, and then that it has changed in the library, with the way to read it", () => {
    expect(said(skillOptionLines({ ticked: true, library, held: { tools: [], library: 'changed' }, number: 8 }))).toEqual([
      { text: 'Brings send_message.', warn: false, link: false },
      { text: 'It has changed in the library since version 8 took it. Saving takes it as it is now.', warn: true, link: true },
    ])
  })

  it('cuts only the description of an unticked skill, which may run long; what a skill brings and how its copy stands are said whole', () => {
    const clamps = (option: Parameters<typeof skillOptionLines>[0]) => skillOptionLines(option).map((line) => line.clamp)

    expect(clamps({ ticked: false, library, held: null, number: 8 })).toEqual([true])
    expect(clamps({ ticked: true, library, held: { tools: [], library: 'changed' }, number: 8 })).toEqual([false, false])
    expect(clamps({ ticked: false, library: null, held: { tools: [], library: 'missing' }, number: 8 })).toEqual([false])
  })

  it('says the description of an unticked skill of the library, whatever the version holds of it', () => {
    expect(said(skillOptionLines({ ticked: false, library, held: null, number: 8 }))).toEqual([{ text: 'Drafts a message.', warn: false, link: false }])
    expect(said(skillOptionLines({ ticked: false, library, held: { tools: [], library: 'changed' }, number: 8 }))).toEqual([
      { text: 'Drafts a message.', warn: false, link: false },
    ])
    expect(skillOptionLines({ ticked: false, library: { description: '', tools: [] }, held: null, number: 8 })).toEqual([])
  })

  it('says of a copy the library lacks what the copy brings, and that a save keeps it while ticked and drops it unticked, in one line', () => {
    expect(said(skillOptionLines({ ticked: true, library: null, held: { tools: [], library: 'missing' }, number: 8 }))).toEqual([
      { text: 'Brings no tool. Version 8 holds its copy, and a save keeps it.', warn: false, link: false },
    ])
    expect(said(skillOptionLines({ ticked: false, library: null, held: { tools: [], library: 'missing' }, number: 8 }))).toEqual([
      { text: 'Brings no tool. Version 8 holds its copy; a save that leaves it unticked drops it.', warn: false, link: false },
    ])
    expect(skillOptionLines({ ticked: true, library: null, held: { tools: ['lookup'], library: 'missing' }, number: 2 })[0]!.parts).toEqual([
      { text: 'Brings ', code: false },
      { text: 'lookup', code: true },
      { text: '. Version 2 holds its copy, and a save keeps it.', code: false },
    ])
  })

  it('says of a copy whose skill the library cannot use what it says of one the library lacks: the registry offers neither', () => {
    for (const ticked of [true, false]) {
      expect(skillOptionLines({ ticked, library: null, held: { tools: ['lookup'], library: 'unusable' }, number: 8 })).toEqual(
        skillOptionLines({ ticked, library: null, held: { tools: ['lookup'], library: 'missing' }, number: 8 }),
      )
    }
    expect(said(skillOptionLines({ ticked: true, library: null, held: { tools: [], library: 'unusable' }, number: 8 }))).toEqual([
      { text: 'Brings no tool. Version 8 holds its copy, and a save keeps it.', warn: false, link: false },
    ])
  })

  it('ends the line of a ticked skill given at once with that, after what it brings', () => {
    expect(said(skillOptionLines({ ticked: true, library, held: { tools: ['send_message'], library: 'same' }, number: 8, givenAtOnce: true }))).toEqual([
      { text: 'Brings send_message. Given at once.', warn: false, link: false },
    ])
    expect(said(skillOptionLines({ ticked: true, library: { description: 'Says it.', tools: [] }, held: null, number: 8, givenAtOnce: true }))).toEqual([
      { text: 'Brings no tool. Given at once.', warn: false, link: false },
    ])
    expect(said(skillOptionLines({ ticked: true, library, held: { tools: [], library: 'changed' }, number: 8, givenAtOnce: true }))).toEqual([
      { text: 'Brings send_message. Given at once.', warn: false, link: false },
      { text: 'It has changed in the library since version 8 took it. Saving takes it as it is now.', warn: true, link: true },
    ])
    expect(said(skillOptionLines({ ticked: true, library: null, held: { tools: [], library: 'missing' }, number: 8, givenAtOnce: true }))).toEqual([
      { text: 'Brings no tool. Version 8 holds its copy, and a save keeps it. Given at once.', warn: false, link: false },
    ])
  })

  it('says nothing of being given at once under a skill that is not ticked, nor when it is not given at once', () => {
    expect(said(skillOptionLines({ ticked: false, library, held: null, number: 8, givenAtOnce: true }))).toEqual([{ text: 'Drafts a message.', warn: false, link: false }])
    expect(skillOptionLines({ ticked: true, library, held: null, number: 8, givenAtOnce: false })).toEqual(skillOptionLines({ ticked: true, library, held: null, number: 8 }))
  })

  it('says nothing of a name neither the library nor the version has', () => {
    expect(skillOptionLines({ ticked: true, library: null, held: null, number: 8 })).toEqual([])
  })

  it('says of an unticked copy the library lacks only that the version holds it while another node of the graph names it: a save keeps it then', () => {
    expect(said(skillOptionLines({ ticked: false, library: null, held: { tools: ['lookup'], library: 'missing' }, number: 8, namedElsewhere: true }))).toEqual([
      { text: 'Brings lookup. Version 8 holds its copy.', warn: false, link: false },
    ])
    expect(said(skillOptionLines({ ticked: false, library: null, held: { tools: [], library: 'missing' }, number: 8, namedElsewhere: false }))).toEqual([
      { text: 'Brings no tool. Version 8 holds its copy; a save that leaves it unticked drops it.', warn: false, link: false },
    ])
    // Ticked, a save keeps it whoever else names it.
    expect(said(skillOptionLines({ ticked: true, library: null, held: { tools: [], library: 'missing' }, number: 8, namedElsewhere: true }))).toEqual([
      { text: 'Brings no tool. Version 8 holds its copy, and a save keeps it.', warn: false, link: false },
    ])
  })
})

describe("the agent's settings as stored, read by one who may not edit", () => {
  const held = [
    { name: 'draft-message', tools: ['send_message'], library: 'changed' as const },
    { name: 'old-pricing', tools: [], library: 'missing' as const },
    { name: 'same', tools: ['a', 'b'], library: 'same' as const },
    { name: 'broken', tools: ['lookup'], library: 'unusable' as const },
  ]
  const said = (names: unknown, number = 8) =>
    storedSkillLines(names, held, number).map((skill) => ({
      name: skill.name,
      aside: skill.aside,
      lines: skill.lines.map((line) => ({ text: line.parts.map((part) => part.text).join(''), warn: line.warn, link: line.link })),
    }))

  it('says the sentences of each', () => {
    expect(changedSinceTakenWords(8)).toBe('It has changed in the library since version 8 took it.')
    expect(heldCopyWords(8)).toBe('Version 8 holds its copy.')
  })

  it("says under each skill the node names what the version's copy brings, from what the version holds alone", () => {
    expect(said(['same'])).toEqual([{ name: 'same', aside: null, lines: [{ text: 'Brings a and b.', warn: false, link: false }] }])
  })

  it('says of a copy that has changed in the library since, in the warning ink, with the way to read the skill', () => {
    expect(said(['draft-message'])).toEqual([
      {
        name: 'draft-message',
        aside: null,
        lines: [
          { text: 'Brings send_message.', warn: false, link: false },
          { text: 'It has changed in the library since version 8 took it.', warn: true, link: true },
        ],
      },
    ])
  })

  it('names a copy the library lacks so, and says the version holds it', () => {
    expect(said(['old-pricing'], 2)).toEqual([
      { name: 'old-pricing', aside: '(not in the library)', lines: [{ text: 'Brings no tool. Version 2 holds its copy.', warn: false, link: false }] },
    ])
  })

  it('names a copy whose skill the library cannot use so, and says the version holds it', () => {
    expect(said(['broken'], 2)).toEqual([
      { name: 'broken', aside: '(cannot be used from the library)', lines: [{ text: 'Brings lookup. Version 2 holds its copy.', warn: false, link: false }] },
    ])
  })

  it('says nothing of a name the version does not hold, of an item that is no name, or of a value that is no list; each name once, in the order named', () => {
    expect(said(['gone', 'old-pricing', 3, 'draft-message', 'old-pricing']).map((skill) => skill.name)).toEqual(['old-pricing', 'draft-message'])
    expect(said('draft-message')).toEqual([])
    expect(said(undefined)).toEqual([])
    expect(storedSkillLines(['draft-message'], undefined, 8)).toEqual([])
  })
})

describe('Components, of a tool', () => {
  it('says the usable skills that bring it', () => {
    expect(broughtByWords(['draft-message'])).toBe('Brought by draft-message.')
    expect(broughtByWords(['draft-message', 'services-in-detail'])).toBe('Brought by draft-message and services-in-detail.')
    expect(broughtByWords([])).toBeNull()
  })

  it('says its description, or that it cannot be read here', () => {
    expect(toolDescription('Sends a message.')).toEqual({ text: 'Sends a message.', missing: false })
    expect(toolDescription(null)).toEqual({ text: 'Its description cannot be read here.', missing: true })
  })
})

describe('loadedWords', () => {
  it('says the skills a step loaded', () => {
    expect(loadedWords(['draft-message'])).toBe('Loaded the skill draft-message.')
    expect(loadedWords(['draft-message', 'old-pricing'])).toBe('Loaded the skills draft-message and old-pricing.')
    expect(loadedWords(['a', 'b', 'c'])).toBe('Loaded the skills a, b and c.')
  })

  it('says nothing of a step that loaded none', () => {
    expect(loadedWords([])).toBeNull()
  })
})

describe('keptWords', () => {
  it('says the skills a step had from earlier turns', () => {
    expect(keptWords(['draft-message'])).toBe('Had the skill draft-message from an earlier turn.')
    expect(keptWords(['draft-message', 'old-pricing'])).toBe('Had the skills draft-message and old-pricing from an earlier turn.')
    expect(keptWords(['a', 'b', 'c'])).toBe('Had the skills a, b and c from an earlier turn.')
  })

  it('says nothing of a step that had none', () => {
    expect(keptWords([])).toBeNull()
  })

  it('says nothing of a step an older answer gave no list for', () => {
    expect(keptWords(null)).toBeNull()
    expect(keptWords(undefined)).toBeNull()
  })
})

describe('heldSkillsLines', () => {
  const held = (name: string, library: 'same' | 'changed' | 'unusable' | 'missing') => ({ name, tools: [], library })

  it('says those the library lists and cannot use after those that have changed and before those it no longer has, as a warning', () => {
    expect(heldSkillsLines([held('draft-message', 'unusable')])).toEqual([
      { text: 'Holds 1 skill: draft-message.', warn: false },
      { text: 'draft-message cannot be used from the library now.', warn: true },
    ])
    expect(heldSkillsLines([held('a', 'missing'), held('b', 'unusable'), held('c', 'changed'), held('d', 'unusable')])).toEqual([
      { text: 'Holds 4 skills: a, b, c and d.', warn: false },
      { text: 'c has changed in the library since.', warn: true },
      { text: 'b and d cannot be used from the library now.', warn: true },
      { text: 'a is no longer in the library.', warn: true },
    ])
  })

  it('says the skills a version holds, then those that have changed in the library since, then those it no longer has, the last two as warnings', () => {
    expect(heldSkillsLines([held('draft-message', 'changed')])).toEqual([
      { text: 'Holds 1 skill: draft-message.', warn: false },
      { text: 'draft-message has changed in the library since.', warn: true },
    ])
    expect(heldSkillsLines([held('draft-message', 'same'), held('old-pricing', 'missing')])).toEqual([
      { text: 'Holds 2 skills: draft-message and old-pricing.', warn: false },
      { text: 'old-pricing is no longer in the library.', warn: true },
    ])
  })

  it('joins several of a kind as names are joined', () => {
    expect(heldSkillsLines([held('a', 'changed'), held('b', 'missing'), held('c', 'changed'), held('d', 'missing'), held('e', 'missing')])).toEqual([
      { text: 'Holds 5 skills: a, b, c, d and e.', warn: false },
      { text: 'a and c have changed in the library since.', warn: true },
      { text: 'b, d and e are no longer in the library.', warn: true },
    ])
  })

  it('says only what it holds when every copy is the library\'s', () => {
    expect(heldSkillsLines([held('a', 'same')])).toEqual([{ text: 'Holds 1 skill: a.', warn: false }])
  })

  it('says nothing of a version that holds none, or of an answer without the key', () => {
    expect(heldSkillsLines([])).toEqual([])
    expect(heldSkillsLines(undefined)).toEqual([])
  })

  it('counts in thousands as the dashboard counts', () => {
    const many = Array.from({ length: 1200 }, (_, i) => held(`s${i}`, 'same'))

    expect(heldSkillsLines(many)[0]!.text.startsWith('Holds 1,200 skills: s0, s1')).toBe(true)
  })
})
