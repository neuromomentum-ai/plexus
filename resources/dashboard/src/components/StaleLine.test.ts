import { describe, expect, it } from 'vitest'
import { createApp, h } from 'vue'
import StaleLine from './StaleLine.vue'
import { stalePageWords } from '../format'
import type { ResourceState } from '../resource'

const read = new Date(2026, 11, 8, 10, 42)
const failed = new Date(2026, 11, 8, 10, 50)

function draw(props: { state: ResourceState; failedAt: Date | null; readAt: Date | null }) {
  const root = document.createElement('div')
  const app = createApp({ render: () => h(StaleLine, props) })
  app.mount(root)

  return { root, app, line: root.querySelector('[aria-live="polite"]') as HTMLElement | null }
}

describe('StaleLine', () => {
  it('says the sentence when the page is ready, a read failed and the page was read', () => {
    // Fails without: StaleLine.vue.
    const { root, app, line } = draw({ state: 'ready', failedAt: failed, readAt: read })

    expect(line?.textContent).toBe(stalePageWords(read))
    expect(line?.textContent).toContain('read at 10:42.')
    expect(line?.className).toContain('text-muted')
    expect(line?.className).not.toContain('sr-only')
    expect(root.querySelectorAll('[aria-live]')).toHaveLength(1)
    app.unmount()
  })

  it.each([
    ['says nothing while the state is not ready', { state: 'loading' as const, failedAt: failed, readAt: read }],
    ['says nothing with failedAt null', { state: 'ready' as const, failedAt: null, readAt: read }],
    ['says nothing with readAt null', { state: 'ready' as const, failedAt: failed, readAt: null }],
  ])('%s', (_, props) => {
    // Fails without: the three-way condition of StaleLine.vue.
    const { app, line } = draw(props)

    expect(line?.textContent).toBe('')
    expect(line?.className).toContain('sr-only')
    app.unmount()
  })

  it('is there with aria-live polite in every case', () => {
    // Fails without: the line being always in the page in StaleLine.vue.
    for (const props of [
      { state: 'ready' as const, failedAt: failed, readAt: read },
      { state: 'loading' as const, failedAt: failed, readAt: read },
      { state: 'ready' as const, failedAt: null, readAt: null },
    ]) {
      const { app, line } = draw(props)

      expect(line).not.toBeNull()
      expect(line?.getAttribute('aria-live')).toBe('polite')
      app.unmount()
    }
  })
})
