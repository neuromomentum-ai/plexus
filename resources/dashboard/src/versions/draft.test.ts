import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { resetConfig } from '../config'
import { draftWithCurrentDocuments } from './draft'

const REFUSED = 'The source of "documents" cannot be read here, so no draft was made.'

function answers(status: number, body: unknown): void {
  vi.stubGlobal('fetch', vi.fn(async () => new Response(JSON.stringify(body), { status, headers: { 'Content-Type': 'application/json' } })))
}

beforeEach(() => {
  resetConfig()
  document.body.innerHTML = `<script type="application/json" id="plexus-config">${JSON.stringify({ path: '/plexus' })}</script>`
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

    expect(await draftWithCurrentDocuments(7)).toEqual({ made: false, sentence: 'No draft could be made.', number: null, failed: true, stale: true })
  })
})
