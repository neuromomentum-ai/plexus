import { describe, expect, it } from 'vitest'
import { h } from 'vue'
import { mountsApps } from '../testing'
import FlowBoxHead from './FlowBoxHead.vue'

const { mount } = mountsApps()

describe('FlowBoxHead', () => {
  // Fails without: the heading under the id its box is labelled by, the line after it, and the way in inside the row.
  it("the head of a flow's box draws its heading, its line and what it is given", () => {
    const { root } = mount({
      render: () => h(FlowBoxHead, { headingId: 'cases', heading: 'Cases', line: '12 cases in 2 sets.' }, () => h('a', { href: '#in' }, 'Open the cases')),
    })
    const heading = root.querySelector('h2#cases')

    expect(heading?.textContent).toBe('Cases')
    expect(heading?.nextElementSibling?.textContent).toBe('12 cases in 2 sets.')
    expect(root.querySelector('a')?.parentElement).toBe(heading?.parentElement?.parentElement)
  })

  // Fails without: the quiet colour of the line, which the fences' box asks for and the other boxes do not.
  it('says its line in the quiet colour only when asked', () => {
    const drawn = (quiet: boolean) => mount({ render: () => h(FlowBoxHead, { headingId: 'fences', heading: 'Fences', line: 'No fence is set.', quiet }) }).root

    expect([true, false].map((quiet) => drawn(quiet).querySelector('p')?.classList.contains('text-muted'))).toEqual([true, false])
  })
})
