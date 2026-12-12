import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { createApp, h, nextTick, reactive, type App } from 'vue'
import { createMemoryHistory, createRouter, type Router } from 'vue-router'
import WaitNotice from './WaitNotice.vue'
import type { WaitListed } from '../types'

const wait = (id: number, change: Partial<WaitListed> = {}): WaitListed => ({
  id, node_id: 'review', kind: 'person', round: 1, rounds: 3, question: 'Publish this?', shown: null, due_at: '2026-12-13T14:20:00Z', answer: null, note: null,
  answered_by: null, answered_at: null, resumed_at: null, step: 3, waiting_since: '2026-12-10T07:00:41Z', run_id: 2040 + id, flow: { slug: 'daily-news', name: 'Daily news' }, ...change,
})

let app: App | null = null
let router: Router

beforeEach(() => {
  vi.useFakeTimers({ toFake: ['setTimeout', 'clearTimeout'] })
})

afterEach(() => {
  app?.unmount()
  app = null
  document.body.innerHTML = ''
  vi.useRealTimers()
})

/** The notice after a page with a heading and a button; `state.waits` is what is new, taken away by `seen`, which `seen` counts. */
async function draw(waits: WaitListed[] = []) {
  const state = reactive<{ waits: WaitListed[]; seen: number }>({ waits, seen: 0 })
  const root = document.createElement('div')
  document.body.append(root)
  const page = { render: () => h('main', [h('h1', 'Flows'), h('button', { id: 'before' }, 'Before')]) }
  router = createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: '/', component: page },
      { path: '/runs', name: 'runs', component: page },
      { path: '/runs/:id', name: 'run', component: page },
    ],
  })
  await router.push('/')
  app = createApp({
    render: () => [
      h(page),
      h(WaitNotice, {
        waits: state.waits,
        left: false,
        onSeen: () => {
          state.seen += 1
          state.waits = []
        },
      }),
    ],
  })
  app.use(router)
  app.mount(root)
  await spoken()

  return { state, region: () => root.querySelector('[role="status"]'), link: () => root.querySelector('a')!, close: () => root.querySelector<HTMLButtonElement>('[role="status"] button')! }
}

/** The moment after which the region, in the page by then, is given its words. */
async function spoken(): Promise<void> {
  await nextTick()
  vi.runAllTimers()
  await nextTick()
}

const lines = (region: Element | null) => [...(region?.querySelectorAll('p') ?? [])].map((p) => p.textContent?.trim())

describe('WaitNotice: the words', () => {
  it('says of one wait its flow, what is asked, the round and the limit, and leads to the run', async () => {
    const { region, link, close } = await draw([wait(8)])

    expect(lines(region())).toEqual(['Daily news waits for an answer', 'Publish this?', 'Round 1 of 4, until 13 Dec, 14:20 UTC'])
    expect(link().textContent?.trim()).toBe('Open run 2048')
    expect(link().getAttribute('href')).toBe('/runs/2048')
    expect(close().getAttribute('aria-label')).toBe('Close this notice')
  })

  it.each([
    ['a host\'s own wait, with no rounds and no question', { rounds: null, question: null }, ['Daily news waits for an answer', 'Round 1, until 13 Dec, 14:20 UTC']],
    ['one whose flow is gone, with no limit', { flow: null, due_at: null }, ['A run waits for an answer', 'Publish this?', 'Round 1 of 4']],
  ])('says of %s what is known', async (_of, change, said) => {
    const { region } = await draw([wait(8, change)])
    expect(lines(region())).toEqual(said)
  })

  it('says of several how many and which is the newest, and leads to the runs that wait', async () => {
    const { region, link, state } = await draw([wait(9), wait(8), wait(7)])

    expect(lines(region())).toEqual(['3 runs wait for an answer', 'The newest is Daily news: Publish this?', 'Since you last looked'])
    expect(link().textContent?.trim()).toBe('See what waits')
    expect(link().getAttribute('href')).toBe('/runs?status=waiting')

    state.waits = [wait(9, { question: null }), wait(8)]
    await nextTick()
    expect(lines(region())[1]).toBe('The newest is Daily news.')
    state.waits = [wait(9, { flow: null }), wait(8)]
    await nextTick()
    expect(lines(region())[1]).toBe('The newest is run 2049: Publish this?')
  })
})

describe('WaitNotice: the region', () => {
  it('is in no page that has had nothing to say; it comes empty, is given its words, and stays', async () => {
    const { region, state } = await draw()
    expect(region()).toBeNull()

    state.waits = [wait(8)]
    await nextTick()
    expect(region()?.textContent).toBe('')
    await spoken()
    expect(lines(region())).toHaveLength(3)

    state.waits = []
    await nextTick()
    expect(region()?.textContent).toBe('')
  })
})

describe('WaitNotice: read again', () => {
  it('leaves the region untouched when a read brings nothing new, so that it is heard once', async () => {
    const { region, state } = await draw([wait(9), wait(8)])
    const changes = vi.fn()
    new MutationObserver(changes).observe(region()!, { subtree: true, childList: true, characterData: true, attributes: true })

    state.waits = [wait(9), wait(8)]
    await spoken()
    expect(changes).not.toHaveBeenCalled()

    state.waits = [wait(10), wait(9), wait(8)]
    await spoken()
    expect(changes).toHaveBeenCalled()
  })
})

describe('WaitNotice: closed or followed', () => {
  it('takes no focus when it comes, and gives it back to where it was when it is closed', async () => {
    const { state, close, region } = await draw()
    const before = document.querySelector<HTMLElement>('#before')!
    before.focus()
    state.waits = [wait(8)]
    await spoken()
    expect(document.activeElement).toBe(before)

    close().focus()
    close().click()
    await spoken()
    expect(state.seen).toBe(1)
    expect(region()?.textContent).toBe('')
    expect(document.activeElement).toBe(before)
  })

  it('leaves the focus at the page\'s heading when it goes with it and nothing had it before', async () => {
    const { state, link } = await draw([wait(8)])
    link().focus()
    state.waits = []
    await spoken()
    expect(document.activeElement).toBe(document.querySelector('h1'))
  })

  it('is seen once its link is followed, and not when leaving the page was refused', async () => {
    const { state, link } = await draw([wait(9), wait(8)])
    const stop = router.beforeEach(() => false)
    link().click()
    await vi.waitFor(() => expect(router.currentRoute.value.path).toBe('/'))
    await spoken()
    expect(state.seen).toBe(0)

    stop()
    link().click()
    await vi.waitFor(() => expect(state.seen).toBe(1))
    expect(router.currentRoute.value.fullPath).toBe('/runs?status=waiting')
  })
})
