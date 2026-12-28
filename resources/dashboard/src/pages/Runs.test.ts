import { beforeEach, describe, expect, it, vi } from 'vitest'
import { h, nextTick } from 'vue'
import { createMemoryHistory, createRouter, RouterView } from 'vue-router'
import { mountsApps } from '../testing'
import type { RunSummary } from '../types'
import Runs from './Runs.vue'

const { get } = vi.hoisted(() => ({ get: vi.fn() }))

vi.mock('../api', async (original) => ({ ...(await original<typeof import('../api')>()), get }))

const { mount } = mountsApps()

const run = (id: number, over: Partial<RunSummary> = {}): RunSummary => ({
  id, status: 'done', failure: null, flow: { slug: 'news', name: 'News' }, version: { id: 9, number: 3, hash: '6ab7e413' }, triggered_by: 'manual',
  started_at: '2026-12-27T08:00:00Z', duration_ms: 9640, cost_usd: '0', asked: 'Send it.', answered: 'Sent', ended_at: 'answer', called_model: true,
  expired: false, failed_steps: 0, ...over,
})

let root: HTMLElement

const settled = async () => {
  await new Promise((resolve) => setTimeout(resolve))
  await nextTick()
}

async function opened(runs: RunSummary[] = []): Promise<void> {
  get.mockImplementation((path: string) => Promise.resolve(path === 'flows' ? { flows: [] } : { runs, page: 1, pages: 1, total: runs.length }))
  const blank = { render: () => null }
  const router = createRouter({ history: createMemoryHistory(), routes: [{ path: '/runs', name: 'runs', component: Runs }, { path: '/runs/:id', name: 'run', component: blank }] })
  await router.push('/runs')
  ;({ root } = mount({ render: () => h(RouterView) }, { before: (app) => app.use(router) }))
  await settled()
}

/** What the table and the list of a narrow screen each say of a run, by its place in the list. */
const said = (row: number) => [root.querySelectorAll('tbody tr')[row]!.textContent, root.querySelectorAll('ul li')[row]!.textContent]

beforeEach(() => get.mockReset())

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
