import { beforeEach, describe, expect, it, vi } from 'vitest'
import { ApiError } from '../api'
import { keepsItsEdits, line, opensPage, typeIn } from '../drafts/testing'
import { UNKNOWN_BASE } from '../knowledge/library'
import { BASE_SHAPE, REFUSED, WRITE } from '../knowledge/write'
import { labelled } from '../testing'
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
