import { describe, expect, it } from 'vitest'
import { h } from 'vue'
import FormSection from './FormSection.vue'
import { mountsApps } from '../testing'

const { mount } = mountsApps()

describe('FormSection', () => {
  // Fails without: the section labelled by its heading, with the lead wrapped with the heading only when one is given.
  it('draws the heading bare without a lead and wrapped with it when there is one', () => {
    const bare = mount({ render: () => h(FormSection, { id: 'a-heading', heading: 'Budget' }, () => h('p', 'Body')) }).root
    const led = mount({ render: () => h(FormSection, { id: 'b-heading', heading: 'Groups' }, { lead: () => h('p', 'Lead'), default: () => h('p', 'Body') }) }).root

    expect(bare.querySelector('section')!.getAttribute('aria-labelledby')).toBe('a-heading')
    expect(bare.querySelector('section > h2#a-heading')!.textContent).toBe('Budget')
    expect(led.querySelector('section > div.flex > h2#b-heading')!.nextElementSibling!.textContent).toBe('Lead')
    expect(led.querySelector('section > p')!.textContent).toBe('Body')
  })

  // Fails without: a section that must be focusable and described by its fault lines drawing a plain heading.
  it('puts tabindex and aria-describedby on the heading only when asked, with or without a lead', () => {
    const plain = mount({ render: () => h(FormSection, { id: 'a-heading', heading: 'Budget' }) }).root
    const bare = mount({ render: () => h(FormSection, { id: 'b-heading', heading: 'Groups', focusable: true, describedBy: 'b-error' }) }).root
    const led = mount({ render: () => h(FormSection, { id: 'c-heading', heading: 'Notes', focusable: true, describedBy: 'c-error' }, { lead: () => h('p', 'Lead') }) }).root

    expect(plain.querySelector('h2')!.hasAttribute('tabindex')).toBe(false)
    expect(plain.querySelector('h2')!.hasAttribute('aria-describedby')).toBe(false)
    expect(bare.querySelector('h2')!.getAttribute('tabindex')).toBe('-1')
    expect(bare.querySelector('h2')!.getAttribute('aria-describedby')).toBe('b-error')
    expect(led.querySelector('div > h2')!.getAttribute('tabindex')).toBe('-1')
    expect(led.querySelector('div > h2')!.getAttribute('aria-describedby')).toBe('c-error')
  })

  // Fails without: the lead prop drawn as the muted paragraph under the heading, before whatever the lead slot adds.
  it('draws the lead prop as a paragraph under the heading, and the lead slot after it', () => {
    const prop = mount({ render: () => h(FormSection, { id: 'a-heading', heading: 'Budget', lead: 'What it is.' }, () => h('p', 'Body')) }).root
    const both = mount({ render: () => h(FormSection, { id: 'b-heading', heading: 'Groups', lead: 'What it is.' }, { lead: () => h('p', 'More.'), default: () => h('p', 'Body') }) }).root
    const lead = prop.querySelector('section > div.flex > h2#a-heading')!.nextElementSibling!

    expect(lead.tagName).toBe('P')
    expect(lead.className).toBe('m-0 max-w-[80ch] text-muted')
    expect(lead.textContent).toBe('What it is.')
    expect(prop.querySelector('section > p')!.textContent).toBe('Body')
    expect([...both.querySelectorAll('section > div.flex > p')].map((one) => one.textContent)).toEqual(['What it is.', 'More.'])
  })
})
