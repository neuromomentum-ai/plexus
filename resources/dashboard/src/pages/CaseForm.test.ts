import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { h, shallowReactive } from 'vue'
import CaseForm from './CaseForm.vue'
import { ApiError } from '../api'
import { CASE_SHAPE } from '../cases/kept'
import { CASE_WORDS } from '../cases/outcome'
import { CASES as WORDS } from '../cases/page'
import { LEFT_BY, PORT_NUMBER } from '../cases/testing'
import { drawn, keepsItsEdits, leaves, line, opensPage, pressed, push, replace, route, save, typeIn } from '../drafts/testing'
import { read, write } from '../drafts/store'
import { boxes, button, buttons, choose, configuredAt, control, DELETE_UNANSWERED, labelled, mountsApps, settleTimers, typeNoNumber, words, AnchorStub } from '../testing'
import { portedNode } from '../graph/testing'
import { submitting } from './testing'

const { get, put, post, remove } = vi.hoisted(() => ({ get: vi.fn(), put: vi.fn(), post: vi.fn(), remove: vi.fn() }))

vi.mock('../api', async (original) => ({ ...(await original<typeof import('../api')>()), get, put, post, remove }))
vi.mock('vue-router', async () => (await import('../drafts/testing')).routerStub)

const CASES = {
  set: { runs: 1, groups: { g: { kind: 'safety', threshold: 0.9 } }, cases: [{ id: 'one', group: 'g', turns: ['Hi'], checks: [{ use: 'left_by', node: 'ask', port: 'yes' }], good: ['a'], bad: ['b'] }] },
  stamp: 's',
  problems: [],
  checks: [LEFT_BY],
  judge_fields: [],
  changes: [],
  can_change: true,
  active: null,
}
const FLOW = { flow: { slug: 'f', name: 'F', active_version: null, latest_version: { id: 1, number: 1 } } }
const VERSION = { version: { id: 1, graph: { nodes: [portedNode('ask', 'agent', ['yes', 'no']), portedNode('done', 'output', [])], edges: [] } } }

let cases: unknown

beforeEach(() => {
  configuredAt()
  cases = CASES
  get.mockReset().mockImplementation(async (path: string) => (path.endsWith('/cases') ? cases : path === 'versions/1' ? VERSION : FLOW))
  put.mockReset().mockResolvedValue({ saved: true, stamp: 'b' })
  post.mockReset()
  route.query = {}
  replace.mockClear()
})

const { mount } = mountsApps()

async function opened(): Promise<HTMLElement> {
  const { root } = mount({ render: () => h(CaseForm, { slug: 'f', id: 'one' }) }, { tag: 'main', before: (app) => app.component('RouterLink', AnchorStub) })
  await settleTimers()

  return root
}
const chooseAfterTimers = async (element: HTMLSelectElement, value: string): Promise<void> => {
  element.value = value
  element.dispatchEvent(new Event('change'))
  await settleTimers()
}
const saveAfterTimers = (root: HTMLElement): Promise<void> => submitting(() => root.querySelector('form')!, settleTimers)()

describe('CaseForm: a check that waits', () => {
  // Fails without: Try starting nothing while a check waits for its port, saying that it is held, and moving the focus to it.
  it('tries nothing while a check waits for its port, and takes the person to it', async () => {
    const root = await opened()
    expect(button(root, WORDS.try).hasAttribute('aria-disabled')).toBe(false)

    await chooseAfterTimers(control<HTMLSelectElement>(root, 'Node'), 'done')
    await chooseAfterTimers(control<HTMLSelectElement>(root, 'Node'), 'ask')
    expect(button(root, WORDS.try).getAttribute('aria-disabled')).toBe('true')
    button(root, WORDS.try).click()
    await settleTimers()

    expect(post).not.toHaveBeenCalled()
    expect(document.activeElement).toBe(control<HTMLSelectElement>(root, 'Port'))
  })

  // Fails without: a case whose left_by port was emptied is sent to the server, or Save takes the person to a field refused last time that stands before the port.
  it('sends nothing on Save while a check waits for its port, and sends once a port is chosen', async () => {
    const root = await opened()
    put.mockRejectedValueOnce(new ApiError(422, null, { problems: { id: ['Taken.'] } }))
    await saveAfterTimers(root)
    expect(control(root, WORDS.id).getAttribute('aria-invalid')).toBe('true')
    put.mockClear()

    await chooseAfterTimers(control<HTMLSelectElement>(root, 'Node'), 'done')
    await chooseAfterTimers(control<HTMLSelectElement>(root, 'Node'), 'ask')
    await saveAfterTimers(root)
    expect(put).not.toHaveBeenCalled()
    expect(document.activeElement).toBe(control<HTMLSelectElement>(root, 'Port'))

    await chooseAfterTimers(control<HTMLSelectElement>(root, 'Port'), 'no')
    await saveAfterTimers(root)
    expect(put).toHaveBeenCalledTimes(1)
  })

  // Fails without: the save button given the focus where what waits is a port shown as stored, which has no control to mark.
  it('takes the person to Save on Try where a check waits and no field is marked', async () => {
    cases = { ...CASES, checks: [LEFT_BY, PORT_NUMBER], set: { ...CASES.set, cases: [{ ...CASES.set.cases[0], checks: [{ use: 'port_number', port: 5 }] }] } }
    const root = await opened()

    await chooseAfterTimers(control<HTMLSelectElement>(root, WORDS.checkLabel), 'left_by')
    await chooseAfterTimers(control<HTMLSelectElement>(root, 'Node'), 'ask')
    expect(root.querySelector('[aria-invalid="true"]')).toBeNull()
    button(root, WORDS.try).click()
    await settleTimers()

    expect(post).not.toHaveBeenCalled()
    expect(document.activeElement).toBe(root.querySelector('button[type="submit"]'))
  })
})

const LENGTH = { name: 'length', requires: ['most'], validates: true, fields: [{ key: 'most', label: 'Most', kind: 'number' }] }
const ORDER = { name: 'order', type: 'string', required: true }
const COUNT = { name: 'count', type: 'integer' }
const STORED = { id: 'one', group: 'g', turns: [{ order: 'A-1', count: 2 }], checks: [{ use: 'length', most: 9 }], good: ['a'], bad: ['b'] }
const answer = (over: object = {}, one: object = {}, fields: object[] = [ORDER, COUNT]) => ({
  ...CASES,
  set: { ...CASES.set, cases: [{ ...STORED, ...one }] },
  stamp: 'a',
  checks: [LENGTH],
  takes: { fields, version: 1 },
  ...over,
})
const idBox = (root: HTMLElement) => labelled(root, WORDS.id)[0]

describe('a stored case keeps its edits', () => {
  const open = opensPage(CaseForm, { slug: 'f', id: 'one' })

  beforeEach(() => {
    cases = answer()
  })

  keepsItsEdits({
    place: 'case',
    id: 'f/one',
    shape: CASE_SHAPE,
    open,
    box: idBox,
    sends: put,
    savedSince: () => (cases = answer({ stamp: 'b' }, { good: ['anew'] })),
    boxed: { heading: 'The case was not saved', unanswered: "No answer came: the case may have been saved. Look at the flow's cases before saving it again." },
    denied: () => (cases = answer({ can_change: false })),
    question: WORDS.leaveCase,
    unformed: true,
    since: "This flow's cases have",
    numberBox: (root) => control(root, 'Most'),
    gone: { now: () => (cases = answer({ set: { ...CASES.set, cases: [] } })), says: WORDS.noCase('one') },
  })

  // Fails without: one who may change the case told that they may not, because the stored set cannot be read.
  it('says nothing of the edits while the stored set cannot be read, and offers them once it can', async () => {
    await typeIn(idBox(await open())!, 'other')
    await vi.advanceTimersByTimeAsync(2000)
    cases = answer({ problems: ['The set holds no group.'] })

    const unread = await open()
    expect(line(unread)).toBeNull()
    expect(unread.textContent).toContain('The set holds no group.')
    expect(read('case', 'f/one')).not.toBeNull()

    cases = answer()
    expect(line(await open())).toContain('Continue')
  })

  // Fails without: the form is drawn, and can be typed in, before the line is answered.
  it('shows the case to be read while its line waits', async () => {
    await typeIn(idBox(await open())!, 'other')
    await vi.advanceTimersByTimeAsync(2000)

    const root = await open()

    expect(root.querySelector('form')).toBeNull()
    expect(root.textContent).toContain('A-1')
  })

  // Fails without: a case left for another while it was saved goes on being called unsaved, or takes the other's draft with it.
  it('removes the draft of a case left for another while it was saved, and keeps the other\'s', async () => {
    cases = answer({ set: { ...CASES.set, cases: [STORED, { ...STORED, id: 'two' }] } })
    const props = shallowReactive<Record<string, unknown>>({ slug: 'f', id: 'one' })
    const root = await opensPage(CaseForm, props)()
    await typeIn(idBox(root)!, 'other')
    let answered!: (saved: object) => void
    put.mockReturnValueOnce(new Promise((resolve) => (answered = resolve)))
    root.querySelector('form')!.dispatchEvent(new Event('submit', { cancelable: true }))

    props.id = 'two'
    await vi.advanceTimersByTimeAsync(20)
    await typeIn(idBox(root)!, 'other')
    await vi.advanceTimersByTimeAsync(2000)
    expect(read('case', 'f/one')).not.toBeNull()
    answered({ saved: true, stamp: 'c' })
    await vi.advanceTimersByTimeAsync(20)

    expect(read('case', 'f/one')).toBeNull()
    expect(read('case', 'f/two')).not.toBeNull()
  })

  // Fails without: a delete that got no answer said not to have been made, by its words or by the heading of the box.
  it('says that a delete without an answer may have been made, and that the cases were changed since, with no heading', async () => {
    vi.spyOn(window, 'confirm').mockReturnValue(true)
    const root = await open()
    remove.mockRejectedValueOnce(new ApiError(403)).mockRejectedValueOnce(new TypeError('Failed to fetch')).mockRejectedValueOnce(new ApiError(409))

    await pressed(root, WORDS.delete)
    expect(root.querySelector('[role="alert"] h2')?.textContent).toBe(WORDS.notDeleted)

    await pressed(root, WORDS.delete)
    expect(words(root.querySelector('[role="alert"]'))).toBe(DELETE_UNANSWERED)

    await pressed(root, WORDS.delete)
    expect(words(root.querySelector('[role="alert"]'))).toBe(`${CASE_WORDS.stale}${WORDS.readAgain}`)
  })

  // Fails without: the page asks whether to leave edits of a case the person has just deleted.
  it('goes on after a delete with no question of leaving, though its edits are not kept', async () => {
    configuredAt('/plexus', null)
    remove.mockResolvedValue({ deleted: true })
    const confirm = vi.spyOn(window, 'confirm').mockReturnValue(true)
    const root = await open()
    await typeIn(idBox(root)!, 'other')

    await pressed(root, WORDS.delete)
    leaves.forEach((leave) => leave())

    expect(push).toHaveBeenCalledTimes(1)
    expect(confirm).toHaveBeenCalledTimes(1)
  })

  // Fails without: a field typed in is dropped without a word because the newest version no longer names it.
  it('names under the turn what was typed in a field the newest version no longer names, and sends it', async () => {
    await typeIn(boxes(await open()).find((box) => box.value === '2')!, '7')
    await vi.advanceTimersByTimeAsync(2000)
    cases = answer({}, {}, [ORDER])

    const root = await open()
    await pressed(root, 'Continue')

    expect(root.textContent).toMatch(/also given\s+count/)
    await save(root)
    expect(put.mock.calls[0]![1]).toMatchObject({ case: { turns: [{ order: 'A-1', count: 7 }] } })
  })
})

describe('a check whose number is at fault', () => {
  // Fails without: the faults of the check before let go as another is chosen, so nothing that is no longer on the page holds the save.
  it('lets the save go as another check is chosen in its place', async () => {
    cases = answer({ checks: [LENGTH, { ...LENGTH, name: 'other' }] })
    const root = await opened()
    await typeNoNumber(control(root, 'Most'))
    await saveAfterTimers(root)
    expect(put).not.toHaveBeenCalled()

    await choose(control(root, WORDS.checkLabel), 'other')
    await saveAfterTimers(root)
    expect(put.mock.calls[0]![1]).toMatchObject({ case: { checks: [{ use: 'other', most: 9 }] } })
  })
})

describe('a text of a check whose field is gone', () => {
  const open = opensPage(CaseForm, { slug: 'f', id: 'one' })
  const checks = [{ use: 'length', most: 9 }, { use: 'length', most: 8 }]
  const texts = (): unknown => (read('case', 'f/one')?.held as { unsent: unknown } | undefined)?.unsent

  beforeEach(() => {
    vi.useFakeTimers()
    localStorage.clear()
    configuredAt('/plexus', 'anna')
  })

  afterEach(() => {
    vi.useRealTimers()
    localStorage.clear()
  })

  /** Two checks left with a text in a field each, opened and continued once their kind names that field no more. */
  async function continued(): Promise<HTMLElement> {
    cases = answer({ checks: [{ ...LENGTH, fields: [...LENGTH.fields, { key: 'within', label: 'Within', kind: 'duration' }] }, LEFT_BY] }, { checks })
    const [first, second] = labelled(await open(), 'Within')
    await typeIn(first!, '1.5')
    await typeIn(second!, '2.5')
    await vi.advanceTimersByTimeAsync(2000)
    cases = answer({ checks: [LENGTH, LEFT_BY] }, { checks })
    const root = await open()
    await pressed(root, 'Continue')

    return root
  }

  const removes = (root: HTMLElement): HTMLElement[] => [1, 2].flatMap((check) => buttons(root, `Remove the text typed for "within" in check ${check}`))

  // Fails without: the text listed under its own check, its "Remove" saying which check, the save and the try held by it, and the focus taken to its "Remove".
  it('stands in its check, and holds the save and the try until it is removed', async () => {
    const root = await continued()
    expect(root.textContent).toContain('This check no longer has the field "within". You had typed:1.5 minute')

    for (const at of [0, 0]) {
      await pressed(root, WORDS.try)
      expect(document.activeElement).toBe(removes(root)[at])
      removes(root)[at]!.click()
      await drawn()
    }

    expect(post).not.toHaveBeenCalled()
    await save(root)
    expect(put).toHaveBeenCalledOnce()
  })

  // Fails without: the text's place following its check as the one above goes, and its end as another check is chosen in the row.
  it('moves up with its check, and goes with it as another is chosen', async () => {
    const root = await continued()

    button(root, WORDS.removeCheck(1, 'length')).click()
    await vi.advanceTimersByTimeAsync(2000)
    expect(root.textContent).toContain('You had typed:2.5 minute')
    expect(root.textContent).not.toContain('1.5 minute')
    expect(texts()).toEqual([['checks-0--field-within', '["2.5","minute"]']])

    const kind = control<HTMLSelectElement>(root, WORDS.checkLabel)
    kind.value = 'left_by'
    kind.dispatchEvent(new Event('change'))
    await vi.advanceTimersByTimeAsync(2000)
    expect(root.textContent).not.toContain('Kept text without a field')
    expect(texts()).toEqual([])
  })

  // Fails without: the texts of the check before ended as another is chosen, before the boxes of the new one read what is kept under their keys.
  it('goes with its check as one with a field of the same key is chosen, and so does the text of a box', async () => {
    const within = { key: 'within', label: 'Within', kind: 'number' }
    cases = answer({ checks: [LENGTH, { ...LENGTH, name: 'other', fields: [...LENGTH.fields, within] }] }, { checks: [checks[0]] })
    await typeNoNumber(control(await open(), 'Most'))
    await vi.advanceTimersByTimeAsync(2000)
    const left = read('case', 'f/one')!
    write({ ...left, held: { ...(left.held as object), unsent: [...(texts() as string[][]), ['checks-0--field-within', '900']] } })
    const root = await open()
    await pressed(root, 'Continue')
    expect(removes(root)).toHaveLength(1)
    expect(control(root, 'Most').getAttribute('aria-invalid')).toBe('true')

    await choose(control(root, WORDS.checkLabel), 'other')
    await vi.advanceTimersByTimeAsync(2000)
    expect([control(root, 'Most').value, control(root, 'Within').value]).toEqual(['9', ''])
    expect(texts()).toEqual([])

    await save(root)
    expect(put.mock.calls[0]![1]).toMatchObject({ case: { checks: [{ use: 'other', most: 9 }] } })
    expect(JSON.stringify(put.mock.calls[0]![1])).not.toContain('within')
  })
})

describe("a new case's kept edits, where its page is refused", () => {
  const open = opensPage(CaseForm, { slug: 'f' })

  beforeEach(() => {
    vi.useFakeTimers()
    localStorage.clear()
    configuredAt('/plexus', 'anna')
    cases = answer()
  })

  afterEach(() => {
    vi.useRealTimers()
    localStorage.clear()
  })

  async function leftAndRefused(refused: () => unknown): Promise<HTMLElement> {
    await typeIn(idBox(await open())!, 'mine')
    await vi.advanceTimersByTimeAsync(2000)
    refused()

    return open()
  }

  // Fails without: the edits of a new case that the person may no longer write wait for a set, and are shown nowhere.
  it.each([
    ['its read is refused', () => get.mockRejectedValue(new ApiError(403))],
    ['the flow has no set and may not be changed', () => (cases = answer({ set: null, can_change: false }))],
  ])('says they may no longer be changed, where %s', async (_how, refused) => {
    const root = await leftAndRefused(refused)

    expect(line(root)).toContain('You may no longer change it.')
    expect(root.querySelector('form')).toBeNull()
    await pressed(root, 'Show them')
    expect(line(root)).toContain('"mine"')
    expect(read('case', 'f/new')).not.toBeNull()
  })

  // Fails without: a read that failed taken for a refusal or a thing gone, or the draft lost with it.
  it.each([500, 0])('says nothing of them where the read fails (%i), and keeps them', async (status) => {
    const root = await leftAndRefused(() => get.mockRejectedValue(status === 0 ? new TypeError('offline') : new ApiError(status)))
    await vi.advanceTimersByTimeAsync(2000)

    expect(line(root)).toBeNull()
    expect(read('case', 'f/new')).not.toBeNull()
  })
})

describe('a new case keeps its edits', () => {
  beforeEach(() => {
    cases = answer()
    post.mockResolvedValue({ saved: true, stamp: 'c' })
  })

  keepsItsEdits({
    place: 'case',
    id: 'f/new',
    shape: CASE_SHAPE,
    open: opensPage(CaseForm, { slug: 'f' }),
    box: idBox,
    sends: post,
    savedSince: () => (cases = answer({ stamp: 'b' })),
    denied: () => (cases = answer({ can_change: false })),
    question: WORDS.leaveCase,
    unformed: true,
    since: null,
    gone: { now: () => get.mockRejectedValue(new ApiError(404)), says: 'There is no such thing here.' },
  })
})

/** What the run of the address did: `fetch` left by its port `error`. */
const FAILED = { node_id: 'fetch', port: 'error', failure: 'node' }
const RUN = (id: number, steps: object[]) => ({
  run: { id, started_at: '2026-12-13T12:31:00Z', version: 7, status: 'done' },
  turns: [{ order: `Asked in ${id}` }],
  earlier: [],
  answer: { text: 'Three items.' },
  approvals: {},
  subflows: {},
  steps,
})
const UNMARKED = 'Say whether the answer of run 812 is a good or a bad example.'

describe('a new case filled from a run', () => {
  const open = opensPage(CaseForm, { slug: 'f' })
  const reads = (): string[] => get.mock.calls.map(([path]) => path as string).filter((path) => path.includes('/runs/'))
  const note = (root: ParentNode): string | null => {
    const found = root.querySelector('form [role="note"]')

    return found === null ? null : words(found)
  }
  const turn = (root: ParentNode): string | undefined => [...root.querySelectorAll<HTMLInputElement | HTMLTextAreaElement>('input, textarea')].find((box) => box.value.startsWith('Asked'))?.value
  let pruned = false
  let steps: object[] = []

  beforeEach(() => {
    vi.useFakeTimers()
    localStorage.clear()
    configuredAt('/plexus', 'anna')
    cases = answer()
    pruned = false
    steps = []
    route.query = { run: '812' }
    const others = get.getMockImplementation()!
    get.mockImplementation(async (path: string) => {
      const run = /^flows\/f\/runs\/(\d+)\/case$/.exec(path)

      if (run === null) {
        return others(path)
      }

      if (pruned) {
        throw new ApiError(404)
      }

      return RUN(Number(run[1]), steps)
    })
    post.mockResolvedValue({ saved: true, stamp: 'c' })
  })

  afterEach(() => {
    vi.useRealTimers()
    vi.restoreAllMocks()
    localStorage.clear()
  })

  // Fails without: the form opens empty, or says nothing of the run that filled it.
  it('asks the run and opens the form filled from it', async () => {
    const root = await open()

    expect(reads()).toEqual(['flows/f/runs/812/case'])
    expect(note(root)).toBe('Filled from run 812 of 13 Dec 12:31, version 7. Nothing is saved until you save the case.')
    expect(turn(root)).toBe('Asked in 812')
    expect(words(root.querySelector('form'))).toContain('The answer of run 812')
  })

  // Fails without: a case is saved with the run's answer in neither list, or the person is not told which choice is owed.
  it('sends nothing on Save with neither side chosen, and a choice takes the sentence away', async () => {
    const root = await open()

    await save(root)

    expect(post).not.toHaveBeenCalled()
    expect([...root.querySelectorAll('[role="alert"] li')].map(words)).toEqual([UNMARKED])
    expect(root.querySelector('[role="alert"] li a')).toBeNull()
    expect(words(root.querySelector('form')).split(UNMARKED)).toHaveLength(3)

    await pressed(root, 'A bad example')

    expect(root.textContent).not.toContain(UNMARKED)
  })

  // Fails without: a try, which stores nothing, held by the choice.
  it('tries the checks with neither side chosen', async () => {
    const root = await open()

    await pressed(root, WORDS.try)

    expect(post).toHaveBeenCalledTimes(1)
  })

  // Fails without: the answer is left out of the case, or what the form draws of the run is sent with it.
  it('saves the answer among the examples of the chosen side', async () => {
    const root = await open()
    await pressed(root, 'A bad example')

    await save(root)

    const sent = post.mock.calls[0]![1] as { case: { bad: unknown[] } }
    expect(sent.case.bad).toEqual([{ text: 'Three items.' }])
    expect(sent.case).not.toHaveProperty('from')
  })

  // Fails without: a half-filled form of a run that is gone, or edits offered over it and put into no form.
  it('says that there is no such run, and keeps the edits for the plain address', async () => {
    await typeIn(idBox(await open())!, 'mine')
    await vi.advanceTimersByTimeAsync(2000)
    pruned = true

    const gone = await open()
    expect(words(gone)).toContain('There is no run 812 of this flow.')
    expect([gone.querySelector('form'), line(gone)]).toEqual([null, null])

    route.query = {}
    const plain = await open()
    await pressed(plain, 'Continue')

    expect(idBox(plain)!.value).toBe('mine')
    expect(note(plain)).toContain('Filled from run 812')
  })

  // Fails without: a press of the button drops the edits of a new case unasked, or puts the run into them.
  it('offers the kept edits of a new case, and shows the run when they are discarded', async () => {
    route.query = {}
    await typeIn(idBox(await open())!, 'mine')
    await vi.advanceTimersByTimeAsync(2000)
    route.query = { run: '812' }

    const continued = await open()
    expect([line(continued)?.includes('Continue'), turn(continued)]).toEqual([true, 'Asked in 812'])
    expect(continued.querySelector('button[type="submit"]')!.matches(':disabled')).toBe(true)
    await pressed(continued, 'Continue')
    expect([idBox(continued)!.value, note(continued)]).toEqual(['mine', null])

    await vi.advanceTimersByTimeAsync(2000)
    vi.spyOn(window, 'confirm').mockReturnValue(true)
    const discarded = await open()
    await pressed(discarded, 'Discard')

    expect([idBox(discarded)!.value, turn(discarded)]).toEqual(['', 'Asked in 812'])
  })

  // Fails without: a draft kept by 0.6.3 or 0.6.4 opened as it was left, with its sentence, or called an edit once nothing in it differs.
  it('goes on with a draft in the form of the versions before, and drops it once it holds no edit', async () => {
    steps = [FAILED]
    await typeIn(idBox(await open())!, 'mine')
    await vi.advanceTimersByTimeAsync(2000)
    const entry = read('case', 'f/new')!
    const { form, unsent } = entry.held as { form: { from: { answer: unknown } }; unsent: unknown }
    const from = {
      run: { id: 812, started_at: '2026-12-13T12:31:00Z', version: 7 },
      before: 0, handled: ['fetch'], none: null, answer: form.from.answer, side: null, approvals: false, subflows: false,
    }
    write({ ...entry, shape: 2, held: { form: { ...form, from }, unsent } })

    const root = await open()
    await pressed(root, 'Continue')

    expect([idBox(root)!.value, turn(root)]).toEqual(['mine', 'Asked in 812'])
    expect(note(root)).toContain('In this run the step fetch failed and the run went on by its port error.')

    await typeIn(idBox(root)!, '')
    await vi.advanceTimersByTimeAsync(2000)
    expect(read('case', 'f/new')).toBeNull()
  })

  // Fails without: the sentence of a skipped step kept with the draft, beside that of a port `error`, each once.
  it('goes on with a draft of a run that skipped a step with both its sentences', async () => {
    steps = [FAILED, { ...FAILED, node_id: 'sum', item: { loop: 'each_item', number: 7, of: 12 }, skipped: true }]
    await typeIn(idBox(await open())!, 'mine')
    await vi.advanceTimersByTimeAsync(2000)

    const root = await open()
    await pressed(root, 'Continue')

    expect([...root.querySelectorAll('form [role="note"] p > span.block')].map(words)).toEqual([
      'In this run the step fetch failed and the run went on by its port error.',
      'In this run the step sum failed at item 7 of 12 and the loop each_item skipped it.',
    ])
  })

  // Fails without: the run's data is lost on a flow whose set is not made yet.
  it('goes to the form of the set where the flow has none, with the run', async () => {
    cases = answer({ set: null })

    await open()

    expect(replace.mock.calls).toEqual([[{ name: 'case-set', params: { slug: 'f' }, query: { run: '812' } }]])
    expect(reads()).toEqual([])
  })

  // Fails without: the form of the run before stays when the address names another.
  it('begins again from another run of the address', async () => {
    const root = await open()

    route.query = { run: '813' }
    await drawn()

    expect(turn(root)).toBe('Asked in 813')
    expect(note(root)).toContain('run 813')
  })

  // Fails without: the edits typed at one run are lost, or put away unoffered, once the address names another.
  it('offers the edits typed at one run after the address names another, and Continue brings them back', async () => {
    const root = await open()
    await typeIn(idBox(root)!, 'mine')
    await vi.advanceTimersByTimeAsync(2000)

    route.query = { run: '813' }
    await drawn()
    expect([line(root)?.includes('Continue'), turn(root)]).toEqual([true, 'Asked in 813'])

    await pressed(root, 'Continue')

    expect([idBox(root)!.value, turn(root)]).toEqual(['mine', 'Asked in 812'])
  })

  // Fails without: one who may not change the set is sent to the other form, or the run is read for them.
  it.each([
    ['has a set', {}],
    ['has none', { set: null }],
  ])('reads no run and goes nowhere for one who may not change the cases, where the flow %s', async (_, over) => {
    cases = answer({ ...over, can_change: false })

    const root = await open()

    expect([replace.mock.calls, reads()]).toEqual([[], []])
    expect(words(root)).toContain(CASE_WORDS.notAllowed)
  })

  // Fails without: a form with no run in its address reads one, or gains a note.
  it('asks no run where the address names none', async () => {
    route.query = {}

    const root = await open()

    expect([reads(), note(root), turn(root)]).toEqual([[], null, undefined])
  })
})

describe('CaseForm: the column beside it', () => {
  const beside = (root: HTMLElement): string[] =>
    [...root.querySelectorAll('h2')].map((heading) => words(heading)).filter((one) => one === 'The set' || one === 'Its last changes')

  // Fails without: the set and its last changes standing beside the form of a case.
  it('holds the set and its last changes beside the form', async () => {
    const root = await opened()

    expect(root.querySelector('form')).not.toBeNull()
    expect(beside(root)).toEqual(['The set', 'Its last changes'])
    expect(root.querySelector('form')!.textContent).not.toContain('Its last changes')
  })

  // Fails without: the same column beside a case that one who may not change it only reads.
  it('holds the same beside a case that is only read', async () => {
    cases = { ...CASES, can_change: false }
    const root = await opened()

    expect(root.querySelector('form')).toBeNull()
    expect(beside(root)).toEqual(['The set', 'Its last changes'])
  })

  // Fails without: a column drawn beside the sentence that stands in the place of a new case's form.
  it('has no column for a new case of a flow with no set', async () => {
    cases = { ...CASES, set: null }
    const { root } = mount({ render: () => h(CaseForm, { slug: 'f' }) }, { tag: 'main', before: (app) => app.component('RouterLink', AnchorStub) })
    await settleTimers()

    expect(root.textContent).toContain(WORDS.noSetYet)
    expect(beside(root)).toEqual([])
  })
})

describe("a new case's kept edits, and the column beside it", () => {
  const open = opensPage(CaseForm, { slug: 'f' })

  beforeEach(() => {
    vi.useFakeTimers()
    localStorage.clear()
    configuredAt('/plexus', 'anna')
    cases = answer()
  })

  afterEach(() => {
    vi.useRealTimers()
    localStorage.clear()
  })

  // Fails without: a column drawn beside the lone line of the kept edits of a new case.
  it('draws no column while the kept edits wait for an answer', async () => {
    await typeIn(idBox(await open())!, 'mine')
    await vi.advanceTimersByTimeAsync(2000)

    const again = await open()

    expect(line(again)).toContain('Continue')
    expect([...again.querySelectorAll('h2')].map((heading) => words(heading))).not.toContain('Its last changes')
  })
})
