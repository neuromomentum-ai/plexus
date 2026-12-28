import { beforeEach, describe, expect, it, vi } from 'vitest'
import { ApiError } from '../api'
import { configuredAt, drawnHtml, mountsApps, openPage, settleTimers, words } from '../testing'
import { foot, requestsOf } from './testing'

const { get } = vi.hoisted(() => ({ get: vi.fn() }))

vi.mock('../api', async (original) => ({ ...(await original<typeof import('../api')>()), get }))

configuredAt()
const { router } = await import('../router')
const { mount } = mountsApps()

const ADDRESS = '/flows/news/settings-changes'
const DATA = [
  { id: 12, at: '2026-12-05T10:12:00Z', actor: 'ada@example.com', via: 'dashboard', changes: [
    { key: 'budget', was: null, became: { day: 5, month: 50, usd_rate: 0.9, currency: 'EUR' } },
    { key: 'other', was: 1, became: 2 },
  ] },
  { id: 9, at: '2026-12-04T09:00:00Z', actor: null, via: 'console', changes: [{ key: 'budget', was: { day: 5, month: 50, usd_rate: 0.9 }, became: null }] },
]
const FLOW = { flow: { slug: 'news', name: 'The news' }, fences: { settings: { budget: { currency: 'EUR' } } } }

/** Answers the list's reads with `answer` and the flow's read with the flow. */
const answers = (answer: () => Promise<unknown>) => get.mockImplementation((path: string) => (path.includes('settings-changes') ? answer() : Promise.resolve(FLOW)))
const open = (address = ADDRESS) => openPage(mount, router, address)
const requests = requestsOf(get)

beforeEach(() => {
  get.mockReset()
})

describe("SettingsChanges: the saves of a flow's settings", () => {
  // Fails without: each save's frame, its table named by its line, and a "was" that is muted only where there was none.
  it('draws a page of saves', async () => {
    answers(async () => ({ data: DATA, next_page: null }))
    const root = await open()

    expect(drawnHtml(root)).toMatchInlineSnapshot(`
      "<div class="flex w-full max-w-[1120px] min-w-0 flex-col gap-5">
      <div class="flex flex-col gap-1.5">
      <nav aria-label="Breadcrumb" class="flex min-w-0 flex-wrap items-center gap-2 text-muted">
      <a href="/plexus/flows" class="text-muted no-underline">Flows</a>
      <span aria-hidden="true" class="text-line-strong">/</span>
      <a href="/plexus/flows/news/versions" class="text-muted no-underline min-w-0 [overflow-wrap:anywhere]">The news</a>
      <span aria-hidden="true" class="text-line-strong">/</span>
      <span class="text-ink">Changes of its settings</span>
      </nav>
      <h1 class="m-0 text-2xl font-bold leading-8 [overflow-wrap:anywhere]">Changes of the settings of The news</h1>
      <p class="m-0 max-w-[80ch] text-muted">Every save of the flow's settings, newest first: its fences and its times, from this page, the console or the application's code. Each says who saved, and what each setting was and became.</p>
      </div>
      <p role="status" class="sr-only">
      </p>
      <ol role="list" class="m-0 flex list-none flex-col gap-3 p-0">
      <li class="flex min-w-0 flex-col gap-2 rounded-xl border border-line bg-surface px-[18px] py-4">
      <p id="v-0-change-12" class="m-0 flex flex-wrap gap-x-2">
      <b class="font-semibold">5 Dec 2026, 10:12 UTC</b>
      <span class="text-muted min-w-0 [overflow-wrap:anywhere]">by ada@example.com, in the dashboard</span>
      </p>
      <table aria-labelledby="v-0-change-12" class="w-full border-collapse text-left">
      <thead>
      <tr class="text-muted">
      <th scope="col" class="px-3 py-2 align-top [overflow-wrap:anywhere] first:pl-0 last:pr-0 w-[30%] font-medium">Setting</th>
      <th scope="col" class="px-3 py-2 align-top [overflow-wrap:anywhere] first:pl-0 last:pr-0 w-[35%] font-medium">Was</th>
      <th scope="col" class="px-3 py-2 align-top [overflow-wrap:anywhere] first:pl-0 last:pr-0 w-[35%] font-medium">Became</th>
      </tr>
      </thead>
      <tbody>
      <tr class="border-t border-line">
      <td class="px-3 py-2 align-top [overflow-wrap:anywhere] first:pl-0 last:pr-0 font-medium">The budget</td>
      <td class="px-3 py-2 align-top [overflow-wrap:anywhere] first:pl-0 last:pr-0 text-muted">none</td>
      <td class="px-3 py-2 align-top [overflow-wrap:anywhere] first:pl-0 last:pr-0">5.00 EUR a day and 50.00 EUR a month, at 0.9 EUR to the dollar</td>
      </tr>
      <tr class="border-t border-line">
      <td class="px-3 py-2 align-top [overflow-wrap:anywhere] first:pl-0 last:pr-0 font-medium">other</td>
      <td class="px-3 py-2 align-top [overflow-wrap:anywhere] first:pl-0 last:pr-0">1</td>
      <td class="px-3 py-2 align-top [overflow-wrap:anywhere] first:pl-0 last:pr-0">2</td>
      </tr>
      </tbody>
      </table>
      </li>
      <li class="flex min-w-0 flex-col gap-2 rounded-xl border border-line bg-surface px-[18px] py-4">
      <p id="v-0-change-9" class="m-0 flex flex-wrap gap-x-2">
      <b class="font-semibold">4 Dec 2026, 09:00 UTC</b>
      <span class="text-muted min-w-0 [overflow-wrap:anywhere]">by nobody named, from the console</span>
      </p>
      <table aria-labelledby="v-0-change-9" class="w-full border-collapse text-left">
      <thead>
      <tr class="text-muted">
      <th scope="col" class="px-3 py-2 align-top [overflow-wrap:anywhere] first:pl-0 last:pr-0 w-[30%] font-medium">Setting</th>
      <th scope="col" class="px-3 py-2 align-top [overflow-wrap:anywhere] first:pl-0 last:pr-0 w-[35%] font-medium">Was</th>
      <th scope="col" class="px-3 py-2 align-top [overflow-wrap:anywhere] first:pl-0 last:pr-0 w-[35%] font-medium">Became</th>
      </tr>
      </thead>
      <tbody>
      <tr class="border-t border-line">
      <td class="px-3 py-2 align-top [overflow-wrap:anywhere] first:pl-0 last:pr-0 font-medium">The budget</td>
      <td class="px-3 py-2 align-top [overflow-wrap:anywhere] first:pl-0 last:pr-0">5.00 EUR a day and 50.00 EUR a month, at 0.9 EUR to the dollar</td>
      <td class="px-3 py-2 align-top [overflow-wrap:anywhere] first:pl-0 last:pr-0">none</td>
      </tr>
      </tbody>
      </table>
      </li>
      </ol>
      <p class="m-0 text-muted">Fifty to a page. A change is kept as long as the flow is.</p>
      </div>"
    `)
    expect(requests()).toEqual(['flows/news/settings-changes', 'flows/news'])
    expect(document.title).toBe('Changes of the settings of The news · Plexus')
  })

  // Fails without: the links between the pages, under the list, the address and the read of the page they lead to, and the focus on its heading.
  it('goes from page to page', async () => {
    answers(async () => ({ data: DATA, next_page: 3 }))
    const root = await open(`${ADDRESS}?page=2`)

    expect([...root.querySelectorAll('nav[aria-label="Pages"] a')].map((link) => [link.textContent, link.getAttribute('href')])).toEqual([
      ['Newer changes', '/plexus/flows/news/settings-changes'],
      ['Older changes', '/plexus/flows/news/settings-changes?page=3'],
    ])
    expect(foot(root)).toBe('Fifty to a page, with "Older changes" below. A change is kept as long as the flow is.')
    expect([...root.querySelectorAll('ol[role="list"], nav[aria-label="Pages"]')].map((one) => one.tagName)).toEqual(['OL', 'NAV'])

    root.querySelector<HTMLElement>('nav[aria-label="Pages"] a:last-child')!.click()
    await settleTimers()

    expect(requests()).toEqual(['flows/news/settings-changes?page=2', 'flows/news', 'flows/news/settings-changes?page=3'])
    expect(document.activeElement).toBe(root.querySelector('h1'))
  })

  // Fails without: the page's own words where no change is recorded, on the first page and on one past the end.
  it.each([
    ['', 'No change of its settings is recorded.', 0],
    ['?page=4', 'This page holds no change: the changes end on an earlier page.', 1],
  ])('says that the address with "%s" holds no change', async (query, sentence, links) => {
    answers(async () => ({ data: [], next_page: null }))
    const root = await open(`${ADDRESS}${query}`)

    expect([...root.querySelectorAll('main > div > p:not([role])')].map((line) => line.textContent)).toEqual([sentence, 'Fifty to a page. A change is kept as long as the flow is.'])
    expect(root.querySelectorAll('ol[role="list"], table')).toHaveLength(0)
    expect(root.querySelectorAll('nav[aria-label="Pages"] a')).toHaveLength(links)
  })

  // Fails without: only the page's state while the saves are not read, or were refused.
  it.each([
    ['loading', () => new Promise(() => {}), 'Reading…'],
    ['forbidden', () => Promise.reject(new ApiError(403)), 'You may not view this.'],
    ['failed', () => Promise.reject(new ApiError(500)), 'The dashboard could not read this. Reload the page.'],
  ])('draws no list of a read that is %s', async (_, answer, sentence) => {
    answers(answer)
    const root = await open()

    expect(words(root.querySelector('[role="status"]'))).toBe(sentence)
    expect([...root.querySelector('main > div')!.children].map((child) => child.tagName)).toEqual(['DIV', 'P'])
  })
})
