import { afterEach, describe, expect, it, vi } from 'vitest'
import { createApp, defineComponent, h, type App } from 'vue'
import CaseChanges from './CaseChanges.vue'

const { get } = vi.hoisted(() => ({ get: vi.fn() }))

vi.mock('../api', async (original) => ({ ...(await original<typeof import('../api')>()), get }))
vi.mock('vue-router', () => ({ useRoute: () => ({ name: 'case-changes', query: { change: '7' }, fullPath: '/' }), RouterLink: defineComponent({ render() { return h('a', this.$slots.default?.()) } }) }))

let app: App | null = null

afterEach(() => {
  app?.unmount()
  app = null
  document.body.innerHTML = ''
})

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
    const root = document.createElement('div')
    document.body.append(root)
    app = createApp({ render: () => h(CaseChanges, { slug: 'x' }) })
    app.mount(root)

    await vi.waitFor(() => expect(root.textContent).toContain('Phrases to find'))
  })
})
