import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import type { Component } from 'vue'
import { read, type Place } from '../drafts/store'
import { button, configuredAt, describedLines, labelled, NO_ANSWERS, words } from '../testing'
import { opensPage, push, save, typeIn } from '../drafts/testing'
import { takeSkillAnnouncement } from '../skills/write'
import KnowledgeBaseForm from './KnowledgeBaseForm.vue'
import KnowledgeDocumentForm from './KnowledgeDocumentForm.vue'

vi.mock('vue-router', async () => (await import('../drafts/testing')).routerStub)

const BASE = { id: 2, name: 'harbour', description: 'Times.', stamp: 1, documents: 0, bytes: 0, contents: [], versions: [] }
const READS: Record<string, unknown> = {
  '/plexus/api/knowledge': { bases: [], can: { edit: true }, actor: 'Anna' },
  '/plexus/api/knowledge/harbour': { base: BASE, can: { edit: true }, actor: 'Anna' },
  '/plexus/api/knowledge/harbour/documents/7': { document: { id: 7, name: 'Parking.md', bytes: 10, text: 'Park here.', stamp: 1 }, base: BASE, can: { edit: true }, actor: 'Anna' },
}

const MESSAGE = { message: 'As the server says it.' }
/** An answer that is no JSON. */
const HTML = '<html></html>'
const NOT_ALLOWED = 'You may not write the library of knowledge.'
const ENDED = 'Your session has ended: reload the page to save.'
const STALE_BASE = 'This knowledge base has been changed since you opened it: read it again before you save.'
const STALE_DOCUMENT = 'This document has been saved since you opened it: your text is kept here; read the document again before you save.'
const BASE_SAYS = {
  unread: 'The answer to the save could not be read: the knowledge base may be saved. Read the knowledge base again before you save again.',
  lost: 'No answer came: the knowledge base may have been saved. Look at the knowledge bases before saving it again.',
  failed: 'The knowledge base could not be saved.',
}
const DOCUMENT_SAYS = {
  unread: 'The answer to the save could not be read: the document may be saved. Read the knowledge base again before you save again.',
  lost: 'No answer came: the document may have been saved. Look at the knowledge base before saving it again.',
  failed: 'The document could not be saved.',
}
const DELETED = 'This knowledge base has been deleted since you opened it: your text is kept here; copy it.'

interface FormCase {
  page: Component
  props: Record<string, string>
  place: Place
  id: string
  /** The labels typed into, with what is typed; the first is the field a 422 names. */
  typed: [string, string][]
  sends: string
  over: string
  says: typeof BASE_SAYS
  /** The answers of a success, the name each gives, and where the page goes then. */
  saved: [number, unknown, string][]
  goes: (name: string) => string
  /** The refusals of this form's own words: status, body, alert, and whether the two ways of a stale refusal stand. */
  own: [number, unknown, string, boolean][]
  /** A 422 that names the first field typed into. */
  named: unknown
}

const FORMS: Record<string, FormCase> = {
  'a new base': {
    page: KnowledgeBaseForm,
    props: {},
    place: 'knowledge-base',
    id: 'new',
    typed: [['Name', 'quay'], ['Description', 'Boats.']],
    sends: 'POST /plexus/api/knowledge',
    over: 'Save my description over it',
    says: BASE_SAYS,
    saved: [
      [201, { written: { name: 'pier' } }, 'pier'],
      [200, { written: { name: 'pier' } }, 'pier'],
      [202, { written: { name: 'pier' } }, 'pier'],
      [201, {}, 'quay'],
      [201, null, 'quay'],
    ],
    goes: (name) => name,
    own: [
      [404, MESSAGE, 'As the server says it.', false],
      [404, null, BASE_SAYS.failed, false],
      [409, { message: STALE_BASE }, STALE_BASE, false],
    ],
    named: { name: ['name is refused'] },
  },
  'the description of a base': {
    page: KnowledgeBaseForm,
    props: { name: 'harbour' },
    place: 'knowledge-base',
    id: 'harbour',
    typed: [['Description', 'Boats.']],
    sends: 'PUT /plexus/api/knowledge/harbour',
    over: 'Save my description over it',
    says: BASE_SAYS,
    saved: [
      [200, { written: { name: 'pier' } }, 'pier'],
      [201, { written: { name: 'pier' } }, 'pier'],
      [200, {}, 'harbour'],
      [200, null, 'harbour'],
    ],
    goes: (name) => name,
    own: [
      [404, MESSAGE, DELETED, false],
      [409, { message: STALE_BASE }, STALE_BASE, true],
    ],
    named: { description: ['description is refused'] },
  },
  'a new document': {
    page: KnowledgeDocumentForm,
    props: { name: 'harbour' },
    place: 'document',
    id: 'harbour/new',
    typed: [['Name', ' Boats.md '], ['Text', 'Boats.']],
    sends: 'POST /plexus/api/knowledge/harbour/documents',
    over: 'Save my text over it',
    says: DOCUMENT_SAYS,
    saved: [
      [201, { documents: [{ name: 'Ships.md' }] }, 'Ships.md'],
      [200, { documents: [{ name: 'Ships.md' }] }, 'Ships.md'],
      [201, { document: { name: 'Ships.md' } }, 'Boats.md'],
      [201, { documents: [] }, 'Boats.md'],
      [201, null, 'Boats.md'],
    ],
    goes: () => 'harbour',
    own: [
      [404, MESSAGE, DELETED, false],
      [409, { message: STALE_DOCUMENT }, STALE_DOCUMENT, false],
    ],
    named: { 0: { name: ['name is refused'] } },
  },
  'a stored document': {
    page: KnowledgeDocumentForm,
    props: { name: 'harbour', id: '7' },
    place: 'document',
    id: 'harbour/7',
    typed: [['Text', 'Boats.']],
    sends: 'PUT /plexus/api/knowledge/harbour/documents/7',
    over: 'Save my text over it',
    says: DOCUMENT_SAYS,
    saved: [
      [200, { document: { name: 'Ships.md' } }, 'Ships.md'],
      [201, { document: { name: 'Ships.md' } }, 'Ships.md'],
      [200, { documents: [{ name: 'Ships.md' }] }, 'Parking.md'],
      [200, null, 'Parking.md'],
    ],
    goes: () => 'harbour',
    own: [
      [404, { ...MESSAGE, gone: 'document' }, 'This document is no longer in the library: your text is kept here; copy it, and add it again as a new document.', false],
      [404, { ...MESSAGE, gone: 'base' }, 'This knowledge base has been deleted since you opened it, with its documents: your text is kept here; copy it.', false],
      [409, { message: STALE_DOCUMENT }, STALE_DOCUMENT, true],
    ],
    named: { text: ['text is refused'] },
  },
}

beforeEach(() => {
  vi.useFakeTimers()
  localStorage.clear()
  push.mockReset()
  configuredAt('/plexus', 'anna')
})

afterEach(() => {
  vi.useRealTimers()
  vi.unstubAllGlobals()
  localStorage.clear()
})

describe.each(Object.entries(FORMS))('the save of %s', (_, form) => {
  const open = opensPage(form.page, form.props)

  /** What the page shows, keeps and says after a save answered so: 0 is a request that never came back. */
  async function sent(status: number, body: unknown) {
    const writes: string[] = []
    vi.stubGlobal('fetch', async (path: string, init?: RequestInit): Promise<Response> => {
      const method = init?.method ?? 'GET'

      if (method === 'GET') {
        return new Response(JSON.stringify(READS[path]), { status: 200 })
      }

      writes.push(`${method} ${path}`)

      if (status === 0) {
        throw new TypeError('Failed to fetch')
      }

      return new Response(typeof body === 'string' ? body : JSON.stringify(body), { status })
    })
    const root = await open()
    const boxes = form.typed.map(([label]) => labelled<HTMLInputElement>(root, label)[0]!)

    for (const [at, box] of boxes.entries()) {
      await typeIn(box, form.typed[at]![1])
    }

    await vi.advanceTimersByTimeAsync(2000)
    expect(read(form.place, form.id)).not.toBeNull()
    const before = describedLines(root, boxes[0]!)
    await save(root)
    expect(writes).toEqual([form.sends])
    const alert = root.querySelector<HTMLElement>('[role="alert"]')

    return {
      alert: alert === null ? null : words(alert),
      faults: describedLines(root, boxes[0]!).filter((one) => !before.includes(one)).map((one) => one.trim()),
      focus: alert !== null && document.activeElement === alert ? 'alert' : document.activeElement === boxes[0] ? 'field' : null,
      stale: button(root, form.over) !== undefined,
      typed: boxes.map((box) => box.value),
      kept: read(form.place, form.id) !== null,
      went: push.mock.calls.map(([to]) => (to as { params: { name: string } }).params.name),
    }
  }

  const typed = form.typed.map(([, text]) => text)
  const stays = { faults: [], focus: 'alert', stale: false, typed, kept: true, went: [] }

  // Fails without: any 2xx read as a save, the name its body gives, the draft dropped, or the page's going on.
  it.each(form.saved)('goes on after a %i, %j, saying %s', async (status, body, name) => {
    expect(await sent(status, body)).toMatchObject({ alert: null, faults: [], stale: false, kept: false, went: [form.goes(name)] })
    expect(takeSkillAnnouncement(`base:${form.goes(name)}`)).toBe(`${name} is saved.`)
  })

  // Fails without: an answer that could not be read, no answer or a refusal, each in its own words, the focus on them and what was typed kept.
  it.each<readonly [number, unknown, string, boolean]>([
    [200, HTML, form.says.unread, false],
    [201, '', form.says.unread, false],
    [401, null, ENDED, false],
    [419, MESSAGE, ENDED, false],
    [403, MESSAGE, NOT_ALLOWED, false],
    [409, MESSAGE, 'As the server says it.', false],
    [409, null, form.says.failed, false],
    [413, MESSAGE, form.says.failed, false],
    [422, MESSAGE, 'As the server says it.', false],
    [422, null, form.says.failed, false],
    ...form.own,
    ...NO_ANSWERS.map(([status, body]) => [status, body, form.says.lost, false] as const),
  ])('stays after a %i, %j, saying %s', async (status, body, alert, stale) => {
    expect(await sent(status, body)).toEqual({ ...stays, alert, stale })
  })

  // Fails without: a problem of a field said under it, with the focus on it and no alert.
  it('says a problem of a field under it', async () => {
    const said = await sent(422, { ...MESSAGE, problems: form.named })

    expect(said).toEqual({ ...stays, alert: null, faults: [expect.stringContaining('is refused')], focus: 'field' })
  })
})
