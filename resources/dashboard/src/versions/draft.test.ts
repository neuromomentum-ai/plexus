import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { configuredAt } from '../testing'
import type { NodeCall } from '../types'
import { draftedWords, takeDrafted } from './documents'
import { draftWithActiveVersions, draftWithCurrentDocuments, offeredDrafts, useDraft } from './draft'

const UNANSWERED = "No answer came: the draft may have been made. Look at the flow's versions before making it again."
const REFUSED = 'The source of "documents" cannot be read here, so no draft was made.'

function answers(status: number, body: unknown): void {
  vi.stubGlobal('fetch', vi.fn(async () => new Response(JSON.stringify(body), { status, headers: { 'Content-Type': 'application/json' } })))
}

beforeEach(() => {
  configuredAt()
})

afterEach(() => {
  vi.unstubAllGlobals()
})

describe('draftWithCurrentDocuments', () => {
  it('posts to the version\'s address, and a 201 is the version made', async () => {
    answers(201, { version: { id: 9, number: 3, hash: 'h', state: 'draft' }, created: true })

    expect(await draftWithCurrentDocuments(7)).toEqual({ made: true, number: 3 })
    expect(vi.mocked(fetch).mock.calls[0]![0]).toBe('/plexus/api/versions/7/documents')
    expect(vi.mocked(fetch).mock.calls[0]![1]).toMatchObject({ method: 'POST', body: '{}' })
  })

  it('says nothing new of the version pressed, and the page reads again', async () => {
    answers(200, { version: { id: 7, number: 2, hash: 'h', state: 'draft' }, created: false, notes: ['The sources give nothing new: no version was made.'] })

    expect(await draftWithCurrentDocuments(7)).toEqual({
      made: false,
      sentence: 'The sources give nothing new: no version was made.',
      number: null,
      failed: false,
      stale: true,
    })
  })

  it('names another version that already holds the documents, and the page reads again', async () => {
    const note = 'Version 3 already holds the documents as their source gives them now: no version was made.'
    answers(200, { version: { id: 9, number: 3, hash: 'h', state: 'draft' }, created: false, notes: [note] })

    expect(await draftWithCurrentDocuments(7)).toEqual({ made: false, sentence: note, number: 3, failed: false, stale: true })
  })

  it('says the server\'s refusal of a 409, and the page reads again', async () => {
    answers(409, { message: REFUSED })

    expect(await draftWithCurrentDocuments(7)).toEqual({ made: false, sentence: REFUSED, number: null, failed: true, stale: true })
  })

  it('says a 403 in its own words, and the page reads again', async () => {
    answers(403, { message: 'This action is unauthorized.' })

    expect(await draftWithCurrentDocuments(7)).toEqual({ made: false, sentence: 'You may not draft a version.', number: null, failed: true, stale: true })
  })

  it('says an ended session, a 401 or a 419, and the page does not read again', async () => {
    const ended = { made: false, sentence: 'Your session has ended: reload the page to draft with the current documents.', number: null, failed: true, stale: false }

    answers(401, { message: 'Unauthenticated.' })
    expect(await draftWithCurrentDocuments(7)).toEqual(ended)

    answers(419, { message: 'CSRF token mismatch.' })
    expect(await draftWithCurrentDocuments(7)).toEqual(ended)
  })

  it('says a request that never got an answer in its own words, and the page reads again', async () => {
    vi.stubGlobal('fetch', vi.fn(async () => Promise.reject(new TypeError('Failed to fetch'))))

    expect(await draftWithCurrentDocuments(7)).toEqual({ made: false, sentence: UNANSWERED, number: null, failed: true, stale: true })
  })

  // Fails without: a success that names no version taken for a lost answer, and the page read again after it.
  it('says the same of a success that names no version', async () => {
    answers(201, {})

    expect(await draftWithCurrentDocuments(7)).toEqual({ made: false, sentence: UNANSWERED, number: null, failed: true, stale: true })
  })
})

describe('draftWithActiveVersions', () => {
  // Fails without: its own button named where the session has ended.
  it('names its button where the session has ended', async () => {
    answers(401, { message: 'Unauthenticated.' })

    expect(await draftWithActiveVersions(7)).toMatchObject({ sentence: 'Your session has ended: reload the page to draft with the version active now.', stale: false })
  })
})

describe('offeredDrafts', () => {
  const documents = { behind: ['manual'], unreadable: [] }
  const none = { behind: [], unreadable: [] }
  const call = (behind: boolean): NodeCall => ({ node: 'note', flow: null, version: null, active: null, behind })

  // Fails without: a call that is behind offering its own button, apart from the documents, and neither on a version that cannot be run.
  it('offers each button where its own part of the version is behind', () => {
    expect(offeredDrafts({ readable: true, documents, calls: [call(false), call(true)] })).toEqual(['documents', 'calls'])
    expect(offeredDrafts({ readable: true, documents: none, calls: [call(true)] })).toEqual(['calls'])
    expect(offeredDrafts({ readable: true, documents, calls: [call(false)] })).toEqual(['documents'])
    expect(offeredDrafts({ readable: false, documents, calls: [call(true)] })).toEqual([])
  })
})

describe('useDraft', () => {
  const pressed = { id: 7, number: 2, documents: { behind: ['documents'], unreadable: [] } }

  /** A page with a `main` holding its heading, and the press's button holding the focus. */
  function page(): { heading: HTMLElement; button: HTMLButtonElement } {
    document.body.insertAdjacentHTML('beforeend', '<main><h1>Greeter</h1><button>Draft</button></main>')
    const button = document.querySelector('main button') as HTMLButtonElement
    button.focus()

    return { heading: document.querySelector('h1')!, button }
  }

  afterEach(() => {
    takeDrafted('', '')
  })

  // Fails without: draft() announcing the version made, awaiting beforeGo before go, and the press in flight until it went.
  it('announces the version made, reads first when asked, then goes to it', async () => {
    page()
    answers(201, { version: { id: 9, number: 3, hash: 'h', state: 'draft' }, created: true })
    const order: string[] = []
    const drafting: unknown[] = []
    const draft = useDraft({
      slug: () => 'greeter',
      readAgain: async () => true,
      offered: () => true,
      beforeGo: async () => {
        await Promise.resolve()
        order.push('beforeGo')
      },
      go: async (number) => {
        order.push(`go ${number}`)
        drafting.push(draft.drafting.value)
      },
    })

    const press = draft.draft(pressed, 'documents')
    expect(draft.drafting.value).toEqual({ id: 7, kind: 'documents' })
    await press

    expect(order).toEqual(['beforeGo', 'go 3'])
    expect(drafting).toEqual([{ id: 7, kind: 'documents' }])
    expect(draft.drafting.value).toBeNull()
    expect(draft.draftSaid.value).toBeNull()
    expect(takeDrafted('greeter', '3')).toBe(draftedWords(3, 2, 1, false))
  })

  // Fails without: the words of the button pressed announced; the new version's page would speak of documents.
  it('announces a version made with the versions active now in its own words', async () => {
    page()
    answers(201, { version: { id: 9, number: 3, hash: 'h', state: 'draft' }, created: true })
    const draft = useDraft({ slug: () => 'greeter', readAgain: async () => true, offered: () => true, go: async () => undefined })

    await draft.draft(pressed, 'calls')

    expect(vi.mocked(fetch).mock.calls[0]![0]).toBe('/plexus/api/versions/7/calls')
    expect(takeDrafted('greeter', '3')).toBe('Version 3 is version 2 with the versions it calls as they are now.')
  })

  // Fails without: a move that failed forgetting the words kept for the new version's page.
  it('forgets the words kept for the version made when the move to it fails', async () => {
    page()
    answers(201, { version: { id: 9, number: 3, hash: 'h', state: 'draft' }, created: true })
    const go = vi.fn(async () => ({ type: 'aborted' }))
    const draft = useDraft({ slug: () => 'greeter', readAgain: async () => true, offered: () => true, go })

    await draft.draft(pressed, 'documents')

    expect(go).toHaveBeenCalledWith(3)
    expect(takeDrafted('greeter', '3')).toBeNull()
    expect(draft.drafting.value).toBeNull()
  })

  // Fails without: draft() saying why nothing was made on the version pressed, reading again, and leaving the focus on a press still offered.
  it('says why nothing was made, reads again, and leaves the focus where the press is still offered', async () => {
    const { button } = page()
    answers(200, { version: { id: 7, number: 2, hash: 'h', state: 'draft' }, created: false, notes: ['The sources give nothing new: no version was made.'] })
    const said: unknown[] = []
    const draft = useDraft({
      slug: () => 'greeter',
      readAgain: async () => {
        said.push(draft.draftSaid.value)

        return true
      },
      offered: (id) => id === 7,
      go: vi.fn(),
    })

    await draft.draft(pressed, 'documents')

    const words = { id: 7, sentence: 'The sources give nothing new: no version was made.', number: null, failed: false }
    expect(said).toEqual([words])
    expect(draft.draftSaid.value).toEqual(words)
    expect(document.activeElement).toBe(button)
    expect(draft.drafting.value).toBeNull()

    draft.forget()
    expect(draft.draftSaid.value).toBeNull()
  })

  // Fails without: the focus going to the heading when the read took the press away.
  it('focuses the heading when the press is no longer offered once read again', async () => {
    const { heading } = page()
    answers(409, { message: REFUSED })
    const offered = vi.fn(() => false)
    const draft = useDraft({ slug: () => 'greeter', readAgain: async () => true, offered, go: vi.fn() })

    await draft.draft(pressed, 'documents')

    expect(draft.draftSaid.value).toEqual({ id: 7, sentence: REFUSED, number: null, failed: true })
    expect(offered).toHaveBeenCalledWith(7, 'documents')
    expect(document.activeElement).toBe(heading)
  })

  // Fails without: an ended session not read again (nothing more can be read), and the focus left where it was.
  it('reads nothing again after an ended session', async () => {
    const { button } = page()
    answers(401, { message: 'Unauthenticated.' })
    const readAgain = vi.fn(async () => true)
    const draft = useDraft({ slug: () => 'greeter', readAgain, offered: () => false, go: vi.fn() })

    await draft.draft(pressed, 'documents')

    expect(readAgain).not.toHaveBeenCalled()
    expect(draft.draftSaid.value?.failed).toBe(true)
    expect(document.activeElement).toBe(button)
  })

  // Fails without: `drafting` guarding draft() until the page was read again: a second press would post a second draft.
  it('does nothing on a second press while one is in flight, until the page was read again', async () => {
    page()
    answers(200, { version: { id: 7, number: 2, hash: 'h', state: 'draft' }, created: false, notes: ['Nothing new.'] })
    let came: (value: boolean) => void = () => {}
    const readAgain = vi.fn(() => new Promise<boolean>((resolve) => (came = resolve)))
    const draft = useDraft({ slug: () => 'greeter', readAgain, offered: () => true, go: vi.fn() })

    const first = draft.draft(pressed, 'documents')
    await vi.waitFor(() => expect(readAgain).toHaveBeenCalled())
    await draft.draft({ ...pressed, id: 8 }, 'calls')
    expect(draft.drafting.value).toEqual({ id: 7, kind: 'documents' })
    came(true)
    await first

    expect(fetch).toHaveBeenCalledTimes(1)
    expect(readAgain).toHaveBeenCalledTimes(1)
    expect(draft.drafting.value).toBeNull()
  })
})
