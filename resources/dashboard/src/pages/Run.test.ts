import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { h, ref } from 'vue'
import { createMemoryHistory, createRouter } from 'vue-router'
import { sevenRuns } from '../chain/fixture'
import { FAILED_AT_SEVEN, itemRows, lastAtWork, loopDone, numbered, SKIPPED_ONE } from '../runs/fixture'
import { mountsApps, setVisible } from '../testing'
import { resetWaitCount } from '../runs/waitCount'
import { ApiError, UnreadAnswer } from '../api'
import { STEP_MS } from '../runs/inOrder'
import { FAST_FOR_MS, FAST_POLL_MS } from '../runs'
import type { GoOnDetail } from '../runs/goingOn'
import type { RunAnswer, RunChain, RunStep } from '../types'
import Run from './Run.vue'

const { get, post } = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn() }))

/** The `failed` ids the map was handed at each drawing of the page. */
const marked = vi.hoisted(() => [] as string[][])
/** What the map was handed to say of the nodes, at each drawing of the page. */
const counted = vi.hoisted(() => [] as [string, number | string][][])
/** The graph the map reads and hands to the page; none where null. */
const mapped = vi.hoisted(() => ({ graph: null as null | { nodes: { id: string }[]; edges: never[] } }))

vi.mock('../components/GraphMap.vue', async () => {
  const { defineComponent, h } = await import('vue')

  return {
    default: defineComponent({
      emits: ['read'],
      props: { versionId: { type: Number, default: 0 }, failed: { type: Set, default: undefined }, visits: { type: Map, default: undefined } },
      setup: (props, { emit }) => {
        if (mapped.graph !== null) {
          emit('read', props.versionId, mapped.graph)
        }

        return () => {
          marked.push([...((props.failed ?? new Set()) as Set<string>)])
          counted.push([...((props.visits ?? new Map()) as Map<string, number | string>)])

          return h('div')
        }
      },
    }),
  }
})

vi.mock('../api', async (original) => ({ ...(await original<typeof import('../api')>()), get, post }))

const { mount } = mountsApps()

/** Run 5122, done, as a read answers with it. */
const answerOf = (chain?: RunChain | null, over: Partial<RunAnswer['run']> = {}): RunAnswer => ({
  run: {
    id: 5122, status: 'done', failure: null, flow: { slug: 'paid-order-thanks', name: 'Paid order, thanks' }, version: { id: 9, number: 2, hash: '4be19c07' },
    triggered_by: 'flow', caller: 'flow:order-follow-up', started_at: '2026-12-13T10:42:02Z', finished_at: '2026-12-13T10:42:03Z', duration_ms: 1840, cost_usd: '0.002700',
    asked: 'Order 17', answered: 'Thanks', ended_at: 'end', called_model: true, expired: false, failed_steps: 0, input: { text: 'Order 17' }, output: { text: 'Thanks' }, error: null, fixed: null,
    tag: null, thread_id: null, thread: null, evaluation: null, steps: [], queued_at: '2026-12-13T10:42:02Z', expires_at: null, expired_error: null, awaited_by: null, ...over,
  },
  chain,
})

const id = ref('5122')
let root: HTMLElement
let answer: RunAnswer

const settled = () => vi.advanceTimersByTimeAsync(0)
const tenSeconds = () => vi.advanceTimersByTimeAsync(10_000)
const reads = (of = 5122) => get.mock.calls.filter(([path]) => path === `runs/${of}`).length
/** A going on after the row `after_step`. */
const halt = (after_step: number, went_on_at = '2026-12-13T14:05:00Z') => ({ failure: 'provider', halted_at: '2026-12-13T12:31:00Z', went_on_at, after_step })
/** The rows of the steps' table, each by its first cell: a step's number, the head of an item, or what a divider says. */
const rows = () => [...root.querySelectorAll('table > tbody > tr:first-child > td:first-child')].map((cell) => cell.textContent!.trim())

async function opened(chain?: RunChain | null, over: Partial<RunAnswer['run']> = {}, can?: RunAnswer['can']): Promise<void> {
  answer = { ...answerOf(chain, over), ...(can === undefined ? {} : { can }) }
  // The graph's version is never answered: its drawing is not looked at here.
  get.mockImplementation((path: string) => (path === `runs/${answer.run.id}` ? Promise.resolve(JSON.parse(JSON.stringify(answer))) : new Promise(() => {})))
  const routes = [['/', 'home'], ['/runs', 'runs'], ['/runs/:id', 'run'], ['/flows/:slug/versions', 'versions'], ['/flows/:slug/versions/:number', 'canvas'], ['/flows/:slug/cases/new', 'case-new']]
  const router = createRouter({ history: createMemoryHistory(), routes: routes.map(([path, name]) => ({ path: path!, name: name!, component: { render: () => null } })) })
  ;({ root } = mount({ render: () => h(Run, { id: id.value }) }, { tag: 'main', attach: 'replace', before: (app) => app.use(router) }))
  await settled()
}

beforeEach(() => {
  vi.useFakeTimers({ now: new Date('2026-12-13T14:20:00Z') })
  get.mockReset()
  post.mockReset()
  id.value = '5122'
})

afterEach(() => {
  setVisible('visible')
  vi.useRealTimers()
})

describe("a run's chain on its page", () => {
  // Fails without: the line under the facts and the box between what was answered and the route.
  it('stands after what was answered and before the route', async () => {
    await opened(sevenRuns())

    expect(root.querySelector('nav[aria-label="Its chain"]')!.textContent).toContain('Started by Run 5120, which began its chain.')
    expect([...root.querySelectorAll('h2')].map((heading) => heading.textContent).slice(1, 4)).toEqual(['Answered at end', 'Its chain', 'The route on the graph'])
  })

  // Fails without: the run that waits for this one handed to the line under the facts.
  it('says that the run which started this one waits for it', async () => {
    await opened(sevenRuns(), { awaited_by: 5120 })

    expect(root.querySelector('nav[aria-label="Its chain"]')!.textContent).toContain('Started by Run 5120, which began its chain and waits for this run.')
  })

  // Fails without: the run that waits for this one handed to the box of a waiting run.
  it('says in the box of its wait how the run that waits for it goes on', async () => {
    const waits = [{
      id: 7, node_id: 'review', kind: 'person', round: 1, rounds: 3, question: 'Send it?', shown: null, due_at: '2026-12-15T12:10:00Z', answer: null, note: null,
      answered_by: null, answered_at: null, resumed_at: null, step: 2, waiting_since: '2026-12-13T12:10:00Z', run: null,
    }]
    await opened(null, { status: 'waiting', finished_at: null, awaited_by: 5120, waits })

    expect(root.textContent).toContain('When this run ends, run 5120 goes on: by out when it ended done')
  })

  // Fails without: the chain asked for before its line, its box and its reads: null of a run in none, absent from an older application's answer.
  it.each([['of a run in no chain', null], ['where the answer has no chain', undefined]])('is not there %s', async (_, chain) => {
    await opened(chain)
    await tenSeconds()

    expect(root.textContent).not.toContain('Its chain')
    expect(root.querySelector('nav[aria-label="Its chain"]')).toBeNull()
    expect(reads()).toBe(1)
  })

  // Fails without: the reads of an ended run whose chain goes on, and the one read more after the chain is first found ended.
  it('is read until it ends, and once more', async () => {
    await opened(sevenRuns())
    await vi.advanceTimersByTimeAsync(FAST_POLL_MS)
    expect(reads()).toBe(2)

    answer = answerOf(sevenRuns({ unended: null }))
    await vi.advanceTimersByTimeAsync(FAST_POLL_MS)
    expect(reads()).toBe(3)

    await tenSeconds()
    await tenSeconds()
    await tenSeconds()
    expect(reads()).toBe(4)
  })

  // Fails without: the one more read after a run in no chain ends, which finds the runs that its end started.
  it('is found by one more read after the end of a run that was in none', async () => {
    await opened(null, { status: 'running', finished_at: null, duration_ms: null, ended_at: null })
    answer = answerOf(null)
    await vi.advanceTimersByTimeAsync(2000)
    expect(reads()).toBe(2)

    answer = answerOf(sevenRuns({ unended: null }))
    await tenSeconds()
    expect(root.querySelector('nav[aria-label="Its chain"]')).not.toBeNull()

    await tenSeconds()
    await tenSeconds()
    expect(reads()).toBe(3)
  })

  // Fails without: the one more read of a page opened between a run's end and the start of the runs it starts, by the server's times.
  it.each([['once more', 'under a minute', '2026-12-13T10:43:05Z', 2], ['no more', 'a minute', '2026-12-13T10:43:06Z', 1]])('is read %s after arrival when a run of it ended %s before', async (_, _before, read_at, times) => {
    await opened(sevenRuns({ unended: null, read_at }))
    await tenSeconds()
    await tenSeconds()

    expect(reads()).toBe(times)
  })

  // Fails without: the same run asked for on both sides of its end: the page of a run is kept when a link leads to another.
  it('is not read again for the end of another run', async () => {
    await opened(sevenRuns())
    answer = answerOf(null, { id: 5300 })
    id.value = '5300'
    await settled()
    await tenSeconds()

    expect(reads(5300)).toBe(1)
  })

  // Fails without: a hidden tab that leaves a chain alone while it waits for a person or a time.
  it('is not read in a hidden tab while the chain waits', async () => {
    await opened(sevenRuns({ unended: 'waiting' }))
    setVisible('hidden')
    await tenSeconds()
    expect(reads()).toBe(1)

    setVisible('visible')
    await settled()
    expect(reads()).toBe(2)
  })

  /** Where the bar of the run at work ends, in percent of the axis. */
  function barEnd(): number {
    const { left, width } = root.querySelectorAll<HTMLElement>('li')[5]!.querySelector<HTMLElement>('[data-part="track"] > span')!.style

    return parseFloat(left) + parseFloat(width)
  }

  // Fails without: the chain's clock counted from when its reading came while the steps after it are held.
  it('does not go back while the steps of a newer reading are shown one by one', async () => {
    const playing = { status: 'running', finished_at: null, duration_ms: null, ended_at: null } as const
    const steps = numbered(Array.from({ length: 4 }, () => ({ ...itemRows(1, 1)[1]!, item: undefined })))
    await opened(sevenRuns(), { ...playing, steps: steps.slice(0, 1) })
    // The next reading is long in coming, and the clock counts on meanwhile.
    let answered = (_: RunAnswer): void => {}
    get.mockImplementation(() => new Promise<RunAnswer>((done) => (answered = done)))
    await vi.advanceTimersByTimeAsync(5000)
    const ends = [barEnd()]

    answered(answerOf(sevenRuns({ read_at: new Date(Date.parse(sevenRuns().read_at!) + 5000).toISOString() }), { ...playing, steps }))
    for (let shown = 0; shown < 3; shown++) {
      await vi.advanceTimersByTimeAsync(shown === 0 ? 0 : STEP_MS)
      ends.push(barEnd())
    }

    // The same place on the axis as before the reading came, and on from there.
    expect(ends[1]).toBeCloseTo(ends[0]!, 0)
    expect(ends).toEqual([...ends].sort((a, b) => a - b))
  })

  // Fails without: the bar of a run at work growing by the server's clock between two reads.
  it('goes on growing between two reads', async () => {
    await opened(sevenRuns())
    expect(barEnd()).toBeCloseTo(95)

    // No further read is answered: the count between two reads is what is looked at.
    get.mockImplementation(() => new Promise(() => {}))
    await vi.advanceTimersByTimeAsync(5000)
    // 12.6 s of the axis's 15 s.
    expect(barEnd()).toBeCloseTo(84)
  })

  // Fails without: the floor under the count, by which a computer's clock set back takes nothing from the server's time.
  it('does not go back with the clock of the computer', async () => {
    await opened(sevenRuns())
    vi.setSystemTime(new Date('2026-12-13T14:19:55Z'))
    await vi.advanceTimersByTimeAsync(1000)

    expect(barEnd()).toBeCloseTo(95)
  })
})

describe('a run that plays, on its page', () => {
  const steps = (count: number) => numbered(Array.from({ length: count }, () => ({ ...itemRows(1, 1)[1]!, item: undefined })))
  const line = () => root.querySelector('[role="status"][aria-label="The run\'s status"]')!.textContent

  // Fails without: the count of the nodes visited held back with the steps that are held.
  it('counts the nodes visited of the reading before while steps are held', async () => {
    const named = steps(3).map((step, i) => ({ ...step, node_id: `n${i}` }))
    mapped.graph = { nodes: named.map((step) => ({ id: step.node_id })), edges: [] }
    await opened(null, { status: 'running', finished_at: null, duration_ms: null, ended_at: null, output: null, steps: named.slice(0, 1) })
    answer = answerOf(null, { steps: named })
    await vi.advanceTimersByTimeAsync(FAST_POLL_MS)
    expect(root.textContent).toContain('1 of 3 nodes were visited.')

    await vi.advanceTimersByTimeAsync(2 * STEP_MS)
    expect(root.textContent).toContain('3 of 3 nodes were visited.')
    mapped.graph = null
  })

  // Fails without: the page drawn from the steps shown in order, the run's end said after the last of them.
  it('shows the new steps one after another and the end after the last', async () => {
    await opened(null, { status: 'running', finished_at: null, duration_ms: null, ended_at: null, output: null, steps: steps(1) })
    answer = answerOf(null, { steps: steps(4), output: { text: 'Sent.' } })
    await vi.advanceTimersByTimeAsync(FAST_POLL_MS)

    expect(rows()).toHaveLength(2)
    expect(root.textContent).toContain('Running')
    expect(line()).toBe('')

    await vi.advanceTimersByTimeAsync(2 * STEP_MS)
    expect(rows()).toHaveLength(4)
    expect(root.textContent).toContain('Sent.')
    expect(line()).toBe('Run 5122 is now Done.')
  })

  // Fails without: the focus brought to the next round's box, and a screen reader told of it, once its steps are shown.
  it('goes to the next round of a wait once the steps before it are shown', async () => {
    const asks = (round: number, answered: boolean) => ({
      id: round, node_id: 'review', kind: 'person', round, rounds: 3, question: 'Send it?', shown: null, due_at: null, answer: answered ? 'no' : null, note: null,
      answered_by: null, answered_at: answered ? '2026-12-13T12:20:00Z' : null, resumed_at: answered ? '2026-12-13T12:20:00Z' : null, step: round * 2, waiting_since: '2026-12-13T12:10:00Z', run: null,
    })
    const waiting = { status: 'waiting', finished_at: null, duration_ms: null, ended_at: null, output: null }
    const box = () => [...root.querySelectorAll<HTMLElement>('h2')].find((heading) => heading.textContent!.includes('Waiting for a person'))
    await opened(null, { ...waiting, steps: steps(2), waits: [asks(1, false)] }, { approve: true })
    root.querySelector('textarea')!.focus()

    answer = { ...answerOf(null, { ...waiting, steps: steps(4), waits: [asks(1, true), asks(2, false)] }), can: { approve: true } }
    await tenSeconds()
    expect([rows().length, box(), line()]).toEqual([3, undefined, ''])
    expect(document.activeElement).toBe(root.querySelector('h1'))

    await vi.advanceTimersByTimeAsync(STEP_MS)
    expect(box()).toBeDefined()
    expect(document.activeElement).toBe(box())
    expect(line()).toBe('Now waiting: step 4, review, for a person.')
  })
})

describe("a step's two values, on its page", () => {
  const given = (input: unknown) => numbered([{ ...itemRows(1, 1)[1]!, input }])
  const panel = () => root.querySelector('section[aria-labelledby="step-heading"]')!

  // Fails without: a step's two boxes drawn by the viewer, with the built sentence where nothing is recorded.
  it('shows what was given by the viewer, and says where nothing is recorded', async () => {
    await opened(null, { steps: given({ order: 'A1' }) })

    expect(panel().querySelector('[role="radiogroup"]')!.getAttribute('aria-label')).toBe('What the node was given, shown as')
    expect(panel().textContent).toContain('Nothing recorded.')
    expect(panel().querySelector('[aria-label="Copy, What it returned"]')).toBeNull()
  })

  // Fails without: a viewer of its own for each step's value, so a fold opened on one step is closed on the next.
  it('folds the values of another step anew', async () => {
    const long = Array.from({ length: 26 }, (_, at) => `line ${at}`).join('\n')
    const rows = itemRows(1, 2).slice(1)
    await opened(null, { steps: numbered(rows.map((step) => ({ ...step, input: long, output: long }))) })
    const open = () => [...panel().querySelectorAll('button[aria-expanded="true"]')]

    for (const button of [...panel().querySelectorAll<HTMLButtonElement>('button[aria-expanded="false"]')]) {
      button.click()
    }
    await settled()
    expect(open()).toHaveLength(2)

    ;[...root.querySelectorAll<HTMLButtonElement>('table button')].find((button) => button.textContent!.includes('translate'))!.click()
    await settled()

    expect(panel().querySelector('h2')!.textContent).toContain('translate')
    expect(open()).toHaveLength(0)
  })

  // Fails without: the sentence in place of a value that was not recorded, with no bar over it.
  it('says nothing was recorded of a step with no value, with no "Copy"', async () => {
    await opened(null, { steps: given(null) })

    expect(panel().textContent!.split('Nothing recorded.')).toHaveLength(3)
    expect(panel().textContent).not.toContain('Copy')
  })
})

describe('a step that called a run, on its page', () => {
  const called = { id: 5401, stored: true, flow: { slug: 'order-checker', name: 'Order checker' }, version: 4, status: 'done', failure: null, duration_ms: 1840, cost_usd: 0.0042, wait: null }
  const step: RunStep = {
    sequence: 1, node_id: 'check', type: 'subflow', port: 'out', duration_ms: 12, cost_usd: null, provider: null, model: null, input_tokens: 0, output_tokens: 0, cache_read_tokens: 0, cache_write_tokens: 0,
    input: { input: {} }, output: { run: 5401, output: {} }, error: null, failure: null, loaded_skills: [], called, said: false,
  }
  const row = () => root.querySelector('tbody tr')!

  // Fails without: the link under the node's button and outside it, the run named under USD, and the sentence in the step's panel.
  it('leads to the called run from its row and its panel, and says where the cost is', async () => {
    await opened(null, { steps: [step] })

    const link = row().querySelector('a')!
    expect(link.textContent).toBe('Run 5401 of Order checker')
    expect(link.getAttribute('href')).toBe('/runs/5401')
    expect(link.closest('button')).toBeNull()
    expect(row().lastElementChild!.textContent).toBe('in run 5401')
    expect(root.querySelector('[aria-labelledby="step-heading"] a[href="/runs/5401"]')!.parentElement!.textContent).toContain("it is not in this run's 0.00270 USD.")
  })

  // Fails without: no link drawn to the page of a run that is gone.
  it('leads nowhere where the called run is no longer stored', async () => {
    await opened(null, { steps: [{ ...step, called: { ...called, stored: false, flow: null, version: null, status: null, duration_ms: null, cost_usd: null } }] })

    expect(root.querySelector('a[href="/runs/5401"]')).toBeNull()
    expect(root.textContent).toContain('It called run 5401, which is no longer stored.')
  })
})

describe('a run in which a step failed, on its page', () => {
  const step = (sequence: number, node_id: string, over: Partial<RunStep> = {}): RunStep => ({
    sequence, node_id, type: 'agent', port: 'out', duration_ms: 12, cost_usd: null, provider: null, model: null, input_tokens: 0, output_tokens: 0, cache_read_tokens: 0, cache_write_tokens: 0,
    input: null, output: null, error: null, failure: null, loaded_skills: [], called: null, said: false, tried_again: null, ...over,
  })
  const failure = { failure: 'provider', error: 'A\\B\\AgentFailed: The provider answered 529.' }
  const tried = (number: number) => ({ ...failure, port: null, tried_again: { number, of: 3 } })
  const handled = [step(1, 'summarize', tried(2)), step(2, 'summarize', tried(3)), step(3, 'summarize', { ...failure, port: 'error' }), step(4, 'summarize', { ...failure, port: 'error' })]
  const asked = () => root.querySelector('section[aria-label="What was asked and what was answered"]')!

  // Fails without: the sentence above what was asked, once for each step, and none for a run that ended failed.
  it('says which step failed and that the run went on', async () => {
    await opened(null, { failed_steps: 2, steps: handled })

    expect(asked().previousElementSibling!.textContent).toBe('The step summarize failed and the run went on by its port error.')

    id.value = '5300'
    answer = answerOf(null, { id: 5300, status: 'failed', failure: 'node', steps: handled })
    await settled()

    expect(root.textContent).not.toContain('the run went on by its port')
  })

  // Fails without: the sentence read from the steps whatever the run's status, a failed one alone left out.
  it('says of a waiting run too that it went on from the failed step', async () => {
    await opened(null, { status: 'waiting', finished_at: null, steps: handled })

    expect(root.textContent).toContain('The step summarize failed and the run went on by its port error.')
  })

  // Fails without: the full stop written after a reason that ends in none, before the try that followed.
  it('ends a reason with a full stop before it says which try followed', async () => {
    await opened(null, { steps: [step(1, 'summarize', { ...tried(2), error: 'RuntimeException: no' })] })

    expect(root.querySelector('tbody tr:nth-child(2)')!.textContent!.trim()).toBe("Failed: the model's provider. no. Tried again, try 2 of 3.")
  })

  // Fails without: the stored error without its class in the failed row, and the try that followed after it.
  it('says of each failed try what went wrong and which try followed', async () => {
    await opened(null, { steps: handled.slice(0, 3) })

    const rows = [...root.querySelectorAll('tbody tr:nth-child(2)')].map((row) => row.textContent!.trim())
    const said = "Failed: the model's provider. The provider answered 529."
    expect(rows).toEqual([`${said} Tried again, try 2 of 3.`, `${said} Tried again, try 3 of 3.`, said])
  })

  // Fails without: the reason cut in the row, with no full stop after the cut, and the panel left whole.
  it('shortens a long reason in the row and keeps it whole in the panel', async () => {
    const reason = `${'x'.repeat(100)} ${'y'.repeat(40)}`
    await opened(null, { steps: [step(1, 'summarize', { ...tried(2), error: `RuntimeException: ${reason}` })] })

    expect(root.querySelector('tbody tr:nth-child(2)')!.textContent!.trim()).toBe(`Failed: the model's provider. ${'x'.repeat(100)}… Tried again, try 2 of 3.`)
    expect(root.querySelector('section[aria-labelledby="step-heading"]')!.textContent).toContain(reason)
  })

  // Fails without: the short row of a stopped step, and no triangle above it.
  it('says stopped alone in the row of the step a person stopped, and marks only the step gone on from', async () => {
    const review = step(4, 'review', { type: 'approval', port: null, failure: 'stopped', error: 'The run was stopped by ada@example.com.' })
    await opened(null, { status: 'failed', failure: 'stopped', steps: [handled[2]!, review] })

    expect([...root.querySelectorAll('tbody tr td[colspan]')].at(-1)!.textContent!.trim()).toBe('Failed: stopped')
    expect(marked.at(-1)).toEqual(['summarize'])
  })

  // Fails without: the line in the band that names the step of the type `fail`.
  it('names the step that ended the run, with its message', async () => {
    await opened(null, { status: 'failed', failure: 'ended', error: 'Summary failed.', steps: [handled[2]!, step(5, 'give_up', { type: 'fail', port: '' })] })

    const lines = [...asked().querySelector('.bg-fail-tint')!.children].map((line) => line.textContent!.trim())
    expect(lines).toEqual(['Failed: a step of the flow ended it (ended)', 'Summary failed.', 'Ended by the step give_up.'])
  })

  // Fails without: the ids of failedNodes() handed to the map.
  it('hands the map the steps that carry the triangle', async () => {
    await opened(null, { steps: handled })

    expect(marked.at(-1)).toEqual(['summarize'])
  })
})

describe('Go on, on the page of a run that failed', () => {
  const sentence = 'Go on plays this run on from the step summarize, with version 2.'
  const reading = 'No answer came. Reading the run again…'
  const notGone = 'No answer came, and the run read again has not gone on. Try it again.'
  const unread = 'No answer came: the run may have gone on. Reload the page to see it.'
  const offer = (over: Partial<GoOnDetail> = {}): GoOnDetail => ({
    can: true, stopped: false, place: 'step', failed_step: true, reason: null, sentence: null, step: 'summarize', not_again: [], next: null, ...over,
  })
  const failed = { status: 'failed', failure: 'provider', error: 'The provider answered 529.', go_on: offer(), halts: [] }
  const halt = { failure: 'provider', halted_at: '2026-12-13T12:31:00Z', went_on_at: '2026-12-13T14:05:00Z', after_step: 3 }
  const queued = { status: 'queued', failure: null, error: null, finished_at: null, duration_ms: null, go_on: null, halts: [halt] }

  const button = () => [...root.querySelectorAll('button')].find((one) => one.textContent!.trim() === 'Go on')
  const held = () => button()!.getAttribute('aria-disabled') === 'true'
  const alert = () => root.querySelector('[role="alert"]')?.textContent!.trim() ?? null
  const described = () => root.querySelector(`#${button()!.getAttribute('aria-describedby')}`)!.textContent!.trim()

  async function press(): Promise<void> {
    button()!.focus()
    button()!.click()
    await settled()
  }

  /** A press that gets no answer, with the reading after it held until the returned function is given the run read. */
  async function lostPress(error: unknown = new TypeError('Failed to fetch'), chain: RunChain | null = null): Promise<(read: RunAnswer | Error) => Promise<void>> {
    await opened(chain, failed)
    let answered: (read: RunAnswer | Error) => void = () => {}
    get.mockImplementation(() => new Promise((resolve, reject) => {
      answered = (read) => (read instanceof Error ? reject(read) : resolve(read))
    }))
    post.mockRejectedValue(error)
    await press()

    return async (read) => {
      answered(read)
      await settled()
    }
  }

  // Fails without: the press posted once, the button held while it is away, the run read again and polled, and the focus kept on the page.
  it('sends the run on and reads it again', async () => {
    await opened(null, failed)
    let taken: (value: unknown) => void = () => {}
    post.mockImplementation(() => new Promise((resolve) => (taken = resolve)))
    expect(described()).toBe(sentence)
    await press()
    expect(held()).toBe(true)
    await press()
    expect(post.mock.calls.map(([path, body]) => [path, body])).toEqual([['runs/5122/go-on', {}]])

    answer = answerOf(null, queued)
    taken(answer)
    await settled()
    expect(button()).toBeUndefined()
    expect(root.textContent).toContain('Queued')
    expect(document.activeElement!.textContent).toBe('Run 5122')

    const before = reads()
    await tenSeconds()
    expect(reads()).toBeGreaterThan(before)
  })

  // Fails without: the first minute started anew by a press of "Go on".
  it('reads again within a second of a press, long after the minute', async () => {
    await opened(null, failed)
    await vi.advanceTimersByTimeAsync(FAST_FOR_MS + 1000)
    answer = answerOf(null, queued)
    post.mockResolvedValue(answer)
    await press()
    const before = reads()
    await vi.advanceTimersByTimeAsync(FAST_POLL_MS)
    expect(reads()).toBe(before + 1)
  })

  // Fails without: the minute of the run now shown left as it is by the answer of a press on another.
  it('starts no minute for the answer of a press on a run left behind', async () => {
    await opened(null, failed)
    let taken: (value: unknown) => void = () => {}
    post.mockImplementation(() => new Promise((resolve) => (taken = resolve)))
    await press()
    answer = answerOf(null, { id: 5300, status: 'running', finished_at: null, duration_ms: null, ended_at: null })
    id.value = '5300'
    await vi.advanceTimersByTimeAsync(FAST_FOR_MS + 1000)

    taken(answerOf(null, queued))
    await settled()
    const before = reads(5300)
    await vi.advanceTimersByTimeAsync(6 * FAST_POLL_MS)

    // Every 2 seconds, and not every second.
    expect(reads(5300) - before).toBe(3)
  })

  // Fails without: the answer of a press counted from when it came, and not from the page's last reading.
  it('counts the time so far from the answer of the press', async () => {
    await opened(null, failed)
    await vi.advanceTimersByTimeAsync(600_000)
    get.mockImplementation(() => new Promise(() => {}))
    const steps = lastAtWork(numbered(itemRows(1, 2).slice(1, 2))).map((step) => ({ ...step, running_ms: 2_000 }))
    post.mockResolvedValue(answerOf(null, { ...queued, status: 'running', running_ms: 2_000, steps }))
    await press()

    expect(root.textContent).toContain('2 s so far')
    expect(root.textContent).not.toContain('10 min')
  })

  // Fails without: the count asked for by a page whose first read finds the run waiting; the head would not count the wait for up to 30 seconds.
  it.each([
    ['is first read as waiting for a person', { status: 'waiting', finished_at: null }, {}, 1],
    ['waits for a time', { status: 'waiting', finished_at: null }, { kind: 'time' }, 0],
    ['was answered before the page was opened', { status: 'done' }, { answer: 'yes' }, 0],
  ] as const)('asks for the count of waits again only when the run %s', async (_name, over, change, times) => {
    const wait = { id: 7, node_id: 'review', kind: 'person', round: 1, rounds: 3, question: 'Send it?', shown: null, due_at: null, answer: null, note: null, answered_by: null, answered_at: null, resumed_at: null, step: 2, waiting_since: '2026-12-13T14:20:00Z', run: null }
    resetWaitCount()
    await opened(null, { ...over, waits: [{ ...wait, ...change }] }, { approve: true })

    expect(get.mock.calls.filter(([path]) => path === 'waits?kind=person')).toHaveLength(times)
  })

  // Fails without: the first minute started anew by the answer of a wait.
  it('reads again within a second of an answer of a wait, long after the minute', async () => {
    const wait = { id: 7, node_id: 'review', kind: 'person', round: 1, rounds: 3, question: 'Send it?', shown: null, due_at: null, answer: null, note: null, answered_by: null, answered_at: null, resumed_at: null, step: 2, waiting_since: '2026-12-13T12:10:00Z', run: null }
    await opened(null, { status: 'waiting', finished_at: null, waits: [wait] }, { approve: true })
    await vi.advanceTimersByTimeAsync(FAST_FOR_MS + 1000)
    answer = answerOf(null, { status: 'waiting', finished_at: null, waits: [{ ...wait, answer: 'yes', answered_at: '2026-12-13T14:21:00Z' }] })
    post.mockResolvedValue(answer)
    ;[...root.querySelectorAll('button')].find((one) => one.textContent!.trim() === 'Yes')!.click()
    await settled()
    const before = reads()
    await vi.advanceTimersByTimeAsync(FAST_POLL_MS)
    expect(reads()).toBe(before + 1)
  })

  // Fails without: the reason under the band, and a press of the button that is off kept back.
  it('says why a run cannot go on, and a press does nothing', async () => {
    const why = 'This run reached the limit of 50 steps. Raise the limit in Settings and it can go on.'
    await opened(null, { ...failed, go_on: offer({ can: false, reason: 'limit', sentence: why }) })
    await press()

    expect(held()).toBe(true)
    expect(described()).toBe(why)
    expect(post).not.toHaveBeenCalled()
  })

  // Fails without: the refusal in the page's alert with the focus on it, and the run read again.
  it("says the refusal of a press as the page says others", async () => {
    await opened(null, failed)
    post.mockRejectedValue(new ApiError(409, null, { message: 'This run has already gone on.', reason: 'already' }))
    await press()

    expect(alert()).toBe('This run has already gone on.')
    expect(document.activeElement).toBe(root.querySelector('[role="alert"]'))
    expect(reads()).toBe(2)
  })

  // Fails without: an ended session told apart, after which no reading is made and no line of old data stands beside the sentence.
  it.each([401, 419])('reads nothing again after a press answered %i', async (status) => {
    await opened(null, failed)
    post.mockRejectedValue(new ApiError(status))
    await press()

    expect(alert()).toBe('Your session has ended: reload the page to let the run go on.')
    expect(reads()).toBe(1)
  })

  // Fails without: the focus left on the alert when the reading after a refusal takes the button away.
  it('keeps the focus on a refusal whose reading takes the button away', async () => {
    await opened(null, failed)
    post.mockRejectedValue(new ApiError(409, null, { message: 'This run has already gone on.', reason: 'already' }))
    answer = answerOf(null, queued)
    await press()

    expect(button()).toBeUndefined()
    expect(document.activeElement).toBe(root.querySelector('[role="alert"]'))
  })

  // Fails without: the reading said with no alert and the button held, after no answer, a fault with no reason and a body that cannot be read.
  it.each([
    ['no answer', new TypeError('Failed to fetch')],
    ['a 502', new ApiError(502, null, { message: 'Bad gateway' })],
    ['a 200 that cannot be read', new UnreadAnswer(200)],
  ])('says that it reads the run again after a press that got %s', async (_, error) => {
    await lostPress(error)

    expect(root.textContent).toContain(reading)
    expect(alert()).toBeNull()
    expect(held()).toBe(true)
    expect(document.activeElement).toBe(button())
    await press()
    expect(post).toHaveBeenCalledOnce()
  })

  // Fails without: the limit of a press, which ends one that the server never answers.
  it('gives up on a press that is never answered', async () => {
    await opened(null, failed)
    post.mockImplementation((_path: string, _body: unknown, signal: AbortSignal) => new Promise((_resolve, reject) => signal.addEventListener('abort', () => reject(new TypeError('aborted')))))
    await press()
    await vi.advanceTimersByTimeAsync(30_000)

    expect(alert()).toBe(notGone)
  })

  // Fails without: the run that went on shown as it is, with nothing said of the press.
  it('shows the run as it is when the reading finds that it went on', async () => {
    const read = await lostPress()
    await read(answerOf(null, queued))

    expect(alert()).toBeNull()
    expect(root.textContent).not.toContain('No answer came')
    expect(button()).toBeUndefined()
  })

  // Fails without: a run that an earlier reading showed gone on still said to have perhaps gone on, when the one after the press fails.
  it('says nothing of a press with no answer once another reading showed the run gone on', async () => {
    await opened(sevenRuns({ unended: 'running' }), failed)
    let lose: (error: Error) => void = () => {}
    post.mockImplementation(() => new Promise((_resolve, reject) => (lose = reject)))
    await press()
    answer = answerOf(sevenRuns({ unended: 'running' }), queued)
    await tenSeconds()
    get.mockRejectedValue(new ApiError(500))
    lose(new TypeError('Failed to fetch'))
    await settled()

    expect(alert()).toBeNull()
  })

  // Fails without: the halts counted, on the page and in its line for screen readers, since the status of a run that went on and failed again is the same.
  it('shows the new failure of a run that went on and failed again', async () => {
    const read = await lostPress()
    await read(answerOf(null, { ...failed, error: 'The provider answered 500.', halts: [halt] }))

    expect(root.textContent).toContain('The provider answered 500.')
    expect(root.querySelector('[aria-label="The run\'s status"]')!.textContent).toBe('Run 5122 is now Failed.')
    expect(alert()).toBeNull()
    expect(held()).toBe(false)
  })

  // Fails without: the sentence of a run that has not gone on, and the button free again.
  it('says that the run has not gone on when the reading finds that', async () => {
    const read = await lostPress()
    await read(answerOf(null, failed))

    expect(alert()).toBe(notGone)
    expect(root.textContent).not.toContain(reading)
    expect(held()).toBe(false)
  })

  // Fails without: the answer's own run shown where the reading after the press fails.
  it('shows the run the answer gave when the reading after it fails', async () => {
    await opened(null, failed)
    get.mockRejectedValue(new ApiError(500))
    post.mockResolvedValue(answerOf(null, queued))
    await press()

    expect(button()).toBeUndefined()
    expect(root.textContent).toContain('Queued')
  })

  // Fails without: the alert taken back when a later read shows that the run has gone on, and the focus it had kept on the page.
  it('takes back the alert of a press when a later read shows that the run went on', async () => {
    const chain = sevenRuns()
    const read = await lostPress(undefined, chain)
    await read(answerOf(chain, failed))
    expect(alert()).toBe(notGone)

    get.mockImplementation(() => Promise.resolve(answerOf(chain, queued)))
    await tenSeconds()

    expect(alert()).toBeNull()
    expect(document.activeElement!.textContent).toBe('Run 5122')
  })

  // Fails without: the focus moved on when a read, not a press, takes the button away from under it.
  it('keeps the focus on the page when a read takes the button away', async () => {
    await opened(sevenRuns(), failed)
    button()!.focus()
    answer = answerOf(sevenRuns(), queued)
    await tenSeconds()

    expect(button()).toBeUndefined()
    expect(document.activeElement!.textContent).toBe('Run 5122')
  })

  // Fails without: the failed reading told apart from one that shows no going on.
  it('says that the run may have gone on when the reading failed', async () => {
    const read = await lostPress()
    await read(new ApiError(500))

    expect(alert()).toBe(unread)
    expect(held()).toBe(false)
  })

  // Fails without: the run of the press kept, so that another run's page hears nothing of it.
  it('says nothing of a lost press once the page shows another run', async () => {
    const read = await lostPress()
    answer = answerOf(null, { ...failed, id: 5123 })
    get.mockImplementation((path: string) => (path === 'runs/5123' ? Promise.resolve(answer) : new Promise(() => {})))
    id.value = '5123'
    await settled()

    expect(held()).toBe(false)
    expect(root.textContent).not.toContain('No answer came')
    await read(answerOf(null, failed))
    expect(alert()).toBeNull()
  })

  // Fails without: the button and the line drawn only where the answer holds an offer, which it holds for none of these.
  it.each([
    ['to one who may not', { ...failed, go_on: null }],
    ['on a done run', { status: 'done', go_on: null }],
    ['on a refused run', { status: 'refused', failure: 'rate', go_on: null }],
  ])('offers nothing %s', async (_, over) => {
    await opened(null, over)

    expect(button()).toBeUndefined()
    expect(root.textContent).not.toContain('Go on')
  })
})

describe('a run that went on, on its page', () => {
  const step = (sequence: number, node_id: string, over: Partial<RunStep> = {}): RunStep => ({
    sequence, node_id, type: 'agent', port: 'out', duration_ms: 12, cost_usd: null, provider: null, model: null, input_tokens: 0, output_tokens: 0, cache_read_tokens: 0, cache_write_tokens: 0,
    input: null, output: null, error: null, failure: null, loaded_skills: [], called: null, said: false, tried_again: null, undone: false, ...over,
  })
  const steps = [step(1, 'start'), step(2, 'fetch'), step(3, 'summarize'), step(4, 'publish')]

  // Fails without: the line of dates between the status line and the first section.
  it('says when the run failed, went on and was done', async () => {
    await opened(null, { finished_at: '2026-12-13T14:06:00Z', halts: [halt(3)] })
    const line = [...root.querySelectorAll('p')].find((one) => one.textContent === 'Failed 13 Dec 12:31. Went on 13 Dec 14:05. Done 13 Dec 14:06.')!

    expect(line.previousElementSibling!.textContent).toContain('Paid order, thanks, version 2')
    expect(line.compareDocumentPosition(root.querySelector('section')!)).toBe(Node.DOCUMENT_POSITION_FOLLOWING)
  })

  // Fails without: a divider after the last row before each going on, which is no step of the heading.
  it.each<[string, ReturnType<typeof halt>[], string[]]>([
    ['one going on', [halt(3)], ['1', '2', '3', 'Went on 13 Dec 14:05', '4']],
    ['two', [halt(2), halt(3, '2026-12-13T15:10:00Z')], ['1', '2', 'Went on 13 Dec 14:05', '3', 'Went on 13 Dec 15:10', '4']],
  ])('draws the divider after the last row before it, of %s', async (_, halts, drawn) => {
    await opened(null, { steps, halts })

    expect(rows()).toEqual(drawn)
    expect(root.querySelector('table caption')!.textContent).toBe('The route, 4 steps')
  })

  // Fails without: the steps a going on undid left out of the sentence and of the map's triangles, and no others.
  it('does not say a failure the run went on from was handled', async () => {
    const handled = { failure: 'provider', port: 'error' }
    marked.length = 0
    await opened(null, { steps: [step(1, 'fetch', handled), step(2, 'summarize', { ...handled, undone: true }), step(3, 'summarize')], halts: [halt(2)] })

    expect([...root.querySelectorAll('p')].map((one) => one.textContent).filter((said) => said!.includes('by its port'))).toEqual([
      'The step fetch failed and the run went on by its port error.',
    ])
    expect(marked.at(-1)).toEqual(['fetch'])
  })

  // Fails without: what the run's answer says of going on handed to the box of its wait.
  it.each<[string, RunAnswer['can'], string]>([
    ['the words that it can go on later', { approve: true, goOn: true }, 'Stop run 5122? It ends as failed. You can let it go on later.'],
    ['the old ones where it cannot', { approve: true, goOn: false }, 'Stop run 5122? It ends as failed and cannot go on.'],
  ])('asks about a stop with %s', async (_, can, question) => {
    const waits = [{
      id: 7, node_id: 'review', kind: 'person', round: 1, rounds: 3, question: 'Send it?', shown: null, due_at: '2026-12-15T12:10:00Z', answer: null, note: null,
      answered_by: null, answered_at: null, resumed_at: null, step: 2, waiting_since: '2026-12-13T12:10:00Z', run: null,
    }]
    await opened(null, { status: 'waiting', finished_at: null, waits }, can)
    await vi.advanceTimersByTimeAsync(1000)
    ;[...root.querySelectorAll('button')].find((one) => one.textContent!.trim() === 'Stop this run')!.click()
    await settled()

    expect(root.querySelector('[role="group"] p')!.textContent).toBe(question)
  })
})

describe('a run that passed a loop, on its page', () => {
  const heads = () => [...root.querySelectorAll<HTMLButtonElement>('table button[aria-expanded]')]
  const open = () => heads().flatMap((head, at) => (head.getAttribute('aria-expanded') === 'true' ? [at + 1] : []))

  // Fails without: the last line of the band, by the item of the step the run failed at.
  it('names in the band the item the run failed in', async () => {
    await opened(null, { status: 'failed', failure: 'provider', error: 'The provider answered 529.', steps: FAILED_AT_SEVEN })

    expect([...root.querySelector('section[aria-label="What was asked and what was answered"] .bg-fail-tint')!.children].map((line) => line.textContent!.trim())).toEqual([
      "Failed: the model's provider (provider)", 'The provider answered 529.', 'At item 7 of 12 of the loop each_item.',
    ])
  })

  // Fails without: the lines of the run's loops handed to the map.
  it('hands the map how far the loop came', async () => {
    await opened(null, { steps: SKIPPED_ONE, loops: { each_item: { number: 12, of: 12, skipped: 1, ended: true } } })

    expect(counted.at(-1)).toEqual([['each_item', '12 of 12, 1 skipped']])
  })

  // Fails without: the route's table handed the whole run and the step the panel shows, and the skip said above what was asked.
  it('says the skipped item and folds the others until a step of one is shown', async () => {
    await opened(null, { steps: SKIPPED_ONE, failed_steps: 1 })
    expect(heads()).toHaveLength(12)
    expect(open()).toEqual([7])
    expect(root.querySelector('section[aria-label="What was asked and what was answered"]')!.previousElementSibling!.textContent).toBe(
      'The step summarize failed at item 7 of 12 and the loop each_item skipped it.',
    )

    heads()[7]!.click()
    await settled()
    ;[...root.querySelectorAll('tbody tr')].find((row) => row.firstElementChild!.textContent === '23')!.querySelector('button')!.click()
    heads()[6]!.click()
    await settled()

    expect(open()).toEqual([8])
    expect(root.querySelector('#step-heading')!.textContent!.trim()).toBe('Step 23, each_item')
  })

  // Fails without: the item at work open as its rows arrive, kept so while the loop takes the next, and a press kept.
  it('opens the item at work and no other as its rows arrive', async () => {
    const played = numbered([...itemRows(1, 3), ...itemRows(2, 3), ...itemRows(3, 3)])
    const after = async (count: number) => {
      answer.run.steps = lastAtWork(played.slice(0, count))
      await tenSeconds()

      return open()
    }
    await opened(null, { status: 'running', finished_at: null, steps: lastAtWork(played.slice(0, 3)) })
    expect(open()).toEqual([1])
    expect(await after(4)).toEqual([1])
    expect(await after(5)).toEqual([2])

    heads()[1]!.click()
    expect(await after(6)).toEqual([])
    expect(await after(7)).toEqual([])
    expect(await after(8)).toEqual([3])
  })

  // Fails without: the items played again under heads of their own after the divider, the undone skip said nowhere.
  it('draws the items a going on played again after those it undid', async () => {
    const undone = [
      ...itemRows(2, 3, { port: 'error', skipped: true }).slice(1),
      ...itemRows(3, 3),
      loopDone(1),
      { ...loopDone(), node_id: 'give_up', type: 'fail', port: null, output: null },
    ].map((step) => ({ ...step, undone: true }))
    const again = [...itemRows(2, 3).slice(1), ...itemRows(3, 3), loopDone()]
    const steps = numbered([...itemRows(1, 3), itemRows(2, 3)[0]!, ...undone, ...again])
    marked.length = 0
    await opened(null, { steps, halts: [halt(10)] })

    expect(rows().map((said) => said.replace(/ of 3.*/, ''))).toEqual([
      'Item 1', '1', '2', '3', 'Item 2', 'Item 3', '9', '10', 'Went on 13 Dec 14:05', 'Item 2', 'Item 3', '16',
    ])
    expect(root.textContent).not.toMatch(/skipped/)
    expect(marked.at(-1)).toEqual([])
  })
})

describe('Save as a case, on the page of a run', () => {
  const link = () => [...root.querySelectorAll('a')].find((one) => one.textContent!.trim() === 'Save as a case')

  // Fails without: the link to a new case that names the run, whatever the run's status.
  it.each<[string, Partial<RunAnswer['run']>]>([
    ['done', {}],
    ['failed', { status: 'failed', failure: 'provider', error: 'The provider answered 529.' }],
    ['waiting', { status: 'waiting', finished_at: null }],
  ])('leads from a %s run to a new case filled from it', async (_, over) => {
    await opened(null, over, { approve: true, case: true })

    expect(link()!.getAttribute('href')).toBe('/flows/paid-order-thanks/cases/new?run=5122')
  })

  // Fails without: the link kept from one who may not change cases.
  it('is not there without the right to save a case', async () => {
    await opened(null, {}, { approve: true, case: false })

    expect(link()).toBeUndefined()
  })
})

describe('the panel of a step while a run plays', () => {
  const steps = (count: number) => numbered(Array.from({ length: count }, () => ({ ...itemRows(1, 1)[1]!, item: undefined, input: { text: 'The orders' } })))
  const playing = (count: number): Partial<RunAnswer['run']> => ({ status: 'running', finished_at: null, duration_ms: null, ended_at: null, output: null, steps: lastAtWork(steps(count)) })
  const heading = () => root.querySelector<HTMLElement>('#step-heading')!
  const panelButton = (name: string) => [...root.querySelectorAll<HTMLButtonElement>('section[aria-labelledby="step-heading"] button')].find((one) => one.textContent!.trim() === name)
  const rowButton = (step: number) => [...root.querySelectorAll('table > tbody > tr:first-child')].find((row) => row.querySelector('td')!.textContent!.trim() === String(step))!.querySelector('button')!

  async function next(over: Partial<RunAnswer['run']>): Promise<void> {
    answer = answerOf(null, over)
    await vi.advanceTimersByTimeAsync(FAST_POLL_MS)
  }

  // Fails without: the panel and the focus staying at the step whose value a person uses while the next step begins.
  it('stays at a step once a person is in its values', async () => {
    await opened(null, playing(2))
    const copy = panelButton('Copy')!
    copy.focus()

    await next(playing(3))

    expect(heading().textContent).toContain('Step 2')
    expect(document.activeElement).toBe(copy)
    expect(rows()).toContain('3')
  })

  // Fails without: an ended run picking no step, so that a going on is followed.
  it('picks no step of a run that has ended', async () => {
    await opened(null, playing(2))
    await next({ status: 'failed', failure: 'node', steps: steps(3) })
    panelButton('Copy')!.focus()

    answer = answerOf(null, playing(4))
    await tenSeconds()

    expect(heading().textContent).toContain('Step 4')
  })

  // Fails without: the way back to following a run.
  it('goes back to following the run by its button', async () => {
    await opened(null, playing(3))
    expect(panelButton('Follow the run')).toBeUndefined()

    rowButton(2).click()
    await settled()
    panelButton('Follow the run')!.click()
    await settled()

    expect(heading().textContent).toContain('Step 3')
    expect(document.activeElement).toBe(heading())
    expect(panelButton('Follow the run')).toBeUndefined()

    await next(playing(4))
    expect(heading().textContent).toContain('Step 4')
  })

  // Fails without: the focus moved to the panel's heading when the button goes under it at the run's end.
  it('gives the focus to the heading when the run ends under the button', async () => {
    await opened(null, playing(3))
    document.body.append(root)
    rowButton(2).click()
    await settled()
    panelButton('Follow the run')!.focus()

    await next({ steps: steps(3) })

    expect(panelButton('Follow the run')).toBeUndefined()
    expect(document.activeElement).toBe(heading())
  })

  // Fails without: no button on a run that has ended, whatever step is picked.
  it('offers no button on an ended run', async () => {
    await opened(null, { steps: steps(3) })
    rowButton(2).click()
    await settled()

    expect(heading().textContent).toContain('Step 2')
    expect(panelButton('Follow the run')).toBeUndefined()
  })
})
