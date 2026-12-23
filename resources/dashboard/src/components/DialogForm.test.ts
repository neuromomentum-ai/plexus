import { describe, expect, it } from 'vitest'
import { h, nextTick } from 'vue'
import DialogForm from './DialogForm.vue'
import { words, mountsApps } from '../testing'

const { mount } = mountsApps()

describe('DialogForm', () => {
  // Fails without: the dialog's form is not a novalidate form, or its heading does not carry the id the dialog is labelled by.
  it('draws a novalidate form with the heading under the given id, then the body', async () => {
    const { root } = mount({ render: () => h(DialogForm, { ids: 'dlg', heading: 'Stop it?' }, () => h('p', 'Body')) })
    await nextTick()
    const form = root.querySelector('form')!
    const heading = form.querySelector('h2')!

    expect(form.hasAttribute('novalidate')).toBe(true)
    expect(heading.id).toBe('dlg-heading')
    expect(words(heading)).toBe('Stop it?')
    expect(form.lastElementChild!.tagName).toBe('P')
  })

  // Fails without: the heading breaks long words badly or the other headings wrap where they must not.
  it('wraps the heading anywhere only when asked', async () => {
    const plain = mount({ render: () => h(DialogForm, { ids: 'a', heading: 'x' }) })
    const wrapped = mount({ render: () => h(DialogForm, { ids: 'b', heading: 'x', wrap: true }) })
    await nextTick()

    expect(plain.root.querySelector('h2')!.classList.contains('[overflow-wrap:anywhere]')).toBe(false)
    expect(wrapped.root.querySelector('h2')!.classList.contains('[overflow-wrap:anywhere]')).toBe(true)
  })

  // Fails without: a submit is not prevented from reloading the page, or the caller is not told of it.
  it('emits submit and prevents the default', async () => {
    let submitted = 0
    const { root } = mount({ render: () => h(DialogForm, { ids: 'dlg', heading: 'x', onSubmit: () => { submitted += 1 } }) })
    await nextTick()
    const event = new Event('submit', { cancelable: true })
    root.querySelector('form')!.dispatchEvent(event)

    expect(submitted).toBe(1)
    expect(event.defaultPrevented).toBe(true)
  })
})
