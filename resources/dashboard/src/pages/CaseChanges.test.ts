import { beforeEach, describe, expect, it, vi } from 'vitest'
import { ApiError } from '../api'
import { configuredAt, drawnHtml, mountsApps, openPage, settleTimers, words } from '../testing'
import { foot, requestsOf } from './testing'

const { get } = vi.hoisted(() => ({ get: vi.fn() }))

vi.mock('../api', async (original) => ({ ...(await original<typeof import('../api')>()), get }))

configuredAt()
const { router } = await import('../router')
const { mount } = mountsApps()

describe('CaseChanges: a case as it was', () => {
  // Fails without: a check's option read by the label its field has in the registry, as the case's own page reads it.
  it('reads a check option by its field label', async () => {
    const one = { id: 'a', group: 'g', turns: ['hi'], checks: [{ use: 'contains', phrases: ['red'] }], good: [], bad: [] }

    get.mockImplementation(async (path: string) => {
      if (path.includes('case-changes')) {
        return { id: 7, hash: null, set: { runs: 1, groups: [{ name: 'g', kind: 'k', threshold: 1 }], judge: null, cases: [one] } }
      }

      if (path.endsWith('/cases')) {
        return { set: null, stamp: null, problems: [], checks: [{ name: 'contains', requires: [], validates: true, fields: [{ key: 'phrases', label: 'Phrases to find', kind: 'list' }] }], judge_fields: [], changes: [], can_change: false, active: null }
      }

      return { flow: { slug: 'x', name: 'X', active_version: null, latest_version: null } }
    })
    const root = await openPage(mount, router, '/flows/x/case-changes?change=7')

    await vi.waitFor(() => expect(root.textContent).toContain('Phrases to find'))
  })

  // Fails without: the history reading the efforts the registry names, as the case set's own page does.
  it("names the judge's effort in the set's summary", async () => {
    const judge = { model: 'm', provider: 'anthropic', instructions: 'i', options: { thinking: { effort: 'low' } } }

    get.mockImplementation(async (path: string) => {
      if (path.includes('case-changes')) {
        return { id: 7, hash: null, set: { runs: 1, groups: [{ name: 'g', kind: 'k', threshold: 1 }], judge, cases: [] } }
      }

      if (path === 'registry') {
        return { model_efforts: [{ model: 'm', provider: 'anthropic', path: ['thinking', 'effort'], values: ['low', 'high'] }] }
      }

      return path.endsWith('/cases') ? { set: null, checks: [] } : { flow: { slug: 'x', name: 'X' } }
    })
    const root = await openPage(mount, router, '/flows/x/case-changes?change=7')

    await vi.waitFor(() => expect(root.textContent).toContain('effort low'))
  })
})

const ADDRESS = '/flows/news/case-changes'
const DATA = [
  { id: 12, at: '2026-12-05T10:12:00Z', actor: 'ada@example.com', via: 'dashboard', hash_before: 'a'.repeat(64), hash_after: 'b'.repeat(64), changes: [
    { what: 'The case a, its turns', was: '1', became: '2' },
    { what: 'The judge', was: 'none', became: 'model m' },
  ] },
  { id: 9, at: '2026-12-04T09:00:00Z', actor: null, via: 'console', hash_before: null, hash_after: 'a'.repeat(64), changes: [{ what: 'The set', was: 'none', became: '1 case' }] },
]
const FLOW = { flow: { slug: 'news', name: 'The news' } }

/** Answers the list's reads with `answer` and the flow's read with the flow. */
const answers = (answer: () => Promise<unknown>) => get.mockImplementation((path: string) => (path.includes('case-changes') ? answer() : Promise.resolve(FLOW)))
const open = (address = ADDRESS) => openPage(mount, router, address)
const requests = requestsOf(get)

beforeEach(() => {
  get.mockReset()
})

describe("CaseChanges: the saves of a flow's cases", () => {
  // Fails without: each save's frame, its table named by its line, the hash in the mono face, and the link to the case as it was, only where there was a set.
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
      <a href="/plexus/flows/news/cases" class="text-muted no-underline">Its cases</a>
      <span aria-hidden="true" class="text-line-strong">/</span>
      <span class="text-ink">Changes of its cases</span>
      </nav>
      <h1 class="m-0 text-2xl font-bold leading-8 [overflow-wrap:anywhere]">Changes of the cases of The news</h1>
      <p class="m-0 max-w-[80ch] text-muted">Every save of the flow's cases, newest first, from this page, the console or the application's code, with the set's hash before and after: an evaluation counts only for the set it was made on.</p>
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
      <th scope="col" class="px-3 py-2 align-top [overflow-wrap:anywhere] first:pl-0 last:pr-0 w-[40%] font-medium">What</th>
      <th scope="col" class="px-3 py-2 align-top [overflow-wrap:anywhere] first:pl-0 last:pr-0 w-[30%] font-medium">Was</th>
      <th scope="col" class="px-3 py-2 align-top [overflow-wrap:anywhere] first:pl-0 last:pr-0 w-[30%] font-medium">Became</th>
      </tr>
      </thead>
      <tbody>
      <tr class="border-t border-line">
      <td class="px-3 py-2 align-top [overflow-wrap:anywhere] first:pl-0 last:pr-0 font-medium">The case a, its turns</td>
      <td class="px-3 py-2 align-top [overflow-wrap:anywhere] first:pl-0 last:pr-0">1</td>
      <td class="px-3 py-2 align-top [overflow-wrap:anywhere] first:pl-0 last:pr-0">2</td>
      </tr>
      <tr class="border-t border-line">
      <td class="px-3 py-2 align-top [overflow-wrap:anywhere] first:pl-0 last:pr-0 font-medium">The judge</td>
      <td class="px-3 py-2 align-top [overflow-wrap:anywhere] first:pl-0 last:pr-0 text-muted">none</td>
      <td class="px-3 py-2 align-top [overflow-wrap:anywhere] first:pl-0 last:pr-0">model m</td>
      </tr>
      <tr class="border-t border-line">
      <td class="px-3 py-2 align-top [overflow-wrap:anywhere] first:pl-0 last:pr-0 font-medium">The set's hash</td>
      <td class="px-3 py-2 align-top [overflow-wrap:anywhere] first:pl-0 last:pr-0 font-mono text-[13px]">aaaaaa…aaaa</td>
      <td class="px-3 py-2 align-top [overflow-wrap:anywhere] first:pl-0 last:pr-0 font-mono text-[13px]">bbbbbb…bbbb</td>
      </tr>
      </tbody>
      </table>
      <p class="m-0">
      <a aria-current="page" href="/plexus/flows/news/case-changes?change=12" class="router-link-active router-link-exact-active text-ink underline">Show the case as it was</a>
      </p>
      </li>
      <li class="flex min-w-0 flex-col gap-2 rounded-xl border border-line bg-surface px-[18px] py-4">
      <p id="v-0-change-9" class="m-0 flex flex-wrap gap-x-2">
      <b class="font-semibold">4 Dec 2026, 09:00 UTC</b>
      <span class="text-muted min-w-0 [overflow-wrap:anywhere]">by nobody named, from the console</span>
      </p>
      <table aria-labelledby="v-0-change-9" class="w-full border-collapse text-left">
      <thead>
      <tr class="text-muted">
      <th scope="col" class="px-3 py-2 align-top [overflow-wrap:anywhere] first:pl-0 last:pr-0 w-[40%] font-medium">What</th>
      <th scope="col" class="px-3 py-2 align-top [overflow-wrap:anywhere] first:pl-0 last:pr-0 w-[30%] font-medium">Was</th>
      <th scope="col" class="px-3 py-2 align-top [overflow-wrap:anywhere] first:pl-0 last:pr-0 w-[30%] font-medium">Became</th>
      </tr>
      </thead>
      <tbody>
      <tr class="border-t border-line">
      <td class="px-3 py-2 align-top [overflow-wrap:anywhere] first:pl-0 last:pr-0 font-medium">The set</td>
      <td class="px-3 py-2 align-top [overflow-wrap:anywhere] first:pl-0 last:pr-0 text-muted">none</td>
      <td class="px-3 py-2 align-top [overflow-wrap:anywhere] first:pl-0 last:pr-0">1 case</td>
      </tr>
      <tr class="border-t border-line">
      <td class="px-3 py-2 align-top [overflow-wrap:anywhere] first:pl-0 last:pr-0 font-medium">The set's hash</td>
      <td class="px-3 py-2 align-top [overflow-wrap:anywhere] first:pl-0 last:pr-0 text-muted font-mono text-[13px]">none</td>
      <td class="px-3 py-2 align-top [overflow-wrap:anywhere] first:pl-0 last:pr-0 font-mono text-[13px]">aaaaaa…aaaa</td>
      </tr>
      </tbody>
      </table>
      </li>
      </ol>
      <p class="m-0 text-muted">Fifty to a page. A change is kept as long as the flow is. The cases as they were are in the change: "Show the case as it was" opens it read-only.</p>
      </div>"
    `)
    expect(requests()).toEqual(['flows/news/case-changes', 'flows/news'])
    expect(document.title).toBe('Changes of the cases of The news · Plexus')
  })

  // Fails without: the links between the pages, under the list, the address and the read of the page they lead to, and the focus on its heading.
  it('goes from page to page', async () => {
    answers(async () => ({ data: DATA, next_page: 3 }))
    const root = await open(`${ADDRESS}?page=2`)

    expect([...root.querySelectorAll('nav[aria-label="Pages"] a')].map((link) => [link.textContent, link.getAttribute('href')])).toEqual([
      ['Newer changes', '/plexus/flows/news/case-changes'],
      ['Older changes', '/plexus/flows/news/case-changes?page=3'],
    ])
    expect(foot(root)).toBe('Fifty to a page, with "Older changes" below. A change is kept as long as the flow is. The cases as they were are in the change: "Show the case as it was" opens it read-only.')
    expect([...root.querySelectorAll('ol[role="list"], nav[aria-label="Pages"]')].map((one) => one.tagName)).toEqual(['OL', 'NAV'])

    root.querySelector<HTMLElement>('nav[aria-label="Pages"] a:last-child')!.click()
    await settleTimers()

    expect(requests()).toEqual(['flows/news/case-changes?page=2', 'flows/news', 'flows/news/case-changes?page=3'])
    expect(document.activeElement).toBe(root.querySelector('h1'))
  })

  // Fails without: the first page read for an address that names no page above it, and the first of two named.
  it.each([
    ['?page=', ''],
    ['?page', ''],
    ['?page=0', ''],
    ['?page=-2', ''],
    ['?page=1.5', ''],
    ['?page=abc', ''],
    ['?page=%203%20', '?page=3'],
    ['?page=3&page=4', '?page=3'],
    ['?page=&page=4', ''],
    ['?page=1000000000000000000000000', '?page=1e+24'],
  ])('at %s reads the page %s', async (query, read) => {
    answers(async () => ({ data: DATA, next_page: null }))
    await open(`${ADDRESS}${query}`)

    expect(requests()[0]).toBe(`flows/news/case-changes${read}`)
  })

  // Fails without: the page's own words where no change is recorded, on the first page and on one past the end.
  it.each([
    ['', 'No change of its cases is recorded.', 0],
    ['?page=4', 'This page holds no change: the changes end on an earlier page.', 1],
  ])('says that the address with "%s" holds no change', async (query, sentence, links) => {
    answers(async () => ({ data: [], next_page: null }))
    const root = await open(`${ADDRESS}${query}`)

    expect([...root.querySelectorAll('main > div > p:not([role])')].map((line) => line.textContent)).toEqual([sentence, 'Fifty to a page. A change is kept as long as the flow is. The cases as they were are in the change: "Show the case as it was" opens it read-only.'])
    expect(root.querySelectorAll('ol[role="list"], table')).toHaveLength(0)
    expect(root.querySelectorAll('nav[aria-label="Pages"] a')).toHaveLength(links)
  })

  // Fails without: only the page's state while the saves are not read, or were refused.
  it.each([
    ['loading', () => new Promise(() => {}), 'Reading…'],
    ['forbidden', () => Promise.reject(new ApiError(403)), "Reading a flow's cases needs a permission you do not have."],
    ['failed', () => Promise.reject(new ApiError(500)), 'The dashboard could not read this. Reload the page.'],
  ])('draws no list of a read that is %s', async (_, answer, sentence) => {
    answers(answer)
    const root = await open()

    expect(words(root.querySelector('[role="status"]'))).toBe(sentence)
    expect([...root.querySelector('main > div')!.children].map((child) => child.tagName)).toEqual(['DIV', 'P'])
  })
})
