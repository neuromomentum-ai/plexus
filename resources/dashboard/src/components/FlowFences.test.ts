import { describe, expect, it } from 'vitest'
import { h } from 'vue'
import type { Fences, FlowFences as Read } from '../types'
import { AnchorStub, mountsApps, words } from '../testing'
import FlowFences from './FlowFences.vue'

const { mount } = mountsApps()

const NONE = 'This flow has no fences: every run asked for is played, and nothing it spends is counted against a budget.'
const NONE_OF_ITS_OWN = 'This flow has no fences of its own: the budget or the depth of the chain a run is in can still refuse it.'
const UNBOUNDED = 'No chain budget: a chain it begins is bounded by its depth alone.'
const DEFAULT = "A chain it begins may spend 2.00 USD, the application's default."

/** "Its fences" drawn over the settings and the application's default; `undefined` is an older application's reply. */
function drawn(settings: Fences, chainDefault?: number | null): HTMLElement {
  const fences: Read = { settings, stamp: 'a', spend: null, resting_until: null, problems: [], changes: [], ...(chainDefault === undefined ? {} : { chain_default: chainDefault }) }

  return mount({ render: () => h(FlowFences, { fences, can: false, slug: 'news' }) }, { before: (app) => app.component('RouterLink', AnchorStub) }).root
}

const paragraphs = (root: HTMLElement): string[] => [...root.querySelectorAll('p')].map(words)

/** The paragraphs of the part "Budget". */
const budgetPart = (root: HTMLElement): string[] => paragraphs([...root.querySelectorAll('h3')].find((one) => one.textContent === 'Budget')!.parentElement!)

describe('FlowFences and the chain budget', () => {
  // Fails without: the line under a budget's own lines.
  it('says the line under the budget', () => {
    const root = drawn({ budget: { day: 1, month: 10, currency: 'EUR', usd_rate: 1 }, chain_budget: 0.5 }, null)

    expect(budgetPart(root).at(-1)).toBe('A chain it begins may spend 0.50 USD.')
    expect(root.querySelector('b')?.textContent).toBe('0.50 USD')
  })

  // Fails without: the line under "No budget", or a flow whose one fence is a chain budget drawn as having none.
  it('draws the parts for a chain budget alone, with the line under no budget', () => {
    const root = drawn({ chain_budget: 0.5 }, null)

    expect(budgetPart(root)).toEqual(['No budget: nothing it spends is counted against a budget.', 'A chain it begins may spend 0.50 USD.'])
    expect(paragraphs(root)).not.toContain(NONE)
  })

  // Fails without: the line left out where a flow has fences and no chain budget.
  it('says that depth alone bounds it, beside other fences', () => {
    expect(budgetPart(drawn({ time_limit: 5 }, null)).at(-1)).toBe(UNBOUNDED)
    expect(budgetPart(drawn({ time_limit: 5 }, 2)).at(-1)).toBe(DEFAULT)
  })

  // Fails without: the application's default unsaid on a flow with no fence of its own.
  it("says a flow with no fence in its one sentence, with the default's line under it", () => {
    const root = drawn({}, 2)

    expect(paragraphs(root)).toContain(NONE_OF_ITS_OWN)
    expect(paragraphs(root)).toContain(DEFAULT)
  })

  // Fails without: a line of a chain budget where neither the flow nor the application sets one.
  it.each<[string, number | null | undefined]>([
    ['the application sets none', null],
    ['the reply is an older application\'s', undefined],
  ])('says no more of a flow with no fence where %s', (_, chainDefault) => {
    const root = drawn({}, chainDefault)

    expect(paragraphs(root)).toContain(NONE)
    expect(root.textContent).not.toContain('chain')
  })
})
