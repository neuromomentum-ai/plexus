import { describe, expect, it } from 'vitest'
import { h } from 'vue'
import { mountsApps } from '../testing'
import CardTerms from './CardTerms.vue'

const { mount } = mountsApps()

describe('CardTerms', () => {
  // Fails without: each term over what it says, a quiet one in the muted ink and one of code in the code's letters.
  it("draws a card's terms, the quiet one muted and the one of code in its letters", () => {
    const terms = [
      { term: 'Held by', value: 'No version.', quiet: true },
      { term: 'Read from', value: 'skills/refunds', quiet: false, code: true },
    ]
    const { root } = mount({ render: () => h(CardTerms, { terms }) })
    const said = [...root.querySelectorAll('dd')]

    expect([...root.querySelectorAll('dt')].map((one) => one.textContent)).toEqual(['Held by', 'Read from'])
    expect(said.map((one) => one.textContent)).toEqual(['No version.', 'skills/refunds'])
    expect(said.map((one) => [one.classList.contains('text-muted'), one.classList.contains('font-mono')])).toEqual([[true, false], [false, true]])
  })
})
