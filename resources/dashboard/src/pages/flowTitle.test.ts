import { expect, it, vi } from 'vitest'
import { configuredAt, mountsApps, openPage, settleTimers } from '../testing'

const { get } = vi.hoisted(() => ({ get: vi.fn() }))

vi.mock('../api', async (original) => ({ ...(await original<typeof import('../api')>()), get }))

configuredAt()
const { router } = await import('../router')
const { mount } = mountsApps()

// Fails without: the title set by the flow's name once it is read, and again after the router titles another address of the page by the slug.
it.each([
  ['settings-changes', 'Changes of the settings of The news · Plexus'],
  ['case-changes', 'Changes of the cases of The news · Plexus'],
  ['cases', 'The cases of The news · Plexus'],
  ['conversations', 'The conversations of The news · Plexus'],
])('the page %s of a flow is titled by its name, also at another address of its own, and leaves the next page its title', async (page, title) => {
  // One body for whatever a page reads: the flow with its name, and nothing in any list.
  get.mockReset().mockResolvedValue({ flow: { slug: 'news', name: 'The news' }, data: [], next_page: null, threads: [], page: 1, pages: 1, total: 0, set: null, checks: [], problems: [], changes: [], can_change: false })
  await openPage(mount, router, `/flows/news/${page}`)
  expect(document.title).toBe(title)

  await router.push(`/flows/news/${page}?page=2`)
  await settleTimers()
  expect(document.title).toBe(title)

  await router.push('/nowhere')
  await settleTimers()
  expect(document.title).toBe('Not found · Plexus')
})
