import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { h, ref } from 'vue'
import { createMemoryHistory, createRouter } from 'vue-router'
import { sevenRuns } from '../chain/fixture'
import { mountsApps, setVisible } from '../testing'
import type { RunAnswer, RunChain, RunStep } from '../types'
import Run from './Run.vue'

const { get } = vi.hoisted(() => ({ get: vi.fn() }))

/** The `failed` ids the map was handed at each drawing of the page. */
const marked = vi.hoisted(() => [] as string[][])

vi.mock('../components/GraphMap.vue', async () => {
  const { defineComponent, h } = await import('vue')

  return {
    default: defineComponent({
      props: { failed: { type: Set, default: undefined } },
      setup: (props) => () => {
        marked.push([...((props.failed ?? new Set()) as Set<string>)])

        return h('div')
      },
    }),
  }
})

vi.mock('../api', async (original) => ({ ...(await original<typeof import('../api')>()), get }))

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

async function opened(chain?: RunChain | null, over: Partial<RunAnswer['run']> = {}): Promise<void> {
  answer = answerOf(chain, over)
  // The graph's version is never answered: its drawing is not looked at here.
  get.mockImplementation((path: string) => (path === `runs/${answer.run.id}` ? Promise.resolve(JSON.parse(JSON.stringify(answer))) : new Promise(() => {})))
  const routes = [['/', 'home'], ['/runs', 'runs'], ['/runs/:id', 'run'], ['/flows/:slug/versions', 'versions'], ['/flows/:slug/versions/:number', 'canvas']]
  const router = createRouter({ history: createMemoryHistory(), routes: routes.map(([path, name]) => ({ path: path!, name: name!, component: { render: () => null } })) })
  ;({ root } = mount({ render: () => h(Run, { id: id.value }) }, { tag: 'main', attach: 'replace', before: (app) => app.use(router) }))
  await settled()
}

beforeEach(() => {
  vi.useFakeTimers({ now: new Date('2026-12-13T14:20:00Z') })
  get.mockReset()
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
    expect([...root.querySelectorAll('h2')].map((heading) => heading.textContent).slice(1, 4)).toEqual([' Answered at end', 'Its chain', 'The route on the graph'])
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
    await tenSeconds()
    expect(reads()).toBe(2)

    answer = answerOf(sevenRuns({ unended: null }))
    await tenSeconds()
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

  // Fails without: the bar of a run at work growing by the server's clock between two reads.
  it('goes on growing between two reads', async () => {
    await opened(sevenRuns())
    expect(barEnd()).toBeCloseTo(95)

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
