import { afterEach, describe, expect, it } from 'vitest'
import { h, nextTick, ref } from 'vue'
import CaseRefused from './CaseRefused.vue'
import { mountsApps } from '../testing'

const { mount } = mountsApps()

const summary = { heading: 'Not saved', intro: 'Set these', alert: 'Refused.', stale: false }
const items = [
  { target: 'name', label: 'Name', text: 'Say it.' },
  { target: null, label: null, text: 'Something else.' },
]
const idOf = (path: string): string => `x-${path}`

afterEach(() => {
  document.body.innerHTML = ''
})

describe('CaseRefused', () => {
  // Fails without: the refused summary of a case form drawn from the summary and the placed faults, a placed one as a link to its field.
  it('draws the summary with each fault, a placed one as a link to its field', async () => {
    const { root } = mount({ render: () => h(CaseRefused, { ids: 'f', summary, items, idOf }) })
    await nextTick()

    expect(root.querySelector('div')!.getAttribute('aria-labelledby')).toBe('f-refused')
    expect(root.querySelector('h2')!.textContent).toBe('Not saved')
    const [placed, unplaced] = [...root.querySelectorAll('li')]

    expect(placed!.querySelector('a')!.getAttribute('href')).toBe('#x-name')
    expect(placed!.textContent!.replace(/\s+/g, ' ').trim()).toBe('Name: Say it.')
    expect(unplaced!.querySelector('a')).toBeNull()
    expect(unplaced!.textContent!.trim()).toBe('Something else.')
  })

  // Fails without: nothing drawn while the page has no summary.
  it('draws nothing without a summary', async () => {
    const { root } = mount({ render: () => h(CaseRefused, { ids: 'f', summary: null, items: [], idOf }) })
    await nextTick()

    expect(root.querySelector('div')).toBeNull()
  })

  // Fails without: the button to read again drawn under a refusal that is not of a stale read.
  it('offers no reading again while the refusal is not of a stale read', async () => {
    const { root } = mount({ render: () => h(CaseRefused, { ids: 'f', summary, items, idOf }) })
    await nextTick()

    expect(root.querySelector('button')).toBeNull()
  })

  // Fails without: a fault's link taking the focus to its field and not following the hash, or "read again" not said on.
  it('takes the focus to the field of a fault link, and says to read again when stale', async () => {
    document.body.innerHTML = '<div id="x-name"><input /></div>'
    const input = document.querySelector('input')!
    let again = 0
    document.getElementById('x-name')!.scrollIntoView = () => {}
    const { root } = mount({ render: () => h(CaseRefused, { ids: 'f', summary: { ...summary, stale: true }, items, idOf, onReadAgain: () => again++ }) })
    await nextTick()
    const link = root.querySelector('a')!
    const click = new MouseEvent('click', { bubbles: true, cancelable: true })
    link.dispatchEvent(click)
    root.querySelector('button')!.click()

    expect(click.defaultPrevented).toBe(true)
    expect(document.activeElement).toBe(input)
    expect(again).toBe(1)
  })

  // Fails without: the exposed focus reaching the summary's box.
  it('exposes a focus that reaches the box', async () => {
    const box = ref<InstanceType<typeof CaseRefused> | null>(null)
    const { root } = mount({ render: () => h(CaseRefused, { ref: box, ids: 'f', summary, items, idOf }) })
    await nextTick()
    box.value!.focus()

    expect(document.activeElement).toBe(root.querySelector('div'))
  })
})
