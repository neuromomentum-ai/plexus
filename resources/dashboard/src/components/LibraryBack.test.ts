import { describe, expect, it } from 'vitest'
import { h } from 'vue'
import { createMemoryHistory, createRouter } from 'vue-router'
import LibraryBack from './LibraryBack.vue'
import { mountsApps } from '../testing'

const { mount } = mountsApps()

describe('LibraryBack', () => {
  // Fails without: the way back from a blocked library form does not link to the library it names, with its words.
  it('draws a paragraph holding one link to the given place with the given words', async () => {
    const stub = { render: () => null }
    const router = createRouter({ history: createMemoryHistory(), routes: [{ path: '/skills', component: stub }] })
    await router.push('/skills')
    const { root } = mount({ render: () => h(LibraryBack, { to: '/skills', text: 'Back to the skills' }) }, { before: (app) => app.use(router) })
    const paragraph = root.querySelector('p')!
    const link = paragraph.querySelector('a')!

    expect(paragraph.children).toHaveLength(1)
    expect(link.getAttribute('href')).toBe('/skills')
    expect(link.textContent).toBe('Back to the skills')
  })
})
