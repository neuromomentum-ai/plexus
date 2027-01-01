import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { SET_SHAPE } from '../cases/kept'
import { CASE_WORDS } from '../cases/outcome'
import { CASES } from '../cases/page'
import { LEFT_BY, PORT_NUMBER } from '../cases/testing'
import { ApiError } from '../api'
import { drawn, keepsItsEdits, leaves, line, opensPage, pressed, replace, route, save, typeIn } from '../drafts/testing'
import { read } from '../drafts/store'
import { button, choose, configuredAt, control, labelled, typeNoNumber, words } from '../testing'
import CaseSetForm from './CaseSetForm.vue'
import { portedNode } from '../graph/testing'

const { get, put, post } = vi.hoisted(() => ({ get: vi.fn(), put: vi.fn(), post: vi.fn() }))

vi.mock('../api', async (original) => ({ ...(await original<typeof import('../api')>()), get, put, post }))
vi.mock('vue-router', async () => (await import('../drafts/testing')).routerStub)

const LENGTH = { name: 'length', requires: ['most'], validates: true, fields: [{ key: 'most', label: 'Most', kind: 'number' }] }
const SET = { runs: 1, groups: { g: { kind: 'safety', threshold: 0.9 } }, judge: { model: 'm', instructions: 'Judge.', not_asked: { text: ['a'] } }, cases: [{ id: 'one', group: 'g', turns: ['Hi'], checks: [], good: ['a'], bad: ['b'] }] }
const answer = (stamp: string, instructions: string, over: object = {}) => ({
  set: { ...SET, judge: { ...SET.judge, instructions } },
  stamp,
  problems: [],
  checks: [LENGTH],
  judge_fields: [],
  changes: [],
  can_change: true,
  active: null,
  takes: { fields: null, version: 1 },
  ...over,
})
const NONE = { set: null }
const FLOW = { flow: { slug: 'news', name: 'News', active_version: null, latest_version: { id: 1, number: 1 } } }
const VERSION = { version: { id: 1, graph: { nodes: [portedNode('ask', 'agent', ['yes'])], edges: [] } } }
let cases: unknown

beforeEach(() => {
  cases = answer('a', 'Judge.')
  get.mockReset().mockImplementation(async (path: string) => (path.endsWith('/cases') ? cases : path === 'versions/1' ? VERSION : path === 'registry' ? { nodes: [], tools: [], providers: [], models: [] } : FLOW))
  put.mockReset().mockResolvedValue({ saved: true, stamp: 'c' })
  post.mockReset()
  route.query = {}
  replace.mockClear()
})

const open = opensPage(CaseSetForm, { slug: 'news' })

describe('the case set keeps its edits', () => {
  keepsItsEdits({
    place: 'case-set',
    id: 'news',
    shape: SET_SHAPE,
    open,
    box: (root) => labelled<HTMLTextAreaElement>(root, CASES.instructions)[0],
    sends: put,
    savedSince: () => (cases = answer('b', 'Judge anew.')),
    boxed: { heading: 'The set was not saved', unanswered: "No answer came: the set may have been saved. Look at the flow's cases before saving it again." },
    denied: () => (cases = answer('a', 'Judge.', { can_change: false })),
    question: CASES.leaveSet,
    since: "This flow's cases have",
    gone: { now: () => get.mockRejectedValue(new ApiError(404)), says: 'There is no such thing here.' },
  })

  // Fails without: one who may change the set told that they may not, because it cannot be read as it is stored.
  it('says nothing of the edits while the stored set cannot be read, and offers them once it can', async () => {
    await typeIn(labelled<HTMLTextAreaElement>(await open(), CASES.instructions)[0]!, 'Judge anew.')
    await vi.advanceTimersByTimeAsync(2000)
    cases = answer('a', 'Judge.', { problems: ['The set holds no group.'] })

    const unread = await open()
    expect(line(unread)).toBeNull()
    expect(unread.textContent).toContain('The set holds no group.')
    expect(read('case-set', 'news')).not.toBeNull()

    cases = answer('a', 'Judge.')
    expect(line(await open())).toContain('Continue')
  })

  // Fails without: the first case typed for a flow with no set is dropped without a word once another person has made the set.
  it('keeps the first case of a flow with no set, and still shows it once a set is stored', async () => {
    cases = answer('a', '', NONE)
    await typeIn(labelled(await open(), CASES.id)[0]!, 'mine')
    await vi.advanceTimersByTimeAsync(2000)
    cases = answer('b', 'Judge.')

    const again = await open()
    expect(line(again)).toContain("This flow's cases have been saved since.")
    await pressed(again, 'Continue')

    expect(labelled(again, CASES.id)[0]!.value).toBe('mine')
    expect(read('case-set', 'news')).not.toBeNull()
  })

  // Fails without: Save or Try sending a first case whose check waits for its port or said to be ready then, or taking the person to a field refused last time that stands before it.
  it('holds Save and Try while a check of the first case waits for its port, and both take the person to it', async () => {
    cases = answer('a', '', { ...NONE, checks: [LEFT_BY] })
    const root = await open()
    const save = root.querySelector<HTMLButtonElement>('button[type="submit"]')!

    // A refused field is not the one that waits.
    await typeIn(labelled(root, CASES.id)[0]!, 'mine')
    put.mockRejectedValueOnce(new ApiError(422, null, { problems: { runs: ['Too many.'], id: ['Taken.'] } }))
    await pressed(root, save.textContent!.trim())
    put.mockClear()
    expect(root.querySelectorAll('[aria-invalid="true"]')).toHaveLength(2)

    await pressed(root, CASES.addCheck)
    await choose(control<HTMLSelectElement>(root, CASES.checkLabel), 'left_by')
    await choose(control<HTMLSelectElement>(root, 'Node'), 'ask')

    expect(save.getAttribute('aria-disabled')).toBe('true')
    expect(button(root, CASES.try).getAttribute('aria-disabled')).toBe('true')
    await pressed(root, save.textContent!.trim())
    expect(put).not.toHaveBeenCalled()
    expect(document.activeElement).toBe(control(root, 'Port'))

    save.focus()
    await pressed(root, CASES.try)
    expect(post).not.toHaveBeenCalled()
    expect(document.activeElement).toBe(control(root, 'Port'))

    await choose(control<HTMLSelectElement>(root, 'Port'), 'yes')
    expect(save.hasAttribute('aria-disabled')).toBe(false)
    expect(button(root, CASES.try).hasAttribute('aria-disabled')).toBe(false)
  })

  // Fails without: the save button given the focus where what waits is a port shown as stored, which has no control to mark.
  it('takes the person to Save on Try where a check of the first case waits and no field is marked', async () => {
    cases = answer('a', '', { ...NONE, checks: [LEFT_BY, PORT_NUMBER] })
    const root = await open()

    await pressed(root, CASES.addCheck)
    await choose(control<HTMLSelectElement>(root, CASES.checkLabel), 'port_number')
    await typeIn(control(root, 'Number'), '5')
    await choose(control<HTMLSelectElement>(root, CASES.checkLabel), 'left_by')
    await choose(control<HTMLSelectElement>(root, 'Node'), 'ask')
    expect(root.querySelector('[aria-invalid="true"]')).toBeNull()
    await pressed(root, CASES.try)

    expect(post).not.toHaveBeenCalled()
    expect(document.activeElement).toBe(root.querySelector('button[type="submit"]'))
  })

  // Fails without: an option of the first case left with what is no number comes back as if it were empty.
  it('gives an option of the first case back at fault where it was left with what is no number', async () => {
    cases = answer('a', '', NONE)
    const root = await open()
    await pressed(root, CASES.addCheck)
    await choose(control(root, CASES.checkLabel), 'length')
    await typeNoNumber(control(root, 'Most'))
    await vi.advanceTimersByTimeAsync(2000)

    const again = await open()
    await pressed(again, 'Continue')

    expect(control(again, 'Most').getAttribute('aria-invalid')).toBe('true')
  })

  // Fails without: a text of a setting the judge's model has no more listed under the judge, the save held by it, and the focus taken to its "Remove".
  it("holds the save while a text of the judge's model has no field, and takes the person to its Remove", async () => {
    const answers = get.getMockImplementation()!
    const registry = { nodes: [], tools: [], providers: [], models: ['m'], model_details: [{ model: 'm', provider: null, temperature: 2, by_sdk: false, off: false }], model_settings: [{ key: 'top_k', label: 'Top k', kind: 'number', path: ['top_k'], models: ['m'], max: 10 }] }
    get.mockImplementation(async (path: string) => (path === 'registry' ? registry : answers(path)))
    await typeIn(control(await open(), 'Top k'), '900')
    await vi.advanceTimersByTimeAsync(2000)

    registry.model_settings = []
    const again = await open()
    await pressed(again, 'Continue')
    expect(again.textContent).toContain('The judge no longer has the field "top_k". You had typed:900')

    await save(again)
    const removes = button(again, 'Remove the text typed for "top_k"')
    expect(put).not.toHaveBeenCalled()
    expect(document.activeElement).toBe(removes)

    removes.click()
    await drawn()
    await save(again)
    expect(put).toHaveBeenCalledOnce()
    expect(read('case-set', 'news')).toBeNull()
  })
})

const RUN = {
  run: { id: 812, started_at: '2026-12-13T12:31:00Z', version: 7, status: 'done' },
  turns: [{ text: 'Asked in 812' }],
  earlier: [],
  answer: { text: 'Three items.' },
  approvals: {},
  subflows: {},
  steps: [],
}
const UNMARKED = 'Say whether the answer of run 812 is a good or a bad example.'
const NOTE = 'Its first case is filled from run 812 of 13 Dec 12:31, version 7. Nothing is saved until you save runs, groups and judge.'

describe("the set's form, its first case filled from a run", () => {
  const note = (root: ParentNode): string | null => {
    const found = root.querySelector('form [role="note"]')

    return found === null ? null : words(found)
  }
  const turn = (root: ParentNode): string | undefined => [...root.querySelectorAll('textarea')].find((box) => box.value === 'Asked in 812')?.value
  const nameGroup = async (root: HTMLElement): Promise<void> => {
    await pressed(root, CASES.addGroup)
    await typeIn(control(root, CASES.name), 'news')
    await typeIn(control(root, CASES.threshold), '0.9')
  }

  beforeEach(() => {
    vi.useFakeTimers()
    localStorage.clear()
    configuredAt('/plexus', 'anna')
    cases = answer('a', '', NONE)
    route.query = { run: '812' }
    const others = get.getMockImplementation()!
    get.mockImplementation(async (path: string) => (path === 'flows/news/runs/812/case' ? RUN : others(path)))
  })

  afterEach(() => {
    vi.useRealTimers()
    vi.restoreAllMocks()
    localStorage.clear()
  })

  // Fails without: the first case of a flow with no set opens empty, or the note says what a new case's says.
  it('fills the first case from the run and says so', async () => {
    const root = await open()

    expect(note(root)).toBe(NOTE)
    expect(turn(root)).toBe('Asked in 812')
    expect(words(root.querySelector('form'))).toContain('The answer of run 812')
  })

  // Fails without: the set is saved with a case whose answer stands in neither list.
  it('sends nothing with the choice owed, and says it under the choice', async () => {
    const root = await open()
    await nameGroup(root)

    await save(root)

    expect(put).not.toHaveBeenCalled()
    expect([...root.querySelectorAll('[role="alert"] li')].map(words)).toEqual([UNMARKED])
    expect(words(root.querySelector('form')).split(UNMARKED)).toHaveLength(3)
  })

  // Fails without: the set and its first case go in two requests, or without the marked answer.
  it('saves the set with the case and its marked answer in one request', async () => {
    const root = await open()
    await nameGroup(root)
    await pressed(root, 'A good example')

    await save(root)

    expect(put).toHaveBeenCalledOnce()
    const sent = put.mock.calls[0]![1] as { case: { good: unknown[] } }
    expect(sent.case).toMatchObject({ group: 'news', good: [{ text: 'Three items.' }] })
    expect(sent.case).not.toHaveProperty('from')
  })

  // Fails without: the set's form says there is no such thing, and names no run.
  it('says that there is no such run, with no form and no offer', async () => {
    await typeIn(labelled(await open(), CASES.id)[0]!, 'mine')
    await vi.advanceTimersByTimeAsync(2000)
    const others = get.getMockImplementation()!
    get.mockImplementation(async (path: string) => {
      if (path === 'flows/news/runs/812/case') {
        throw new ApiError(404)
      }

      return others(path)
    })

    const root = await open()

    expect(words(root)).toContain('There is no run 812 of this flow.')
    expect([root.querySelector('form'), line(root)]).toEqual([null, null])
  })

  // Fails without: a run pressed on a flow with a set opens the set's form, which has no case to fill.
  it('goes to the form of a new case where the flow has a set, with the run', async () => {
    cases = answer('a', 'Judge.')

    await open()

    expect(replace.mock.calls).toEqual([[{ name: 'case-new', params: { slug: 'news' }, query: { run: '812' } }]])
    expect(get.mock.calls.map(([path]) => path)).not.toContain('flows/news/runs/812/case')
  })

  // Fails without: a browser that keeps nothing asks whether to leave on the way to the other form, and a no leaves the page loading for good.
  it('goes to the form of a new case unasked once "Read them again" finds a set, with the storage refused', async () => {
    vi.spyOn(Storage.prototype, 'setItem').mockImplementation(() => {
      throw new Error('full')
    })
    const confirm = vi.spyOn(window, 'confirm').mockImplementation((question) => question !== CASES.leaveSet)
    replace.mockImplementationOnce(async (to) => {
      if (leaves.every((leave) => leave() !== false)) {
        route.query = to.query
      }
    })
    const root = await open()
    await nameGroup(root)
    await pressed(root, 'A good example')
    put.mockRejectedValueOnce(new ApiError(409))
    await save(root)
    cases = answer('b', 'Judge.')

    await pressed(root, 'Read them again')

    expect(replace).toHaveBeenCalledOnce()
    expect(confirm.mock.calls.map(([question]) => question)).not.toContain(CASES.leaveSet)
  })

  // Fails without: one who may not change the set is sent to the other form, or the run is read for them.
  it.each([
    ['has a set', {}],
    ['has none', NONE],
  ])('reads no run and goes nowhere for one who may not change the set, where the flow %s', async (_, over) => {
    cases = answer('a', 'Judge.', { ...over, can_change: false })

    const root = await open()

    expect(replace).not.toHaveBeenCalled()
    expect(get.mock.calls.map(([path]) => path)).not.toContain('flows/news/runs/812/case')
    expect(words(root)).toContain(CASE_WORDS.notAllowed)
  })

  // Fails without: a first case filled from a run is lost, or comes back with nothing said of the run.
  it('opens the kept edits of such a case at the plain address', async () => {
    await typeIn(labelled(await open(), CASES.id)[0]!, 'mine')
    await vi.advanceTimersByTimeAsync(2000)
    route.query = {}

    const plain = await open()
    await pressed(plain, 'Continue')

    expect([labelled(plain, CASES.id)[0]!.value, note(plain), turn(plain)]).toEqual(['mine', NOTE, 'Asked in 812'])
  })

  // Fails without: a form with no run in its address reads one, or gains a note.
  it('asks no run where the address names none', async () => {
    route.query = {}

    const root = await open()

    expect([note(root), turn(root)]).toEqual([null, undefined])
    expect(get.mock.calls.map(([path]) => path).join()).not.toContain('/runs/')
  })
})

describe("the set's form: the column beside it", () => {
  beforeEach(() => {
    vi.useFakeTimers()
  })
  afterEach(() => {
    vi.useRealTimers()
  })

  const beside = (root: HTMLElement): string[] =>
    [...root.querySelectorAll('h2')].map((heading) => words(heading)).filter((one) => one === 'Its cases' || one === 'Its last changes')

  // Fails without: the set's cases and its last changes standing beside the form.
  it('holds its cases and its last changes beside the form', async () => {
    const root = await open()

    expect(beside(root)).toEqual(['Its cases', 'Its last changes'])
    expect(root.querySelector('form')!.textContent).not.toContain('Its last changes')
  })

  // Fails without: a box of no case drawn over the last changes.
  it('has no box of cases for a set with no case', async () => {
    cases = answer('a', 'Judge.', { set: { ...SET, cases: [] } })

    expect(beside(await open())).toEqual(['Its last changes'])
  })

  // Fails without: a column beside what one who may not change the set is told.
  it('has no column for one who may not change the set', async () => {
    cases = answer('a', 'Judge.', { can_change: false })
    const root = await open()

    expect(root.textContent).toContain(CASE_WORDS.notAllowed)
    expect(beside(root)).toEqual([])
  })
})
