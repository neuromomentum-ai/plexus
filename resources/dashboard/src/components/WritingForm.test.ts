import { expect, it } from 'vitest'
import { computed, h, nextTick, ref, type Component } from 'vue'
import WritingForm from './WritingForm.vue'
import { AnchorStub, button, LinkStub, mountsApps, press } from '../testing'

const { mount } = mountsApps()

const kept = {
  place: 'skill' as const,
  kept: {} as never,
  held: computed(() => null),
  line: computed(() => null),
  lineSays: computed(() => false),
  waits: computed(() => false),
  alone: computed(() => false),
  asks: computed(() => false),
  drawn: ref(0),
  resume: () => {},
  discard: () => {},
}
const words = {
  saveWords: { saving: 'Saving…', save: 'Save', cancel: 'Cancel' },
  staleWords: { readNow: 'Read now', newTab: '(new tab)', saving: 'Saving…', saveOver: 'Save over' },
}

function drawn(over: Record<string, unknown> = {}, link: Component = AnchorStub) {
  const said: string[] = []
  const form = ref<InstanceType<typeof WritingForm> | null>(null)
  const { root } = mount(
    {
      render: () =>
        h(
          WritingForm,
          {
            ref: form,
            kept,
            place: { state: 'ready', sentence: null },
            heading: 'Edit',
            note: 'A note.',
            alert: 'No.',
            stale: true,
            pageHref: '/page',
            busy: false,
            overwriting: false,
            whose: 'As Anna.',
            back: null,
            ...words,
            onSubmit: () => said.push('submit'),
            onOverwrite: () => said.push('overwrite'),
            onCancel: () => said.push('cancel'),
            ...over,
          },
          { crumbs: () => h('span', 'Crumb'), default: () => h('input', { id: 'field' }), 'after-foot': () => h('p', { id: 'after' }) },
        ),
    },
    { before: (app) => app.component('RouterLink', link) },
  )

  return { root, said, form }
}

// Fails without: the note, the alert and the stale row drawn in another order, or the save turned off with the fields.
it('draws the fields, then the note, the alert and the stale row, and the foot outside the fieldset', () => {
  const { root } = drawn()
  const fieldset = root.querySelector('fieldset')!

  expect([...fieldset.children].map((child) => child.getAttribute('role') ?? child.tagName)).toEqual(['DIV', 'note', 'alert', 'DIV'])
  expect(fieldset.querySelector('#field')).not.toBeNull()
  expect(root.querySelector('h1')!.textContent).toBe('Edit')
  expect(root.querySelector('nav')!.textContent).toBe('Crumb')
  expect(fieldset.contains(button(root, 'Save'))).toBe(false)
  expect(fieldset.contains(root.querySelector('#after'))).toBe(false)
  expect(root.querySelector('#after')).not.toBeNull()
})

// Fails without: a page that cannot put the focus on the alert of a refused save.
it('hands the page the alert while there is one', async () => {
  const { root, form } = drawn()
  expect(form.value!.alertElement()).toBe(root.querySelector('[role="alert"]'))

  const none = drawn({ alert: null })
  await nextTick()
  expect(none.form.value!.alertElement()).toBeNull()
})

// Fails without: a save, a save over another's or a cancel pressed and not said to the page.
it('says when the form is sent, saved over and cancelled', async () => {
  const { root, said } = drawn()
  root.querySelector('form')!.dispatchEvent(new Event('submit', { cancelable: true }))
  await press(root, 'Save over')
  await press(root, 'Cancel')

  expect(said).toEqual(['submit', 'overwrite', 'cancel'])
})

// Fails without: an empty note drawn by a form that gives none, as the document form gives none.
it('draws no note when the page gives none', () => {
  expect(drawn({ note: undefined }).root.querySelector('[role="note"]')).toBeNull()
})

// Fails without: the way back to the library lost, or given other words or another address than the page's.
it('draws the way back as a link with its words and its address', () => {
  const link = drawn({ back: { to: '/skills', text: 'Back to skills' } }, LinkStub).root.querySelector('a[href="/skills"]')

  expect(link?.textContent).toBe('Back to skills')
})
