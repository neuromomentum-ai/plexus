import { describe, expect, it } from 'vitest'
import { h } from 'vue'
import CaseUnreadable from './CaseUnreadable.vue'
import { CASES } from '../cases/page'
import { mountsApps } from '../testing'

const { mount } = mountsApps()

describe('CaseUnreadable', () => {
  // Fails without: the box of a stored set that cannot be read, a line for each fault then the closing sentence.
  it('draws each fault in a line and then the sentence that nothing is saved', () => {
    const { root } = mount({ render: () => h(CaseUnreadable, { problems: ['Line 3 is not a case.', 'Line 5 has no id.'] }) })

    expect([...root.querySelectorAll('p')].map((line) => line.textContent)).toEqual(['Line 3 is not a case.', 'Line 5 has no id.', CASES.unreadable])
  })
})
