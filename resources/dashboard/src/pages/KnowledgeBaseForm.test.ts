import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { ApiError } from '../api'
import { keepsItsEdits, line, opensPage, save, typeIn } from '../drafts/testing'
import { UNKNOWN_BASE } from '../knowledge/library'
import { BASE_SHAPE, REFUSED, WRITE } from '../knowledge/write'
import { describedLines, labelled } from '../testing'
import KnowledgeBaseForm from './KnowledgeBaseForm.vue'

const { get, put, post } = vi.hoisted(() => ({ get: vi.fn(), put: vi.fn(), post: vi.fn() }))

vi.mock('../api', async (original) => ({ ...(await original<typeof import('../api')>()), get, put, post }))
vi.mock('vue-router', async () => (await import('../drafts/testing')).routerStub)

const answer = (stamp: number, description: string, edit = true) => ({
  base: { id: 2, name: 'harbour', description, stamp, contents: [] },
  can: { edit },
  actor: 'Anna',
})
let base: unknown

beforeEach(() => {
  base = answer(1, 'Times.')
  get.mockReset().mockImplementation(async (path: string) => {
    if (path === 'knowledge') {
      return { bases: [], can: { edit: true }, actor: 'Anna' }
    }

    if (base === null) {
      throw new ApiError(404)
    }

    return base
  })
  put.mockReset().mockResolvedValue({ written: { name: 'harbour' } })
  post.mockReset().mockResolvedValue({ written: { name: 'quay' } })
})

const open = opensPage(KnowledgeBaseForm, { name: 'harbour' })
const openNew = opensPage(KnowledgeBaseForm, {})
const description = (root: ParentNode) => labelled(root, WRITE.descriptionLabel)[0]!

describe('the form of a knowledge base keeps its edits', () => {
  keepsItsEdits({
    place: 'knowledge-base',
    id: 'harbour',
    shape: BASE_SHAPE,
    open,
    box: (root) => description(root),
    sends: put,
    savedSince: () => (base = answer(2, 'Times anew.')),
    denied: () => (base = answer(1, 'Times.', false)),
    question: WRITE.leaveQuestion,
    since: 'This knowledge base has',
    stamps: [1, 2],
    answer: { written: { name: 'harbour' } },
    stale: REFUSED.staleBase,
    over: { reads: get, failed: 'The knowledge base could not be saved.', button: WRITE.saveOver },
    gone: { now: () => (base = null), says: UNKNOWN_BASE },
    fresh: { id: 'new', open: openNew, boxes: (root) => [labelled(root, WRITE.nameLabel)[0]!], values: ['quay'], sends: post, unnamed: description },
  })

  // Fails without: the address of a base named `new` offers the edits of the form for a new one.
  it('offers no edits of a new base at the address of a base named new', async () => {
    await typeIn(labelled(await openNew(), WRITE.nameLabel)[0]!, 'quay')
    await vi.advanceTimersByTimeAsync(2000)

    expect(line(await opensPage(KnowledgeBaseForm, { name: 'new' })())).toBeNull()
  })
})

describe('the form of a knowledge base refuses half of a character', () => {
  const HALF = String.fromCharCode(0xd800)
  const NAME_SAYS = 'name must be lower-case letters and digits in words joined by single hyphens, at most 64 characters'
  const nameOf = (root: ParentNode) => labelled(root, WRITE.nameLabel)[0]!

  beforeEach(() => {
    vi.useFakeTimers()
    localStorage.clear()
  })

  afterEach(() => {
    vi.useRealTimers()
    localStorage.clear()
  })

  // Fails without: the rule of names under the name of a new base, as the server says it, in place of a sentence of UTF-8.
  it('in the name of a new one, by the rule of names, and sends nothing', async () => {
    const root = await openNew()
    await typeIn(nameOf(root), `half${HALF}`)
    await save(root)

    expect(describedLines(root, nameOf(root)).at(-1)!.trim()).toBe(NAME_SAYS)
    expect(document.activeElement).toBe(nameOf(root))
    expect(post).not.toHaveBeenCalled()
  })

  // Fails without: an edit held to its description alone, since it sends no name.
  it('in the description of an edit, whose broken name is no fault', async () => {
    base = { ...answer(1, 'Times.'), base: { ...answer(1, 'Times.').base, name: `half${HALF}` } }
    const root = await open()
    await typeIn(description(root), `A line.${HALF}`)
    await save(root)

    expect(describedLines(root, description(root)).at(-1)!.trim()).toBe('description must be valid UTF-8')
    expect(root.textContent).not.toContain(NAME_SAYS)
    expect(put).not.toHaveBeenCalled()

    await typeIn(description(root), 'A line.')
    await save(root)
    expect(put).toHaveBeenCalledOnce()
  })
})
