import { beforeEach, describe, expect, it, vi } from 'vitest'
import { ApiError } from '../api'
import { configuredAt, drawnHtml, mountsApps, openPage, settleTimers, words } from '../testing'
import { foot, requestsOf } from './testing'

const { get } = vi.hoisted(() => ({ get: vi.fn() }))

vi.mock('../api', async (original) => ({ ...(await original<typeof import('../api')>()), get }))

configuredAt()
const { router } = await import('../router')
const { mount } = mountsApps()

const ADDRESS = '/settings/changes'
const by = { at: '2026-12-05T10:12:00Z', actor: 'ada@example.com', via: 'dashboard' }
const DATA = [
  { ...by, subject: 'Model gpt-x', before: null, after: { provider: 'openai', temperature: null, off: false, default: false, added: false } },
  { ...by, subject: 'Runs are kept, days', before: null, after: 30 },
  { at: '2026-12-04T09:00:00Z', actor: null, via: 'console', subject: 'The most steps a run may take', before: 50, after: 80 },
]

const open = (address = ADDRESS) => openPage(mount, router, address)
const requests = requestsOf(get)

beforeEach(() => {
  get.mockReset()
})

describe('SettingsHistory: the saves of the settings', () => {
  // Fails without: each save's frame, its table named by its line, the id in the mono face, the muted "was" and the semibold "became".
  it('draws a page of saves', async () => {
    get.mockResolvedValue({ data: DATA, next_page: null })
    const root = await open()

    expect(drawnHtml(root)).toMatchInlineSnapshot(`
      "<div class="flex w-full max-w-[1120px] min-w-0 flex-col gap-5">
      <div class="flex flex-col gap-1.5">
      <nav aria-label="Breadcrumb" class="flex min-w-0 flex-wrap items-center gap-2 text-muted">
      <a href="/plexus/settings" class="text-muted no-underline">Settings</a>
      <span aria-hidden="true" class="text-line-strong">/</span>
      <span class="text-ink">Changes</span>
      </nav>
      <h1 class="m-0 text-2xl font-bold leading-8">Changes of the settings</h1>
      <p class="m-0 max-w-[80ch] text-muted"> Every save, newest first, from the Settings page. Each says who saved, and what each setting was and became. "config" means the value of <span class="font-mono text-[13px]">config/plexus.php</span> at the time. </p>
      </div>
      <p role="status" class="sr-only">
      </p>
      <ol role="list" class="m-0 flex list-none flex-col gap-3 p-0">
      <li class="flex min-w-0 flex-col gap-2 rounded-xl border border-line bg-surface px-5 py-4 max-sm:px-4">
      <p id="v-0-save-0" class="m-0 flex flex-wrap gap-x-2">
      <b class="font-semibold">5 Dec 2026, 10:12 UTC</b>
      <span class="text-muted min-w-0 [overflow-wrap:anywhere]">by ada@example.com, in the dashboard</span>
      </p>
      <table aria-labelledby="v-0-save-0" class="w-full border-collapse text-left">
      <thead>
      <tr class="text-muted">
      <th scope="col" class="px-3 py-2 align-top [overflow-wrap:anywhere] first:pl-0 last:pr-0 w-[34%] font-medium">Setting</th>
      <th scope="col" class="px-3 py-2 align-top [overflow-wrap:anywhere] first:pl-0 last:pr-0 w-[33%] font-medium">Was</th>
      <th scope="col" class="px-3 py-2 align-top [overflow-wrap:anywhere] first:pl-0 last:pr-0 w-[33%] font-medium">Became</th>
      </tr>
      </thead>
      <tbody>
      <tr class="border-t border-line">
      <td class="px-3 py-2 align-top [overflow-wrap:anywhere] first:pl-0 last:pr-0">Model <span class="font-mono text-[13px]">gpt-x</span>
      </td>
      <td class="px-3 py-2 align-top [overflow-wrap:anywhere] first:pl-0 last:pr-0 text-muted">no provider set here</td>
      <td class="px-3 py-2 align-top [overflow-wrap:anywhere] first:pl-0 last:pr-0 font-semibold">provider openai</td>
      </tr>
      <tr class="border-t border-line">
      <td class="px-3 py-2 align-top [overflow-wrap:anywhere] first:pl-0 last:pr-0">Runs are kept, days</td>
      <td class="px-3 py-2 align-top [overflow-wrap:anywhere] first:pl-0 last:pr-0 text-muted">config</td>
      <td class="px-3 py-2 align-top [overflow-wrap:anywhere] first:pl-0 last:pr-0 font-semibold">30</td>
      </tr>
      </tbody>
      </table>
      </li>
      <li class="flex min-w-0 flex-col gap-2 rounded-xl border border-line bg-surface px-5 py-4 max-sm:px-4">
      <p id="v-0-save-1" class="m-0 flex flex-wrap gap-x-2">
      <b class="font-semibold">4 Dec 2026, 09:00 UTC</b>
      <span class="text-muted min-w-0 [overflow-wrap:anywhere]">by nobody named, from the console</span>
      </p>
      <table aria-labelledby="v-0-save-1" class="w-full border-collapse text-left">
      <thead>
      <tr class="text-muted">
      <th scope="col" class="px-3 py-2 align-top [overflow-wrap:anywhere] first:pl-0 last:pr-0 w-[34%] font-medium">Setting</th>
      <th scope="col" class="px-3 py-2 align-top [overflow-wrap:anywhere] first:pl-0 last:pr-0 w-[33%] font-medium">Was</th>
      <th scope="col" class="px-3 py-2 align-top [overflow-wrap:anywhere] first:pl-0 last:pr-0 w-[33%] font-medium">Became</th>
      </tr>
      </thead>
      <tbody>
      <tr class="border-t border-line">
      <td class="px-3 py-2 align-top [overflow-wrap:anywhere] first:pl-0 last:pr-0">The most steps a run may take</td>
      <td class="px-3 py-2 align-top [overflow-wrap:anywhere] first:pl-0 last:pr-0 text-muted">50</td>
      <td class="px-3 py-2 align-top [overflow-wrap:anywhere] first:pl-0 last:pr-0 font-semibold">80</td>
      </tr>
      </tbody>
      </table>
      </li>
      </ol>
      <p class="m-0 text-muted">Fifty to a page. A change is never pruned.</p>
      </div>"
    `)
    expect(requests()).toEqual(['settings/changes'])
    expect(document.title).toBe('Changes of the settings · Plexus')
  })

  // Fails without: the links between the pages, under the list, the address and the read of the page they lead to, and the focus on its heading.
  it('goes from page to page', async () => {
    get.mockResolvedValue({ data: DATA, next_page: 3 })
    const root = await open(`${ADDRESS}?page=2`)

    expect([...root.querySelectorAll('nav[aria-label="Pages"] a')].map((link) => [link.textContent, link.getAttribute('href')])).toEqual([
      ['Newer changes', '/plexus/settings/changes'],
      ['Older changes', '/plexus/settings/changes?page=3'],
    ])
    expect(foot(root)).toBe('Fifty to a page, with "Older changes" below. A change is never pruned.')
    expect([...root.querySelectorAll('ol[role="list"], nav[aria-label="Pages"]')].map((one) => one.tagName)).toEqual(['OL', 'NAV'])

    root.querySelector<HTMLElement>('nav[aria-label="Pages"] a:last-child')!.click()
    await settleTimers()

    expect(requests()).toEqual(['settings/changes?page=2', 'settings/changes?page=3'])
    expect(document.activeElement).toBe(root.querySelector('h1'))
  })

  // Fails without: the page's own words where no change is recorded, on the first page and on one past the end.
  it.each([
    ['', 'No change of the settings is recorded.', 0],
    ['?page=4', 'This page holds no change: the changes end on an earlier page.', 1],
  ])('says that the address with "%s" holds no change', async (query, sentence, links) => {
    get.mockResolvedValue({ data: [], next_page: null })
    const root = await open(`${ADDRESS}${query}`)

    expect([...root.querySelectorAll('main > div > p:not([role])')].map((line) => line.textContent)).toEqual([sentence, 'Fifty to a page. A change is never pruned.'])
    expect(root.querySelectorAll('ol[role="list"], table')).toHaveLength(0)
    expect(root.querySelectorAll('nav[aria-label="Pages"] a')).toHaveLength(links)
  })

  // Fails without: only the page's state while the saves are not read, or were refused.
  it.each([
    ['loading', () => new Promise(() => {}), 'Reading…'],
    ['forbidden', () => Promise.reject(new ApiError(403)), 'You may not view this.'],
    ['failed', () => Promise.reject(new ApiError(500)), 'The dashboard could not read this. Reload the page.'],
  ])('draws no list of a read that is %s', async (_, answer, sentence) => {
    get.mockImplementation(answer)
    const root = await open()

    expect(words(root.querySelector('[role="status"]'))).toBe(sentence)
    expect([...root.querySelector('main > div')!.children].map((child) => child.tagName)).toEqual(['DIV', 'P'])
  })
})
