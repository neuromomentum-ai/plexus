import { describe, expect, it } from 'vitest'
import { h } from 'vue'
import { createMemoryHistory, createRouter } from 'vue-router'
import ChangePager from './ChangePager.vue'
import { mountsApps } from '../testing'

const { mount } = mountsApps()

async function drawn(page: number, next: number | null): Promise<HTMLElement> {
  const router = createRouter({ history: createMemoryHistory(), routes: [{ path: '/flows/:slug/changes', name: 'changes', component: { render: () => null } }] })
  await router.push('/flows/news/changes')
  const props = { route: 'changes', params: { slug: 'news' }, page, next, newer: 'Newer', older: 'Older' }
  const { root } = mount({ render: () => h(ChangePager, props) }, { before: (app) => app.use(router) })

  return root
}

describe('ChangePager', () => {
  // Fails without: the pager's links, so a page of changes cannot reach its newer or older page.
  it('links the newer page and the older page that exist, and draws no nav when there are none', async () => {
    const middle = await drawn(2, 3)

    expect([...middle.querySelectorAll('a')].map((link) => [link.textContent, link.getAttribute('href')])).toEqual([['Newer', '/flows/news/changes'], ['Older', '/flows/news/changes?page=3']])

    const first = await drawn(1, 2)

    expect([...first.querySelectorAll('a')].map((link) => link.textContent)).toEqual(['Older'])

    const only = await drawn(1, null)

    expect(only.querySelector('nav')).toBeNull()
  })
})
