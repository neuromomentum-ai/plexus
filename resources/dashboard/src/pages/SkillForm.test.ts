import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { keepsItsEdits, opensPage, pressed, push, save, typeIn } from '../drafts/testing'
import { read } from '../drafts/store'
import { ApiError, UnreadAnswer } from '../api'
import { REFUSED, saveOutcome, SKILL_SHAPE, WRITE } from '../skills/write'
import { SKILLS_FILES } from '../skills/words'
import { button, buttons, labelled, NO_ANSWERS } from '../testing'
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
    over: { reads: get, failed: 'The skill could not be saved.', button: WRITE.saveOver },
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

describe('the form of a skill refuses half of a character', () => {
  const HALF = String.fromCharCode(0xd800)
  const descriptionOf = (root: ParentNode) => labelled(root, WRITE.descriptionLabel)[0]!
  const nameOf = (root: ParentNode) => labelled(root, WRITE.nameLabel)[0]!
  /** The sentence of a field's problem, as its box is described by it; null for a box that is not invalid. */
  const saidOf = (box: HTMLElement): string | null =>
    box.getAttribute('aria-invalid') === 'true' ? (document.getElementById(box.getAttribute('aria-describedby')!.split(' ').at(-1)!)?.textContent?.trim() ?? null) : null

  beforeEach(() => {
    vi.useFakeTimers()
    localStorage.clear()
  })

  afterEach(() => {
    vi.useRealTimers()
    localStorage.clear()
  })

  // Fails without: the `brokenNamed` check in submit(), or the rule of names it gives for the name.
  it.each([
    ['name', nameOf, 'name must be lower-case letters and digits in words joined by single hyphens, at most 64 characters'],
    ['description', descriptionOf, 'description must be valid UTF-8'],
    ['instructions', textOf, 'instructions must be valid UTF-8'],
  ])('in the %s of a new skill, under its field, and sends nothing', async (_field, boxOf, says) => {
    const root = await openNew()
    await typeIn(nameOf(root), 'fresh')
    await typeIn(descriptionOf(root), 'A line.')
    await typeIn(textOf(root), 'Do it.')
    await typeIn(boxOf(root), `half${HALF}`)
    await save(root)

    expect(saidOf(boxOf(root))).toBe(says)
    expect(document.activeElement).toBe(boxOf(root))
    expect(post).not.toHaveBeenCalled()
  })

  // Fails without: every broken field named at once, with the focus on the first of them.
  it('in two fields of an edit, each named, with the focus on the first', async () => {
    const root = await open()
    await typeIn(textOf(root), HALF)
    await typeIn(descriptionOf(root), HALF)
    await save(root)

    expect([saidOf(descriptionOf(root)), saidOf(textOf(root))]).toEqual(['description must be valid UTF-8', 'instructions must be valid UTF-8'])
    expect(document.activeElement).toBe(descriptionOf(root))
    expect(put).not.toHaveBeenCalled()
  })

  // Fails without: the alert cleared after the `brokenNamed` check, not before it, in submit().
  it('after a stale save, whose alert stands over its two ways', async () => {
    put.mockRejectedValue(new ApiError(409, null, { message: REFUSED.stale }))
    const root = await open()
    await typeIn(textOf(root), 'mine')
    await save(root)
    await typeIn(textOf(root), HALF)
    await save(root)

    expect(saidOf(textOf(root))).toBe('instructions must be valid UTF-8')
    expect(document.activeElement).toBe(textOf(root))
    expect(put).toHaveBeenCalledTimes(1)
    expect(root.querySelector('[role="alert"]')?.textContent?.trim()).toBe(REFUSED.stale)
    expect(root.querySelector('a[target="_blank"]')?.textContent).toContain(WRITE.readNow)
    expect(buttons(root, WRITE.saveOver)).toHaveLength(1)
  })
})

describe('the answer of a save of a skill', () => {
  const NOT_SAVED = 'The skill could not be saved.'
  const LOST = saveOutcome(0, null).alert
  const ENDED = 'Your session has ended: reload the page to save the skill.'
  const MESSAGE = { message: 'As the server says it.' }
  const alertOf = (root: ParentNode) => root.querySelector('[role="alert"]')?.textContent?.trim() ?? null

  beforeEach(() => {
    vi.useFakeTimers()
    localStorage.clear()
    push.mockReset()
  })

  afterEach(() => {
    vi.useRealTimers()
    localStorage.clear()
  })

  /** A form typed into and saved, with one answer to give. */
  async function saved(form: 'new' | 'edit', gives: () => Promise<unknown>) {
    const root = await (form === 'new' ? openNew() : open())
    ;(form === 'new' ? post : put).mockImplementationOnce(gives)

    if (form === 'new') {
      await typeIn(labelled(root, WRITE.nameLabel)[0]!, 'fresh')
    }

    await typeIn(textOf(root), 'mine')
    await save(root)

    return root
  }

  // Fails without: a success that names no skill, or cannot be read, said as one that may have been made, for a new skill and for an edit.
  it.each((['new', 'edit'] as const).flatMap((form) => [
    [form, 'names no skill', async (): Promise<unknown> => ({})],
    [form, 'is empty', async (): Promise<unknown> => null],
    [form, 'cannot be read', (): Promise<unknown> => Promise.reject(new UnreadAnswer(201))],
  ] as const))('says of the success of a save (%s) that %s that it may have been made', async (form, _why, gives) => {
    expect(alertOf(await saved(form, gives))).toBe(LOST)
    expect(push).not.toHaveBeenCalled()
  })

  // Fails without: a saved skill's page opened by the name the answer gives, for a new skill and for an edit.
  it.each(['new', 'edit'] as const)('goes to the skill the answer names (%s)', async (form) => {
    await saved(form, async () => ({ skill: { name: 'other' } }))

    expect(push).toHaveBeenCalledWith({ name: 'skill', params: { name: 'other' } })
  })

  // Fails without: the status and the body of a refusal read by the outcome of a save, of a new skill or of an edit as it is.
  it.each<readonly [number, unknown, string | null, string | null]>([
    [401, null, ENDED, ENDED],
    [419, null, ENDED, ENDED],
    [403, MESSAGE, 'You may not write a skill.', 'You may not write a skill.'],
    [404, null, NOT_SAVED, saveOutcome(404, null, true).alert],
    [409, MESSAGE, 'As the server says it.', 'As the server says it.'],
    [409, null, NOT_SAVED, NOT_SAVED],
    [413, null, NOT_SAVED, NOT_SAVED],
    [422, MESSAGE, 'As the server says it.', 'As the server says it.'],
    [422, null, NOT_SAVED, NOT_SAVED],
    [422, { problems: { name: ['a'] } }, null, 'a'],
    [429, null, NOT_SAVED, NOT_SAVED],
    ...NO_ANSWERS.map(([status, body]) => [status, body, LOST, LOST] as const),
  ])('says of a %i, %j why a skill is not saved', async (status, body, ofNew, ofEdit) => {
    const gives = () => Promise.reject(status === 0 ? new TypeError('Failed to fetch') : new ApiError(status, null, body))

    expect([alertOf(await saved('new', gives)), alertOf(await saved('edit', gives))]).toEqual([ofNew, ofEdit])
  })

  // Fails without: the two ways of a stale save taken away by another refusal, and left standing by a success that names no skill.
  it('keeps the two ways of a stale save after a success that names no skill, and takes them away after another refusal', async () => {
    const root = await saved('edit', () => Promise.reject(new ApiError(409, null, { message: REFUSED.stale })))
    expect(buttons(root, WRITE.saveOver)).toHaveLength(1)

    put.mockResolvedValueOnce({})
    await save(root)
    expect(alertOf(root)).toBe(LOST)
    expect(buttons(root, WRITE.saveOver)).toHaveLength(1)

    put.mockRejectedValueOnce(new ApiError(409, null, MESSAGE))
    await save(root)
    expect(buttons(root, WRITE.saveOver)).toHaveLength(0)
  })

  // Fails without: the two ways of a stale save offered to a new skill, whose name another has taken.
  it('offers no two ways to a new skill', async () => {
    expect(buttons(await saved('new', () => Promise.reject(new ApiError(409, null, { message: REFUSED.stale }))), WRITE.saveOver)).toHaveLength(0)
  })
})

describe('what stands beside the form of a skill', () => {
  beforeEach(() => {
    vi.useFakeTimers()
    localStorage.clear()
  })

  afterEach(() => {
    vi.useRealTimers()
    localStorage.clear()
  })

  const panel = (root: ParentNode, heading: string): HTMLElement | null =>
    [...root.querySelectorAll('h2')].find((one) => one.textContent === heading)?.closest('section') ?? null
  const library = (paths: string[]) => {
    const before = get.getMockImplementation()!
    get.mockImplementation(async (path: string) => (path === 'skills' ? { skills: [], can: { edit: true }, actor: 'Anna', paths } : before(path)))
  }

  // Fails without: the versions that hold an edited skill beside its form, as its page says them.
  it('shows the versions that hold an edited skill', async () => {
    const holder = { id: 5, number: 2, hash: 'a'.repeat(64), state: 'draft', flow: { slug: 'news', name: 'News' }, same: true }
    skill = { ...answer('a', 'Sort them.'), skill: { ...answer('a', 'Sort them.').skill, versions: [holder] } }
    const root = await open()

    expect(panel(root, 'Versions that hold it')!.textContent).toContain('Holds it as the library has it.')
    expect(panel(root, SKILLS_FILES)).toBeNull()
  })

  // Fails without: where else skills come from, beside the form of a new one.
  it('says beside a new skill that skills also come from files', async () => {
    library(['app/Skills'])
    const root = await openNew()

    expect(panel(root, SKILLS_FILES)!.textContent).toContain('a directory with a SKILL.md in it, under app/Skills')
    expect(panel(root, 'Versions that hold it')).toBeNull()
  })

  // Fails without: no empty panel where the application has no directory of skills.
  it('draws no panel of files where there is no directory', async () => {
    library([])

    expect(panel(await openNew(), SKILLS_FILES)).toBeNull()
  })
})
