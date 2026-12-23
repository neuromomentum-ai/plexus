import { describe, expect, it, vi } from 'vitest'
import { computed, h } from 'vue'
import type { Offer } from '../drafts/offer'
import { draftEntry } from '../drafts/testing'
import type { ResourceState } from '../resource'
import { mountsApps, words } from '../testing'
import KeptPage from './KeptPage.vue'

const { mount } = mountsApps()

const GONE = 'No case is called one.'
const FORBIDDEN = 'You may not change the cases.'

function page(state: ResourceState, offer: Offer | null, lineSays = false): { status: string; line: string | null; drawn: boolean } {
  const entry = draftEntry('case', 'news/one', { written: '2026-12-23T08:30:00' })
  const form = { line: computed(() => (offer === null ? null : { entry, offer })), lineSays: computed(() => lineSays), resume: vi.fn(), discard: vi.fn() }
  const { root } = mount({ render: () => h(KeptPage, { form, state, missing: GONE, forbidden: FORBIDDEN }, () => h('form')) })
  const line = root.querySelector('section')

  return { status: words(root.querySelector('[role="status"]')!), line: line === null ? null : words(line), drawn: root.querySelector('form') !== null }
}

describe('the line of kept edits and what the page says of its state', () => {
  // Fails without: a page that says beside the line, a second time, that the thing is gone or not to be changed.
  it.each<[ResourceState, Offer, string]>([
    ['missing', { line: 'gone' }, 'to a case no longer there.'],
    ['forbidden', { line: 'rights' }, 'You may no longer change it.'],
  ])('of a page that is %s, the line %o stands in the place of its words', (state, offer, said) => {
    const { status, line, drawn } = page(state, offer, true)

    expect(status).toBe('')
    expect(line).toContain(said)
    expect(drawn).toBe(false)
  })

  // Fails without: a thing that is gone is said nowhere, with no line or with one that says something else.
  it.each<[ResourceState, Offer | null, string]>([
    ['missing', null, GONE],
    ['forbidden', null, FORBIDDEN],
    ['missing', { line: 'shape' }, GONE],
  ])('a page that is %s, with the line %o, says so itself', (state, offer, said) => {
    expect(page(state, offer).status).toBe(said)
  })

  // Fails without: a thing the person may only read goes from the page while its line stands.
  it('draws what was read under the line', () => {
    expect(page('ready', { line: 'rights' }).drawn).toBe(true)
  })
})
