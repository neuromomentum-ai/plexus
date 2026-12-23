import { describe, expect, it, vi } from 'vitest'
import { h } from 'vue'
import CaseChanges from './CaseChanges.vue'
import { mountsApps } from '../testing'

const { get } = vi.hoisted(() => ({ get: vi.fn() }))

vi.mock('../api', async (original) => ({ ...(await original<typeof import('../api')>()), get }))
vi.mock('vue-router', async () => ({ useRoute: () => ({ name: 'case-changes', query: { change: '7' }, fullPath: '/' }), RouterLink: (await import('../testing')).AnchorStub }))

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
    const { root } = mount({ render: () => h(CaseChanges, { slug: 'x' }) })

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
    const { root } = mount({ render: () => h(CaseChanges, { slug: 'x' }) })

    await vi.waitFor(() => expect(root.textContent).toContain('effort low'))
  })
})
