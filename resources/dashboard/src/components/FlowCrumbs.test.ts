import { describe, expect, it } from 'vitest'
import { h } from 'vue'
import { createMemoryHistory, createRouter } from 'vue-router'
import FlowCrumbs from './FlowCrumbs.vue'
import { mountsApps } from '../testing'

const { mount } = mountsApps()

async function drawn(props: { section?: { route: 'cases' | 'conversations'; text: string }; current?: string; wrap?: boolean }): Promise<HTMLElement> {
  const stub = { render: () => null }
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: '/flows', name: 'flows', component: stub },
      { path: '/flows/:slug/versions', name: 'versions', component: stub },
      { path: '/flows/:slug/cases', name: 'cases', component: stub },
      { path: '/flows/:slug/conversations', name: 'conversations', component: stub },
    ],
  })
  await router.push('/flows')
  const { root } = mount({ render: () => h(FlowCrumbs, { slug: 'news', name: 'News', ...props }, props.current === undefined ? () => h('span', 'Now') : undefined) }, { before: (app) => app.use(router) })

  return root
}

describe('FlowCrumbs', () => {
  // Fails without: the crumb order, so a flow's page links to the wrong places or loses its section.
  it('links Flows and the flow, adds the section when given, and ends with the slot', async () => {
    const plain = await drawn({})

    expect([...plain.querySelectorAll('a')].map((link) => link.getAttribute('href'))).toEqual(['/flows', '/flows/news/versions'])
    expect(plain.querySelectorAll('[aria-hidden="true"]')).toHaveLength(2)
    expect(plain.querySelector('nav')!.getAttribute('aria-label')).toBe('Breadcrumb')
    expect(plain.querySelector('nav')!.lastElementChild!.textContent).toBe('Now')

    const sectioned = await drawn({ section: { route: 'cases', text: 'Cases' } })

    expect([...sectioned.querySelectorAll('a')].map((link) => [link.getAttribute('href'), link.textContent])).toEqual([['/flows', 'Flows'], ['/flows/news/versions', 'News'], ['/flows/news/cases', 'Cases']])
    expect(sectioned.querySelectorAll('[aria-hidden="true"]')).toHaveLength(3)
  })

  // Fails without: the current crumb is not the ink-coloured last element, or a long one does not wrap.
  it('draws the current crumb as the last ink span and wraps it only when asked', async () => {
    const plain = await drawn({ current: 'Cases' })
    const wrapped = await drawn({ current: 'Cases', wrap: true })
    const span = plain.querySelector('nav')!.lastElementChild!

    expect(span.tagName).toBe('SPAN')
    expect(span.textContent).toBe('Cases')
    expect(span.className).toBe('text-ink')
    expect(wrapped.querySelector('nav')!.lastElementChild!.className).toBe('text-ink min-w-0 [overflow-wrap:anywhere]')
  })
})
