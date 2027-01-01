import { beforeEach, describe, expect, it, vi } from 'vitest'
import { h, nextTick } from 'vue'
import { createMemoryHistory, createRouter, type Router, RouterView } from 'vue-router'
import { ApiError } from '../api'
import { STARTED_BY } from '../runs/names'
import { button, mountsApps, press } from '../testing'
import type { RunSummary } from '../types'
import Runs from './Runs.vue'

const { get, post } = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn() }))

vi.mock('../api', async (original) => ({ ...(await original<typeof import('../api')>()), get, post }))

const { mount } = mountsApps()

const run = (id: number, over: Partial<RunSummary> = {}): RunSummary => ({
  id, status: 'done', failure: null, flow: { slug: 'news', name: 'News' }, version: { id: 9, number: 3, hash: '6ab7e413' }, triggered_by: 'manual',
  started_at: '2026-12-27T08:00:00Z', duration_ms: 9640, cost_usd: '0', asked: 'Send it.', answered: 'Sent', ended_at: 'answer', called_model: true,
  expired: false, failed_steps: 0, ...over,
})

let root: HTMLElement
let router: Router

const settled = async () => {
  await new Promise((resolve) => setTimeout(resolve))
  await nextTick()
}

/** What the API answers from here on: these runs. */
function answers(runs: RunSummary[]): void {
  get.mockImplementation((path: string) => Promise.resolve(path === 'flows' ? { flows: [] } : { runs, page: 1, pages: 1, total: runs.length }))
}

async function opened(runs: RunSummary[] = []): Promise<void> {
  answers(runs)
  const blank = { render: () => null }
  router = createRouter({ history: createMemoryHistory(), routes: [{ path: '/runs', name: 'runs', component: Runs }, { path: '/runs/:id', name: 'run', component: blank }] })
  await router.push('/runs')
  ;({ root } = mount({ render: () => h(RouterView) }, { tag: 'main', before: (app) => app.use(router) }))
  await settled()
}

/** What the table and the list of a narrow screen each say of a run, by its place in the list. */
const said = (row: number) => [root.querySelectorAll('tbody tr')[row]!.textContent, root.querySelectorAll('ul li')[row]!.textContent]

beforeEach(() => {
  get.mockReset()
  post.mockReset()
})

describe('the runs page and a run in which a step failed', () => {
  // Fails without: the mark in the table and in the list of a narrow screen, and its being left to done runs.
  it('marks a done run in both layouts and no failed one', async () => {
    await opened([run(2, { failed_steps: 1 }), run(1, { status: 'failed', failure: 'provider', failed_steps: 1 })])

    expect(said(0)).toEqual([expect.stringContaining('1 step failed'), expect.stringContaining('1 step failed')])
    expect(said(1)).toEqual([expect.not.stringContaining('step failed'), expect.not.stringContaining('step failed')])
  })

  // Fails without: the filter's entry right after Done, and its value in the address the page reads.
  it('offers the filter right after Done and asks for those runs', async () => {
    await opened()
    const select = [...root.querySelectorAll('select')].find((one) => one.textContent!.includes('Any status'))!

    expect([...select.options].map((option) => option.textContent)).toEqual([
      'Any status', 'Done', 'Done, a step failed', 'Failed', 'Running', 'Queued', 'Waiting', 'Refused', 'Expired', 'Did not end well',
    ])

    select.value = 'done_failed_step'
    select.dispatchEvent(new Event('change'))
    root.querySelector('form')!.dispatchEvent(new Event('submit'))
    await settled()

    expect(get.mock.calls.map(([path]) => path)).toContain('runs?status=done_failed_step')
  })
})

describe('the runs page and runs that can go on', () => {
  const offer = (over: Partial<NonNullable<RunSummary['go_on']>> = {}): NonNullable<RunSummary['go_on']> => ({
    can: true, stopped: false, place: 'step', failed_step: true, reason: null, ...over,
  })
  const failed = (id: number, over: Partial<NonNullable<RunSummary['go_on']>> = {}) => run(id, { status: 'failed', failure: 'provider', go_on: offer(over) })
  const three = [failed(5), failed(4, { can: false, reason: 'limit' }), run(3), failed(2)]

  const table = () => root.querySelector('table')!
  const boxes = (within: ParentNode = table()) => [...within.querySelectorAll<HTMLInputElement>('input[type="checkbox"]')]
  const bar = () => root.querySelector('[aria-live="polite"]')!.textContent!.trim()
  const dialog = () => root.querySelector('dialog')!

  async function tick(...ids: number[]): Promise<void> {
    for (const id of ids) {
      boxes().find((box) => box.getAttribute('aria-label') === `Choose run ${id}`)!.click()
    }

    await settled()
  }

  /** Opens the question and confirms it, then waits for the posts and the reading after them. */
  async function send(heading: string): Promise<void> {
    button(root, 'Go on').click()
    await settled()
    expect(dialog().querySelector('h2')!.textContent).toBe(heading)
    dialog().querySelector('form')!.dispatchEvent(new Event('submit', { cancelable: true }))

    for (let at = 0; at < 6; at++) {
      await settled()
    }
  }

  const posted = () => post.mock.calls.map(([path]) => path)

  // Fails without: a box for each row that offers something, in both layouts, and none beside any other row.
  it('has a box on failed and stopped rows and on no other', async () => {
    await opened(three)

    expect(boxes().map((box) => box.getAttribute('aria-label'))).toEqual(['Choose run 5', 'Choose run 4', 'Choose run 2'])
    expect(boxes(root.querySelector('ul')!)).toHaveLength(3)
    expect([...table().querySelectorAll('tbody tr')].map((row) => row.querySelectorAll('input').length)).toEqual([1, 1, 0, 1])
  })

  // Fails without: the column drawn only where a row has a box, since one always drawn would add a cell.
  it('has no box where nothing is offered', async () => {
    await opened([run(1, { status: 'failed', failure: 'provider', go_on: null })])

    expect(boxes(root)).toEqual([])
    expect(table().querySelectorAll('tbody td')).toHaveLength(9)
  })

  // Fails without: the posts one after another, oldest first, of those that can go on, then the choice cleared and the list read again.
  it('sends the chosen runs that can go on, one after another', async () => {
    await opened(three)
    await tick(5, 4, 2)
    let first: (value: unknown) => void = () => {}
    post.mockImplementationOnce(() => new Promise((resolve) => (first = resolve)))
    post.mockRejectedValueOnce(new ApiError(503, null, { reason: 'resting', message: 'Resting.' }))
    button(root, 'Go on').click()
    await settled()
    dialog().querySelector('form')!.dispatchEvent(new Event('submit', { cancelable: true }))
    await settled()
    expect(posted()).toEqual(['runs/2/go-on'])

    const lists = (): number => get.mock.calls.filter(([path]) => String(path).startsWith('runs')).length
    const reads = lists()
    first({})

    for (let at = 0; at < 6; at++) {
      await settled()
    }

    expect(posted()).toEqual(['runs/2/go-on', 'runs/5/go-on'])
    expect(lists()).toBe(reads + 1)
    expect(bar()).toBe("1 run goes on. 1 did not start: the provider's rest.")
    expect(boxes().some((box) => box.checked)).toBe(false)
  })

  // Fails without: the posting carried on past a press that got no answer.
  it('goes on with the others when one press is lost', async () => {
    await opened(three)
    await tick(5, 2)
    post.mockRejectedValueOnce(new TypeError('Failed to fetch')).mockResolvedValue({})
    await send('Go on with 2 runs?')

    expect(posted()).toEqual(['runs/2/go-on', 'runs/5/go-on'])
    expect(bar()).toBe('1 run goes on. 1 got no answer.')
  })

  // Fails without: the posting ended at an ended session, with its sentence beside what was sent before.
  it('stops at an ended session', async () => {
    await opened([failed(3), failed(2), failed(1)])
    await tick(3, 2, 1)
    post.mockResolvedValueOnce({}).mockRejectedValue(new ApiError(419))
    await send('Go on with 3 runs?')

    expect(posted()).toEqual(['runs/1/go-on', 'runs/2/go-on'])
    expect(bar()).toContain('1 run goes on.')
    expect(bar()).toContain('Your session has ended: reload the page to let the runs go on.')
  })

  // Fails without: the focus put on the list after the question, or on the page's heading where no row is left.
  it.each<[string, RunSummary[], () => Element | null]>([
    ['rows are left', three, () => root.querySelector('section[aria-label="The runs"]')],
    ['no row is left', [], () => root.querySelector('h1')],
  ])('keeps the focus on the page after the question when %s', async (_, after, place) => {
    await opened([failed(2)])
    await tick(2)
    post.mockImplementation(async () => {
      answers(after)

      return {}
    })
    await send('Go on with 1 run?')

    expect(document.activeElement).toBe(place())
  })

  // Fails without: the Runs page taking the shared focusList, which goes to the heading when the list takes no focus
  it('puts the focus at the heading after the question when the list cannot take it', async () => {
    await opened([failed(2)])
    await tick(2)
    const list = root.querySelector<HTMLElement>('section[aria-label="The runs"]')!
    // The test DOM lays nothing out, so a hidden list is one whose focus() takes nothing.
    list.focus = () => {}
    post.mockResolvedValue({})
    await send('Go on with 1 run?')

    expect(list.isConnected).toBe(true)
    expect(document.activeElement).toBe(root.querySelector('h1'))
  })

  // Fails without: the question of the page left closed with it, so that nothing of that page is sent from another.
  it('closes the question with another page of the list', async () => {
    await opened(three)
    await tick(5)
    button(root, 'Go on').click()
    await settled()
    const question = dialog()
    await router.push('/runs?page=2')
    await settled()
    question.querySelector('form')?.dispatchEvent(new Event('submit', { cancelable: true }))
    await settled()

    expect(question.open).toBe(false)
    expect(post).not.toHaveBeenCalled()
  })

  // Fails without: the notice of posts still away when the list's page was left, also where the reader has come back to it.
  it.each([
    ['on the page gone to', ['/runs?page=2']],
    ['back on the page left', ['/runs?page=2', '/runs']],
  ])('says what came of the posts %s meanwhile', async (_, gone) => {
    await opened(three)
    await tick(2)
    let taken: (value: unknown) => void = () => {}
    post.mockImplementation(() => new Promise((resolve) => (taken = resolve)))
    await send('Go on with 1 run?')

    for (const to of gone) {
      await router.push(to)
      await settled()
    }

    taken({})

    for (let at = 0; at < 6; at++) {
      await settled()
    }

    expect(bar()).toBe('1 run goes on.')
  })

  // Fails without: the count of what waits read again after the posts, since a stopped run sent on waits again.
  it('reads the count of what waits once after the posts', async () => {
    await opened(three)
    await tick(5, 2)
    post.mockResolvedValue({})
    get.mockClear()
    await send('Go on with 2 runs?')

    expect(get.mock.calls.filter(([path]) => String(path).startsWith('waits'))).toHaveLength(1)
  })

  // Fails without: a run that a later reading no longer offers dropped from the choice.
  it('drops from the choice a run that is no longer offered', async () => {
    await opened(three)
    await tick(5, 2)
    answers([run(5), failed(2)])
    await router.push('/runs?other=1')
    await settled()

    expect(bar()).toContain('1 chosen')
  })

  // Fails without: the notice dropped by the next choice and by a link to the address the list has.
  it.each<[string, () => Promise<unknown>]>([
    ['the next choice', async () => tick(5, 5)],
    ['a link to the same address', async () => router.push('/runs?other=1')],
  ])('drops the notice at %s', async (_, act) => {
    await opened(three)
    await tick(2)
    post.mockResolvedValue({})
    await send('Go on with 1 run?')
    expect(bar()).toBe('1 run goes on.')

    await act()
    await settled()

    expect(bar()).toBe('')
  })

  // Fails without: the bar's button off with the host's reason, so that nothing is asked.
  it.each([
    ['the host cannot take runs', [failed(2, { can: false, reason: 'queue', sentence: 'No queue here.' } as never)], 'No queue here.'],
    ['none of the chosen can go on', [failed(2, { can: false, reason: 'limit' })], 'None of the chosen runs can go on: 1 reached the limit of steps.'],
  ])('has Go on off and says why when %s', async (_, runs, why) => {
    await opened(runs)
    await tick(2)
    button(root, 'Go on').click()
    await settled()

    expect(button(root, 'Go on').getAttribute('aria-disabled')).toBe('true')
    expect(bar()).toContain(why)
    expect(dialog().open).toBe(false)
  })

  // Fails without: the choice dropped with another page of the list, and by "Clear".
  it('forgets the choice with another page and at Clear', async () => {
    await opened(three)
    await tick(5)
    expect(bar()).toContain('1 chosen')

    await router.push('/runs?page=2')
    await settled()
    expect(bar()).toBe('')

    await tick(5)
    await press(root, 'Clear')
    expect(bar()).toBe('')
  })

  // Fails without: the words of a run that went on, after the mark of its failed steps and in both layouts.
  it('says went on beside the status', async () => {
    await opened([run(2, { went_on: true }), run(1, { went_on: true, failed_steps: 1 })])

    expect(said(0)).toEqual([expect.stringMatching(/Done\s*went on/), expect.stringMatching(/Done\s*went on/)])
    expect(said(1)).toEqual([expect.stringMatching(/1 step failed\s*went on/), expect.stringMatching(/1 step failed\s*went on/)])
  })
})

describe('the filter Triggered by', () => {
  // Fails without: an option of the filter for every kind the dashboard names.
  it('offers every kind of start and the unattended ones', async () => {
    await opened()
    const select = [...root.querySelectorAll('select')].find((one) => one.closest('label')!.textContent!.includes('Triggered by'))!

    expect([...select.options].map((option) => option.value)).toEqual(['', ...Object.values(STARTED_BY), 'unattended'])
  })
})
