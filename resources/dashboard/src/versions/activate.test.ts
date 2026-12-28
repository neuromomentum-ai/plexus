import { afterEach, describe, expect, it, vi } from 'vitest'
import { wordsOf } from '../lineParts'
import { activatedWords, activateGone, activateQuestion, activateReason, documentsParagraph, overruleLines, triggerOffLine, triggerOnLine, timesMisfitLines, misfitParts, triggerOnParagraph, refusalLines, unopenedWords, useActivate, VERSIONS_UNREAD } from './activate'
import type { ActivatedVersion, Callers, GraphNode, Overrule, PassedBy } from '../types'
import { NO_ANSWERS, TRIGGER_QUEUE, TRIGGER_WAS_ON } from '../testing'

describe('overruleLines', () => {
  const ada: Overrule = { case_id: 'declining-2', run_index: 3, by: 'ada@example.com', at: '2026-12-01T14:02:00+00:00', note: 'The reply is the fixed text.' }
  // The pass a version's mark rests on, as the API's `passed_by` gives it: only ever an evaluation that passed.
  const of = (overrules: Overrule[], over: { overruled?: number; imported?: boolean; stands_without_overrules?: boolean | null } = {}): PassedBy => ({
    id: 9,
    overruled: overrules.length,
    imported: false,
    overrules,
    stands_without_overrules: false,
    ...over,
  })

  it('is null without a pass, or with one that has no overrule', () => {
    expect(overruleLines(null)).toBeNull()
    expect(overruleLines(of([]))).toBeNull()
  })

  it('names the one play overruled: who and on which day in UTC, and apart from that line why', () => {
    expect(overruleLines(of([ada]))).toEqual({
      heading: 'Its evaluation passed with 1 play overruled:',
      plays: [{ line: 'declining-2, play 3: ada@example.com, 1 Dec 2026', note: 'The reply is the fixed text.' }],
      more: null,
      stands: 'Without it, it would not have passed.',
    })
  })

  it('names two plays overruled by two people, in the order given', () => {
    const bo: Overrule = { case_id: 'declining-7', run_index: 1, by: 'bo@example.com', at: '2026-12-02T23:59:00Z', note: 'Right.' }

    expect(overruleLines(of([ada, bo]))).toEqual({
      heading: 'Its evaluation passed with 2 plays overruled:',
      plays: [
        { line: 'declining-2, play 3: ada@example.com, 1 Dec 2026', note: 'The reply is the fixed text.' },
        { line: 'declining-7, play 1: bo@example.com, 2 Dec 2026', note: 'Right.' },
      ],
      more: null,
      stands: 'Without them it would not have passed.',
    })
  })

  it('says someone not named where the name is null or empty', () => {
    expect(overruleLines(of([{ ...ada, by: null }]))?.plays[0]?.line).toBe('declining-2, play 3: someone not named, 1 Dec 2026')
    expect(overruleLines(of([{ ...ada, by: '' }]))?.plays[0]?.line).toBe('declining-2, play 3: someone not named, 1 Dec 2026')
  })

  it('says an overrule of an evaluation played elsewhere was made elsewhere, after the day', () => {
    expect(overruleLines(of([ada], { imported: true }))?.plays).toEqual([
      { line: 'declining-2, play 3: ada@example.com, 1 Dec 2026, made elsewhere', note: 'The reply is the fixed text.' },
    ])
  })

  it('keeps a note as written, its line breaks and markup, with no quotation marks around it', () => {
    expect(overruleLines(of([{ ...ada, note: 'One.\n<b>Two.</b>' }]))?.plays[0]?.note).toBe('One.\n<b>Two.</b>')
    // A note that begins with a quotation mark is not quoted again.
    expect(overruleLines(of([{ ...ada, note: '"Didžiausia rizika" is how the case names it.' }]))?.plays).toEqual([
      { line: 'declining-2, play 3: ada@example.com, 1 Dec 2026', note: '"Didžiausia rizika" is how the case names it.' },
    ])
  })

  it('gives the line alone where there is no note, and leaves the day out where there is none to read', () => {
    expect(overruleLines(of([{ ...ada, note: null }]))?.plays).toEqual([{ line: 'declining-2, play 3: ada@example.com, 1 Dec 2026', note: null }])
    expect(overruleLines(of([{ ...ada, note: '' }]))?.plays).toEqual([{ line: 'declining-2, play 3: ada@example.com, 1 Dec 2026', note: null }])
    expect(overruleLines(of([{ ...ada, at: null }]))?.plays).toEqual([{ line: 'declining-2, play 3: ada@example.com', note: 'The reply is the fixed text.' }])
  })

  it('says how many more there are than the lines given, apart from the lines', () => {
    expect(overruleLines(of([ada], { overruled: 13 }))).toEqual({
      heading: 'Its evaluation passed with 13 plays overruled:',
      plays: [{ line: 'declining-2, play 3: ada@example.com, 1 Dec 2026', note: 'The reply is the fixed text.' }],
      more: 'and 12 more.',
      stands: 'Without them it would not have passed.',
    })
    expect(overruleLines(of([ada], { overruled: 1013 }))?.more).toBe('and 1,012 more.')
  })

  it('says whether the pass would have held without its overrules, as the API weighs it', () => {
    expect(overruleLines(of([ada], { stands_without_overrules: true }))?.stands).toBe('It would have passed without it.')
    expect(overruleLines(of([ada], { stands_without_overrules: false }))?.stands).toBe('Without it, it would not have passed.')
    expect(overruleLines(of([ada], { stands_without_overrules: null }))?.stands).toBe(
      "Whether it would have passed without it cannot be told: the flow's cases have changed since.",
    )
    // Of all of them, the 50 listed and those counted apart alike.
    expect(overruleLines(of([ada], { overruled: 13, stands_without_overrules: true }))?.stands).toBe('It would have passed without them.')
  })
})

describe('activateReason', () => {
  it('is null when the version may be activated as it stands', () => {
    expect(activateReason({ why_not_activatable: null }, false)).toBeNull()
  })

  it('says the version\'s own sentence when it cannot be activated', () => {
    expect(activateReason({ why_not_activatable: 'It has no passing evaluation.' }, false)).toBe('It has no passing evaluation.')
  })

  it('asks for the edits to be saved or discarded, whatever the version says', () => {
    expect(activateReason({ why_not_activatable: null }, true)).toBe('Save or discard your edits to activate.')
    expect(activateReason({ why_not_activatable: 'Other.' }, true)).toBe('Save or discard your edits to activate.')
  })
})

describe('activateQuestion', () => {
  it('says which version is retired and which answers in its place', () => {
    expect(activateQuestion('Support', 5, 3)).toBe('Version 3 answers now: version 5 of Support will answer in its place, and version 3 is retired.')
  })

  it('says the version will be the first when none answers', () => {
    expect(activateQuestion('Support', 1, null)).toBe('No version of Support answers yet: version 1 will be the first.')
  })

  it('carries a name that is a property of Object as it is', () => {
    expect(activateQuestion('__proto__', 2, null)).toBe('No version of __proto__ answers yet: version 2 will be the first.')
    expect(activateQuestion('constructor', 2, 1)).toContain('version 2 of constructor will')
  })
})

describe('activatedWords', () => {
  it('says the version is active, then each note', () => {
    expect(activatedWords(4, [])).toBe('Version 4 is active.')
    expect(activatedWords(4, ['One.'])).toBe('Version 4 is active. One.')
    expect(activatedWords(4, ['One.', 'Two.'])).toBe('Version 4 is active. One. Two.')
  })
})

describe('refusalLines', () => {
  it('says the message, then each note, then each problem', () => {
    expect(refusalLines(409, { message: 'Refused.', notes: ['n1', 'n2'], problems: ['p1'] })).toEqual(['Refused.', 'n1', 'n2', 'p1'])
    expect(refusalLines(409, { message: 'Refused.', notes: [] })).toEqual(['Refused.'])
  })

  it('says a problem of the graph in the page\'s words: "connection" where the engine says "edge"', () => {
    expect(refusalLines(409, { message: 'Refused.', notes: [], problems: ['reply: no edge reaches this node from the trigger'] })).toEqual([
      'Refused.',
      'reply: no connection reaches this node from the trigger',
    ])
  })

  it('ignores what is not a sentence, and is never silent', () => {
    expect(refusalLines(404, null)).toEqual(['The version could not be activated.'])
    expect(refusalLines(409, { message: 5, notes: 'x', problems: [1, 'p'] })).toEqual(['The version could not be activated.', 'p'])
  })

  // Fails without: a lost answer read as a version that may be active, alone and without the words of a server's fault.
  it.each(NO_ANSWERS)('says that the version may have been activated where no answer came (%i, %j)', (status, body) => {
    expect(refusalLines(status, body)).toEqual(["No answer came: the version may have been activated. Look at the flow's versions before activating it again."])
  })

  it('says an ended session in its own words', () => {
    expect(refusalLines(419, { message: 'CSRF token mismatch.' })).toEqual(['Your session has ended: reload the page to activate.'])
    expect(refusalLines(401, null)).toEqual(['Your session has ended: reload the page to activate.'])
  })
})

describe('unopenedWords', () => {
  const draft = { number: 2, state: 'draft' }

  it('says nothing of a version that may be activated: the question opens', () => {
    expect(unopenedWords(draft, true, null)).toBe('')
  })

  it('says a version became the active one meanwhile', () => {
    expect(unopenedWords({ number: 2, state: 'active' }, true, null)).toBe('Version 2 is already active.')
  })

  it('says the reason the version read again gives', () => {
    expect(unopenedWords(draft, true, 'A version that calls a model needs a passed evaluation.')).toBe('A version that calls a model needs a passed evaluation.')
  })

  it('says the permission was taken away, before anything of the version', () => {
    expect(unopenedWords(draft, false, null)).toBe('You may no longer activate a version.')
    expect(unopenedWords({ number: 2, state: 'active' }, false, 'Other.')).toBe('You may no longer activate a version.')
  })

  it('says of the active version that it is, whatever reason stands with it', () => {
    expect(unopenedWords({ number: 7, state: 'active' }, true, 'Save or discard your edits to activate.')).toBe('Version 7 is already active.')
  })

  it('says nothing when the version could not be read: the page says that itself', () => {
    expect(unopenedWords(null, true, null)).toBe('')
  })
})

describe('activateGone', () => {
  it('is false while the button stands: a version not active, for one who may activate', () => {
    expect(activateGone({ state: 'draft' }, true)).toBe(false)
    expect(activateGone({ state: 'retired' }, true)).toBe(false)
  })

  it('is true once the version is the active one, the permission is gone, or the version is', () => {
    expect(activateGone({ state: 'active' }, true)).toBe(true)
    expect(activateGone({ state: 'draft' }, false)).toBe(true)
    expect(activateGone(null, true)).toBe(true)
  })
})

describe('VERSIONS_UNREAD', () => {
  it('is the sentence the card says when the list could not be read again', () => {
    // Fails without: VERSIONS_UNREAD in versions/activate.ts.
    expect(VERSIONS_UNREAD).toBe('The versions could not be read again: try once more, or reload the page.')
  })
})

describe('documentsParagraph', () => {
  it('says the documents are behind, then what the version would answer with, as one paragraph', () => {
    expect(documentsParagraph({ number: 4, documents: { behind: ['documents'], unreadable: [] } })).toBe(
      'The documents of "documents" have changed at their source since this version was made. Version 4 would answer with the documents it was made with.',
    )
    expect(documentsParagraph({ number: 3, documents: { behind: ['a', 'b'], unreadable: ['c'] } })).toBe(
      'The documents of "a" and "b" have changed at their sources since this version was made. Version 3 would answer with the documents it was made with.',
    )
  })

  it('says the library\'s sentence when a base of the library is behind, then what the version would answer with once', () => {
    expect(documentsParagraph({ number: 3, documents: { behind: [], unreadable: [], library: { behind: ['harbour-office'], gone: [] } } })).toBe(
      'The documents of "harbour-office" have changed in the library since this version was made. Version 3 would answer with the documents it was made with.',
    )
    expect(documentsParagraph({ number: 3, documents: { behind: ['site'], unreadable: [], library: { behind: ['harbour-office'], gone: [] } } })).toBe(
      'The documents of "site" have changed at their source since this version was made. The documents of "harbour-office" have changed in the library since this version was made. Version 3 would answer with the documents it was made with.',
    )
  })

  it('is null when only a base the library lacks, or nothing, is behind', () => {
    expect(documentsParagraph({ number: 3, documents: { behind: [], unreadable: [], library: { behind: [], gone: ['x'] } } })).toBeNull()
  })

  it('is null when nothing is behind, whatever cannot be read', () => {
    expect(documentsParagraph({ number: 4, documents: { behind: [], unreadable: [] } })).toBeNull()
    expect(documentsParagraph({ number: 4, documents: { behind: [], unreadable: ['c'] } })).toBeNull()
    expect(documentsParagraph({ number: 4 })).toBeNull()
  })
})

describe('triggerOnParagraph', () => {
  // Fails without: the sentence the dialog says of a trigger that comes on at once, as the owner saw it.
  it('says the trigger was turned on before, when the version would have it on at once', () => {
    expect([triggerOnParagraph({ trigger_on: true }), triggerOnParagraph({ trigger_on: true, trigger_queue: null })]).toEqual([TRIGGER_WAS_ON, TRIGGER_WAS_ON])
  })

  // Fails without: the look at `trigger_queue`; runs would be promised where the host's queue starts none.
  it('says why no run starts in the place of the promise, when the version carries the sentence of the queue', () => {

    expect(triggerOnParagraph({ trigger_on: true, trigger_queue: TRIGGER_QUEUE })).toBe(`This version's trigger was turned on before. ${TRIGGER_QUEUE}`)
    expect(triggerOnParagraph({ trigger_on: false, trigger_queue: TRIGGER_QUEUE })).toBeNull()
  })

  // Fails without: null for false and for a server that does not send it; the dialog would warn of a trigger that is not on.
  it('is null when the trigger would not be on, or the server does not say', () => {
    expect(triggerOnParagraph({ trigger_on: false })).toBeNull()
    expect(triggerOnParagraph({})).toBeNull()
  })
})

describe('triggerOnLine', () => {
  const node = (id: string, type: string, config: Record<string, unknown>): GraphNode => ({ id, type, known: true, trigger: true, calls_model: false, ports: ['done'], config })
  const stored = node('start', 'trigger.record', { record: 'orders', on: ['created', 'updated'] })
  const version = { trigger_on: true, graph: { nodes: [stored, node('answer', 'output', {})], edges: [] } }

  // Fails without: the dialog's sentence for the trigger as the version stores it, also once it is renamed on the canvas.
  it("gives the dialog's sentence for the stored trigger, by whatever name it has on the canvas", () => {
    const sentence = triggerOnParagraph(version)

    expect(sentence).not.toBeNull()
    expect([stored, { ...stored, id: 'begin', config: { on: ['created', 'updated'], record: 'orders' } }].map((shown) => triggerOnLine(version, shown))).toEqual([sentence, sentence])
  })

  // Fails without: the comparison of the node shown with the stored one; `trigger_on` speaks of no other trigger.
  it.each([
    ['its events are edited', { ...stored, config: { record: 'orders', on: ['updated', 'created'] } }],
    ['its type is another', { ...stored, type: 'trigger.event' }],
  ])('is null once %s', (_, shown) => {
    expect(triggerOnLine(version, shown)).toBeNull()
  })

  // Fails without: the look at `trigger_on`; every version's stored trigger would be said to come on.
  it('is null for a version that turns nothing on, and where none is read', () => {
    expect(triggerOnLine({ ...version, trigger_on: false }, stored)).toBeNull()
    expect(triggerOnLine(null, stored)).toBeNull()
  })
})

describe('triggerOffLine', () => {
  const node = (id: string, type: string, config: Record<string, unknown>): GraphNode => ({ id, type, known: true, trigger: true, calls_model: false, ports: ['done'], config })
  const stored = node('start', 'trigger.record', { record: 'orders', on: ['created', 'updated'] })
  const version = { trigger_off: true, graph: { nodes: [stored, node('answer', 'output', {})], edges: [] } }

  // Fails without: the note of a trigger turned off before, for the one the version stores.
  it('says the stored trigger was turned off before, by whatever name it has on the canvas', () => {
    const sentence = "This version's trigger was turned off before: it is off as soon as the version is active, and records nothing until it is turned on."

    expect([stored, { ...stored, id: 'begin' }].map((shown) => triggerOffLine(version, shown))).toEqual([sentence, sentence])
  })

  // Fails without: the comparison of the node shown with the stored one; `trigger_off` speaks of no other trigger.
  it.each([
    ['its events are edited', { ...stored, config: { record: 'orders', on: ['updated'] } }],
    ['its type is another', { ...stored, type: 'trigger.event' }],
  ])('is null once %s', (_, shown) => {
    expect(triggerOffLine(version, shown)).toBeNull()
  })

  // Fails without: the look at `trigger_off`, which an older server does not send.
  it('is null for a version whose trigger was not turned off, and where none is read', () => {
    expect(triggerOffLine({ ...version, trigger_off: false }, stored)).toBeNull()
    expect(triggerOffLine({ graph: version.graph }, stored)).toBeNull()
    expect(triggerOffLine(null, stored)).toBeNull()
  })
})

describe('useActivate', () => {
  type Read = NonNullable<ReturnType<Parameters<typeof useActivate>[0]['read']>>
  const pressed = { id: 7, number: 4 }
  const row = (state: string): NonNullable<Read['version']> => ({ id: 7, number: 4, state, passed_by: null })
  const CALLERS: Callers = { versions: 0, flows: 0, shown: [], more: 0 }
  const readOf = (over: Partial<Read> = {}): Read => ({ version: row('draft'), may: true, why: null, flow: 'Greeter', active: 3, callers: CALLERS, ...over })

  /** A page with a `main` holding its heading, and a button that holds the focus as the press leaves it. */
  function page(): { heading: HTMLElement; button: HTMLButtonElement } {
    document.body.innerHTML = '<main><h1>Greeter</h1><button>Activate</button></main>'
    const button = document.querySelector('button')!
    button.focus()

    return { heading: document.querySelector('h1')!, button }
  }

  afterEach(() => {
    document.body.innerHTML = ''
  })

  // Fails without: activate() saying VERSIONS_UNREAD on the card pressed, and opening nothing, when the read failed.
  it('says the versions could not be read again on the card pressed, opens nothing and leaves the focus', async () => {
    const { button } = page()
    const open = vi.fn()
    const read = vi.fn(() => readOf())
    const activation = useActivate({ readAgain: async () => false, read, open })

    await activation.activate(pressed, null)

    expect(activation.activated.value).toBe(VERSIONS_UNREAD)
    expect(activation.saidOn.value).toBe(4)
    expect(read).not.toHaveBeenCalled()
    expect(open).not.toHaveBeenCalled()
    expect(document.activeElement).toBe(button)
  })

  // Fails without: `reading` guarding activate(): a second press would read again and open a second dialog.
  it('does nothing on a second press while the first reads', async () => {
    page()
    let came: (value: boolean) => void = () => {}
    const readAgain = vi.fn(() => new Promise<boolean>((resolve) => (came = resolve)))
    const open = vi.fn()
    const activation = useActivate({ readAgain, read: () => readOf(), open })

    const first = activation.activate(pressed, null)
    expect(activation.reading.value).toBe(true)
    await activation.activate(pressed, null)
    came(true)
    await first

    expect(readAgain).toHaveBeenCalledTimes(1)
    expect(open).toHaveBeenCalledTimes(1)
    expect(activation.reading.value).toBe(false)
  })

  // Fails without: activate() guarding the reason it is given.
  it('reads nothing and says nothing when the button has a reason', async () => {
    page()
    const readAgain = vi.fn(async () => true)
    const open = vi.fn()
    const activation = useActivate({ readAgain, read: () => readOf(), open })

    await activation.activate(pressed, 'Save or discard your edits to activate.')

    expect(readAgain).not.toHaveBeenCalled()
    expect(open).not.toHaveBeenCalled()
    expect(activation.activated.value).toBe('')
    expect(activation.saidOn.value).toBeNull()
  })

  // Fails without: activate() saying why nothing opened on the card pressed, and taking the focus to the heading, when the read took the button away.
  it('says a version by then active, or no longer to be activated, on the card pressed, and focuses the heading', async () => {
    const { heading } = page()
    const open = vi.fn()
    const active = readOf({ version: row('active') })
    const activation = useActivate({ readAgain: async () => true, read: () => active, open })

    await activation.activate(pressed, null)

    expect(activation.activated.value).toBe(unopenedWords(active.version, true, null))
    expect(activation.activated.value).toBe('Version 4 is already active.')
    expect(activation.saidOn.value).toBe(4)
    expect(document.activeElement).toBe(heading)

    const second = page()
    const refused = readOf({ may: false })
    const again = useActivate({ readAgain: async () => true, read: () => refused, open })

    await again.activate(pressed, null)

    expect(activateGone(refused.version, false)).toBe(true)
    expect(again.activated.value).toBe('You may no longer activate a version.')
    expect(again.saidOn.value).toBe(4)
    expect(document.activeElement).toBe(second.heading)
    expect(open).not.toHaveBeenCalled()
  })

  // Fails without: saidOn null when the words are a reason that already stands beside the button, which stays with its focus.
  it('says a reason read again on no card, and leaves the focus on the button that stays', async () => {
    const { button } = page()
    const open = vi.fn()
    const activation = useActivate({ readAgain: async () => true, read: () => readOf({ why: 'A version must pass its evaluation first.' }), open })

    await activation.activate(pressed, null)

    expect(activation.activated.value).toBe('A version must pass its evaluation first.')
    expect(activation.saidOn.value).toBeNull()
    expect(document.activeElement).toBe(button)
    expect(open).not.toHaveBeenCalled()
  })

  // Fails without: activate() opening the dialog with the version, the flow, the active number and the callers as read again.
  it('opens the dialog with what was read again, and says nothing', async () => {
    const { button } = page()
    const open = vi.fn()
    const found = readOf()
    const activation = useActivate({ readAgain: async () => true, read: () => found, open })

    await activation.activate(pressed, null)

    expect(open).toHaveBeenCalledWith(found.version, 'Greeter', 3, CALLERS)
    expect(activation.activated.value).toBe('')
    expect(activation.saidOn.value).toBeNull()
    expect(document.activeElement).toBe(button)
  })

  // Fails without: read() given only after readAgain() came back, so nothing is taken of the page before.
  it('asks the page what it shows only once the read came back', async () => {
    page()
    const order: string[] = []
    const activation = useActivate({
      readAgain: async () => {
        order.push('readAgain')

        return true
      },
      read: (one) => {
        order.push(`read ${one.id}`)

        return readOf()
      },
      open: () => order.push('open'),
    })

    await activation.activate(pressed, null)

    expect(order).toEqual(['readAgain', 'read 7', 'open'])
  })

  // Fails without: activate() stopping when the page has nothing to show after a read that came.
  it('says nothing and opens nothing when the page has nothing to show after a read that came', async () => {
    const { button } = page()
    const open = vi.fn()
    const activation = useActivate({ readAgain: async () => true, read: () => null, open })

    await activation.activate(pressed, null)

    expect(open).not.toHaveBeenCalled()
    expect(activation.activated.value).toBe('')
    expect(activation.saidOn.value).toBeNull()
    expect(document.activeElement).toBe(button)
  })

  // Fails without: wasActivated() reading again before the words, saying them on the card activated, the callers' line kept apart, and focusing the heading; forget() taking them back.
  it('reads again after an activation, then says it on its card and focuses the heading; forget() takes it back', async () => {
    const { heading } = page()
    const order: string[] = []
    const activation = useActivate({
      readAgain: async () => {
        await Promise.resolve()
        order.push(`read with "${activation.activated.value}"`)

        return true
      },
      read: () => readOf(),
      open: vi.fn(),
    })
    const answer: ActivatedVersion = {
      version: { id: 9, number: 5, state: 'active', documents: { behind: [], unreadable: [] } },
      flow: { slug: 'greeter', name: 'Greeter', active_version: null },
      retired: null,
      notes: ['The queue is not running.'],
      callers: { active: 1, passed: 0, later: false },
    }

    await activation.wasActivated(answer)

    expect(order).toEqual(['read with ""'])
    expect(activation.activated.value).toBe(activatedWords(5, ['The queue is not running.']))
    expect(activation.activatedAfter.value).toBe('1 active version of another flow goes on calling an earlier version.')
    expect(activation.saidOn.value).toBe(5)
    expect(document.activeElement).toBe(heading)

    activation.forget()

    expect(activation.activated.value).toBe('')
    expect(activation.activatedAfter.value).toBeNull()
    expect(activation.saidOn.value).toBeNull()
  })

  // Fails without: a press taking back what was said before it, so the same words said again are heard again.
  it('takes back what was said as another press starts', async () => {
    page()
    let came: (value: boolean) => void = () => {}
    const activation = useActivate({ readAgain: () => new Promise<boolean>((resolve) => (came = resolve)), read: () => readOf(), open: vi.fn() })
    activation.activated.value = 'Version 3 is active.'
    activation.activatedAfter.value = '1 passed version can no longer be activated.'
    activation.saidOn.value = 3

    const press = activation.activate(pressed, null)

    expect(activation.activated.value).toBe('')
    expect(activation.activatedAfter.value).toBeNull()
    expect(activation.saidOn.value).toBeNull()
    came(true)
    await press
  })
})

describe('timesMisfitLines', () => {
  // Fails without: the version's times_misfit read for the dialog; a time whose runs it refuses would go unsaid.
  it('gives each sentence of the times the version does not take, and none from an older server', () => {
    const misfit = 'The time morning gives an input that version 3 does not take: order is required. Its runs are refused until the time is changed.'

    expect(timesMisfitLines({ times_misfit: [misfit] })).toEqual([misfit])
    expect(timesMisfitLines({ times_misfit: [] })).toEqual([])
    expect(timesMisfitLines({})).toEqual([])
  })
})

describe('misfitParts', () => {
  const code = (code: string) => ({ code })

  // Fails without: the time's name and each field read out of the server's fixed sentence, to be set in code type.
  it("sets the time's name and each field the sentence names apart, and keeps the words between as they are", () => {
    const line = 'The time morning gives an input that version 3 does not take: order is required; tone must be one of warm, plain. Its runs are refused until the time is changed.'

    expect(misfitParts(line, 3)).toEqual([
      'The time ',
      code('morning'),
      ' gives an input that version 3 does not take: ',
      code('order'),
      ' is required; ',
      code('tone'),
      ' must be one of warm, plain. Its runs are refused until the time is changed.',
    ])
    expect(wordsOf(misfitParts(line, 3))).toBe(line)
  })

  // Fails without: a sentence of another frame or version said whole, and not cut at a guessed place.
  it('gives a sentence it does not know as one piece of words', () => {
    const line = 'The time morning gives an input that version 3 does not take: order is required. Its runs are refused until the time is changed.'

    expect(misfitParts(line, 4)).toEqual([line])
    expect(misfitParts('Something else.', 3)).toEqual(['Something else.'])
  })

  // Fails without: the first word of a problem set in code type only where it reads as a field's path.
  it('keeps in words a problem that does not begin with a path', () => {
    const line = 'The time morning gives an input that version 3 does not take: (the input) must be a map. Its runs are refused until the time is changed.'

    expect(misfitParts(line, 3)).toEqual(['The time ', code('morning'), ' gives an input that version 3 does not take: (the input) must be a map. Its runs are refused until the time is changed.'])
  })
})
