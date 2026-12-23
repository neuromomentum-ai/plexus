import { beforeEach, describe, expect, it, vi } from 'vitest'
import { keepsItsEdits, opensPage, pressed, push, save, typeIn } from '../drafts/testing'
import { read } from '../drafts/store'
import { ApiError } from '../api'
import { REFUSED, SKILL_SHAPE, WRITE } from '../skills/write'
import { button, labelled } from '../testing'
import SkillForm from './SkillForm.vue'

const { get, put, post } = vi.hoisted(() => ({ get: vi.fn(), put: vi.fn(), post: vi.fn() }))

vi.mock('../api', async (original) => ({ ...(await original<typeof import('../api')>()), get, put, post }))
vi.mock('vue-router', async () => (await import('../drafts/testing')).routerStub)

const tool = (name: string) => ({ name, description: `Does ${name}.` })
const answer = (savedAt: string, instructions: string, edit = true) => ({
  skill: { id: 3, name: 'triage', description: 'Sorts.', instructions, tools: [], origin: 'database', hidden: false, saved_at: savedAt, versions: [] },
  can: { edit },
  actor: 'Anna',
})
let skill: unknown
let registered: string[]

beforeEach(() => {
  skill = answer('a', 'Sort them.')
  registered = ['mail', 'search']
  get.mockReset().mockImplementation(async (path: string) => {
    if (path === 'registry') {
      return { tools: registered, tool_details: registered.map(tool) }
    }

    if (path === 'skills') {
      return { skills: [], can: { edit: true }, actor: 'Anna' }
    }

    if (skill === null) {
      throw new ApiError(404)
    }

    return skill
  })
  put.mockReset().mockResolvedValue({ skill: { name: 'triage' } })
  post.mockReset().mockResolvedValue({ skill: { name: 'fresh' } })
})

const open = opensPage(SkillForm, { name: 'triage' })
const openNew = opensPage(SkillForm, {})
const textOf = (root: ParentNode) => labelled<HTMLTextAreaElement>(root, WRITE.instructionsLabel)[0]!
const box = (root: ParentNode, name: string) => root.querySelector<HTMLInputElement>(`input[value="${name}"]`)!
const tick = async (root: ParentNode, name: string): Promise<void> => {
  box(root, name).click()
  await vi.advanceTimersByTimeAsync(20)
}

describe('the form of a skill keeps its edits', () => {
  keepsItsEdits({
    place: 'skill',
    id: 'triage',
    shape: SKILL_SHAPE,
    open,
    box: (root) => textOf(root),
    sends: put,
    savedSince: () => (skill = answer('b', 'Sort anew.')),
    denied: () => (skill = answer('a', 'Sort them.', false)),
    question: WRITE.leaveQuestion,
    since: 'This skill has',
    stampKey: 'saved_at',
    answer: { skill: { name: 'triage' } },
    stale: REFUSED.stale,
    gone: { now: () => (skill = null), says: REFUSED.notFound },
    fresh: { id: 'new', open: openNew, boxes: (root) => [labelled(root, WRITE.nameLabel)[0]!, textOf(root)], values: ['fresh', 'Do it.'], sends: post, unnamed: textOf },
  })

  // Fails without: a tool unticked and ticked again stands as an edit for good, since the order of the ticks differs.
  it('holds no edit once a tool is unticked and ticked again', async () => {
    skill = { ...answer('a', 'Sort them.'), skill: { ...answer('a', 'Sort them.').skill, tools: [{ name: 'mail' }, { name: 'search' }] } }
    const root = await open()
    await tick(root, 'mail')
    await tick(root, 'mail')
    await vi.advanceTimersByTimeAsync(2000)

    expect(read('skill', 'triage')).toBeNull()
    button(root, WRITE.cancel).click()
    expect(push).toHaveBeenCalledTimes(1)
  })

  // Fails without: a save after Continue sends the tools in the stored order, not in the order they were ticked.
  it('sends the tools in the order ticked after Continue', async () => {
    skill = { ...answer('a', 'Sort them.'), skill: { ...answer('a', 'Sort them.').skill, tools: [{ name: 'mail' }, { name: 'search' }] } }
    const root = await open()
    await tick(root, 'mail')
    await tick(root, 'mail')
    await typeIn(textOf(root), 'mine')
    await vi.advanceTimersByTimeAsync(2000)

    const again = await open()
    await pressed(again, 'Continue')
    await save(again)

    expect(put.mock.calls[0]![1]).toMatchObject({ tools: ['search', 'mail'] })
  })

  // Fails without: a kept tool the host no longer registers has no box, so it cannot be unticked and every save is refused.
  it('offers a box for a kept tool that is no longer registered', async () => {
    const root = await open()
    await tick(root, 'mail')
    await vi.advanceTimersByTimeAsync(2000)
    registered = ['search']

    const again = await open()
    await pressed(again, 'Continue')

    expect(box(again, 'mail').checked).toBe(true)
  })
})
