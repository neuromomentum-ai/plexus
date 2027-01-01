import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { h, reactive } from 'vue'
import { ApiError } from '../api'
import { read, write } from '../drafts/store'
import { keepsItsEdits, line, opensPage, pressed, save, typeIn } from '../drafts/testing'
import { MAX_BYTES, storedBytes } from '../knowledge/files'
import { DOCUMENT, DOCUMENT_SHAPE, REFUSED } from '../knowledge/write'
import { AnchorStub, labelled, mountsApps } from '../testing'
import KnowledgeDocumentForm from './KnowledgeDocumentForm.vue'

const { get, put, post } = vi.hoisted(() => ({ get: vi.fn(), put: vi.fn(), post: vi.fn() }))

vi.mock('../api', async (original) => ({ ...(await original<typeof import('../api')>()), get, put, post }))
vi.mock('vue-router', async () => (await import('../drafts/testing')).routerStub)

const one = (stamp: number, text: string, edit = true) => ({
  document: { id: 7, name: 'Parking.md', bytes: text.length, text, stamp },
  base: { id: 2, name: 'harbour', stamp: 1 },
  can: { edit },
  actor: 'Anna',
})
let stored: unknown

beforeEach(() => {
  stored = one(1, 'Park here.')
  get.mockReset().mockImplementation(async (path: string) => {
    if (path === 'knowledge/harbour' || path === 'knowledge/quay') {
      return { base: { id: 2, name: 'harbour', description: '', stamp: 1, contents: [] }, can: { edit: true }, actor: 'Anna' }
    }

    if (stored === null) {
      throw new ApiError(404, null, { gone: 'document' })
    }

    return stored
  })
  put.mockReset().mockResolvedValue({ document: { name: 'Parking.md' } })
  post.mockReset().mockResolvedValue({ documents: [{ name: 'Boats.md' }] })
})

const open = opensPage(KnowledgeDocumentForm, { name: 'harbour', id: '7' })
const openNew = opensPage(KnowledgeDocumentForm, { name: 'harbour' })
const { mount } = mountsApps()
/** The page mounted once, its address changed under it as the router changes it. */
async function addressed(address: { name: string; id?: string }): Promise<{ root: HTMLElement; go: (next: { name: string; id?: string }) => Promise<void> }> {
  const props = reactive(address)
  const { root } = mount({ render: () => h(KnowledgeDocumentForm, { ...props }) }, { tag: 'main', before: (app) => app.component('RouterLink', AnchorStub) })
  await vi.advanceTimersByTimeAsync(20)

  return {
    root,
    go: async (next) => {
      Object.assign(props, { id: undefined }, next)
      await vi.advanceTimersByTimeAsync(20)
    },
  }
}
const textOf = (root: ParentNode) => labelled<HTMLTextAreaElement>(root, DOCUMENT.textLabel)[0]!

describe('the form of a document keeps its edits', () => {
  keepsItsEdits({
    place: 'document',
    id: 'harbour/7',
    shape: DOCUMENT_SHAPE,
    open,
    box: (root) => textOf(root),
    sends: put,
    savedSince: () => (stored = one(2, 'Park anew.')),
    denied: () => (stored = one(1, 'Park here.', false)),
    question: DOCUMENT.leaveQuestion,
    since: 'This document has',
    stamps: [1, 2],
    answer: { document: { name: 'Parking.md' } },
    stale: REFUSED.staleDocument,
    over: { reads: get, failed: 'The document could not be saved.', button: DOCUMENT.saveOver },
    gone: { now: () => (stored = null), says: DOCUMENT.noSuchDocument },
    fresh: { id: 'harbour/new', open: openNew, boxes: (root) => [labelled(root, DOCUMENT.nameLabel)[0]!, textOf(root)], values: ['Boats.md', 'Boats.'], sends: post, unnamed: textOf },
  })

  // Fails without: a text as long as a document may hold is not kept, or comes back changed.
  it('keeps a text of the most bytes a document holds, and gives it back whole', async () => {
    const row = 'ą'.repeat(63) + '\n'
    const rows = Math.floor(MAX_BYTES / storedBytes(row))
    const text = row.repeat(rows) + 'x'.repeat(MAX_BYTES - rows * storedBytes(row))
    expect(storedBytes(text)).toBe(MAX_BYTES)
    await typeIn(textOf(await open()), text)
    await vi.advanceTimersByTimeAsync(2000)
    expect(read('document', 'harbour/7')).not.toBeNull()

    const again = await open()
    await pressed(again, 'Continue')

    expect(textOf(again).value).toBe(text)
  })

  // Fails without: an edit address whose id names no document offers the edits of the form for a new one.
  it('offers no edits of a new document at an address whose id names none', async () => {
    await typeIn(textOf(await openNew()), 'Boats.')
    await vi.advanceTimersByTimeAsync(2000)

    expect(line(await opensPage(KnowledgeDocumentForm, { name: 'harbour', id: 'new' })())).toBeNull()
  })

  // Fails without: a save over another's leaves the edits it stored as kept ones.
  it('drops the edits once they are saved over what another saved', async () => {
    const root = await open()
    await typeIn(textOf(root), 'mine')
    await vi.advanceTimersByTimeAsync(2000)
    put.mockRejectedValueOnce(new ApiError(409, null, { message: REFUSED.staleDocument }))
    await save(root)
    stored = one(2, 'Park anew.')

    await pressed(root, DOCUMENT.saveOver)

    expect(put).toHaveBeenCalledTimes(2)
    expect(read('document', 'harbour/7')).toBeNull()
  })

  // Fails without: text typed at one base's new document stays in the box at another base's, and is not kept for either.
  it('keeps what was typed for the base it was typed at when the address moves to another', async () => {
    const page = await addressed({ name: 'harbour' })
    await typeIn(textOf(page.root), 'Boats.')

    await page.go({ name: 'quay' })
    await vi.advanceTimersByTimeAsync(2000)

    expect(textOf(page.root).value).toBe('')
    expect(read('document', 'harbour/new')).toMatchObject({ held: { form: { text: 'Boats.' } } })
    expect(read('document', 'quay/new')).toBeNull()
  })

  // Fails without: an edit of a document whose name was blanked is listed as a new document.
  it('lists an edit with its name blanked under the name it was opened with', async () => {
    await typeIn(labelled(await open(), DOCUMENT.nameLabel)[0]!, '')
    await vi.advanceTimersByTimeAsync(2000)

    expect(read('document', 'harbour/7')?.name).toBe('Parking.md')
  })

  // Fails without: going from a gone document to another says, until that one is read, that it is gone too.
  it('says nothing of a document before it is read, after one that was gone', async () => {
    await typeIn(textOf((await addressed({ name: 'harbour', id: '7' })).root), 'mine')
    await vi.advanceTimersByTimeAsync(2000)
    const kept = read('document', 'harbour/7')!
    write({ ...kept, id: 'harbour/8' })
    stored = null
    const page = await addressed({ name: 'harbour', id: '7' })
    get.mockImplementation(() => new Promise(() => {}))

    await page.go({ name: 'harbour', id: '8' })

    expect(line(page.root)).toBeNull()
  })

  // Fails without: a file read into the text is not said, so a screen reader hears nothing of it.
  it('says that a file is read into the text', async () => {
    const root = await open()
    const input = root.querySelector<HTMLInputElement>('input[type="file"]')!
    Object.defineProperty(input, 'files', { value: [new File(['Boats.'], 'Boats.md')] })

    input.dispatchEvent(new Event('change'))
    await vi.advanceTimersByTimeAsync(20)

    expect(root.querySelector('[role="status"]')?.textContent?.trim()).toBe(DOCUMENT.read('Boats.md'))
  })
})

describe('what stands beside the form of a document', () => {
  beforeEach(() => {
    vi.useFakeTimers()
    localStorage.clear()
  })

  afterEach(() => {
    vi.useRealTimers()
    localStorage.clear()
  })

  // Fails without: what a node is sent beside the form, and not under its foot.
  it('shows what a node is sent beside the form', async () => {
    const root = await open()
    const heading = [...root.querySelectorAll('h2')].find((one) => one.textContent === DOCUMENT.noteHeading)!

    expect(heading.closest('form')).toBeNull()
    expect(heading.parentElement!.querySelector('pre')!.textContent).toContain('Park here.')
  })
})
