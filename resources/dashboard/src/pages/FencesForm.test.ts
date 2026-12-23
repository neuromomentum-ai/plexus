import { beforeEach, describe, vi } from 'vitest'
import { ApiError } from '../api'
import { FENCE_WORDS, FENCES_SHAPE } from '../fences/form'
import { FENCES } from '../fences/page'
import { keepsItsEdits, opensPage } from '../drafts/testing'
import { labelled } from '../testing'
import FencesForm from './FencesForm.vue'

const { get, put } = vi.hoisted(() => ({ get: vi.fn(), put: vi.fn() }))

vi.mock('../api', async (original) => ({ ...(await original<typeof import('../api')>()), get, put }))
vi.mock('vue-router', async () => (await import('../drafts/testing')).routerStub)

const read = (stamp: string, tag: string, fences = true) => ({
  flow: { slug: 'news', name: 'News' },
  can: { fences },
  fences: { stamp, settings: { limits: [{ name: 'callers', by: 'caller', tag, max: 5, per_hours: 1, host: { a: 1 } }], budget: { day: 1, month: 9, currency: 'USD', usd_rate: 1 }, refused: { rate: 'Later.' } }, spend: null },
})

beforeEach(() => {
  get.mockReset().mockResolvedValue(read('a', 'one'))
  put.mockReset().mockResolvedValue({ saved: true, stamp: 'c' })
})

describe('the fences keep their edits', () => {
  keepsItsEdits({
    place: 'fences',
    id: 'news',
    shape: FENCES_SHAPE,
    open: opensPage(FencesForm, { slug: 'news' }),
    box: (root) => labelled(root, FENCES.tag)[0],
    sends: put,
    savedSince: () => get.mockResolvedValue(read('b', 'two')),
    denied: () => get.mockResolvedValue(read('a', 'one', false)),
    question: FENCES.leaveQuestion,
    since: 'These fences have',
    gone: { now: () => get.mockRejectedValue(new ApiError(404)), says: FENCE_WORDS.gone },
  })
})
