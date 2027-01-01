import { expect, it } from 'vitest'
import { computed, h, nextTick, ref, type Component } from 'vue'
import WritingForm from './WritingForm.vue'
import { AnchorStub, button, duplicateIds, LinkStub, mountsApps, press } from '../testing'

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

function drawn(over: Record<string, unknown> = {}, link: Component = AnchorStub, side: Record<string, () => unknown> = {}) {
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
          { crumbs: () => h('span', 'Crumb'), default: () => h('input', { id: 'field' }), ...side },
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

/** The parts of the layout that holds the form: the main one and, where there is one, the side. */
const parts = (root: HTMLElement): Element[] => [...root.querySelector('[class~="@container/side"] > div')!.children]
const boxes = { side: () => h('section', { id: 'box' }) }

// Fails without: the note beside the form on a wide page, or a second one shown or named twice.
it('draws the note in the side and in the form, each hidden where the other is shown', () => {
  const { root } = drawn({}, AnchorStub, boxes)
  const [main, side] = parts(root)
  const beside = side!.querySelector('[role="note"]')!

  expect(beside.classList).toContain('@max-[1280px]/side:hidden')
  expect(main!.querySelector('fieldset [role="note"]')!.classList).toContain('@min-[1280px]/side:hidden')
  expect([...side!.children].map((child) => child.getAttribute('role') ?? child.id)).toEqual(['note', 'box'])
  expect(root.querySelectorAll('[role="note"]')).toHaveLength(2)
  expect(duplicateIds(root)).toEqual([])
})

// Fails without: a side for a page's boxes where the page gives no note.
it('draws a side for the boxes of a page with no note, and for a note with no boxes', () => {
  expect(parts(drawn({ note: undefined }, AnchorStub, boxes).root)).toHaveLength(2)
  expect(parts(drawn().root)).toHaveLength(2)
})

// Fails without: no side where there is nothing to hold.
it('has no side with no note and no boxes', () => {
  expect(parts(drawn({ note: undefined }).root)).toHaveLength(1)
})

// Fails without: a column beside kept edits shown alone, or beside a page that is not read or may not be written.
it.each([
  ['only its kept edits', { kept: { ...kept, alone: computed(() => true) } }],
  ['being read', { place: { state: 'loading', sentence: null } }],
  ['refused', { place: { state: 'forbidden', sentence: 'No.' } }],
  ['missing', { place: { state: 'missing', sentence: 'Gone.' } }],
])('draws no side of a page that is %s', (_, over) => {
  const { root } = drawn(over, AnchorStub, boxes)

  expect(parts(root)).toHaveLength(1)
  expect(root.querySelector('#box')).toBeNull()
})

// Fails without: the way back under the form and the boxes, in that order in one column.
it('puts the way back under the layout', () => {
  const { root } = drawn({ back: { to: '/skills', text: 'Back to skills' } }, LinkStub, boxes)

  expect(root.querySelector('[class~="@container/side"]')!.compareDocumentPosition(root.querySelector('a[href="/skills"]')!)).toBe(Node.DOCUMENT_POSITION_FOLLOWING)
})
