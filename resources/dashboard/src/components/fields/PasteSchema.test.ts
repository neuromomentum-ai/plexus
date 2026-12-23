import { describe, expect, it } from 'vitest'
import { h, nextTick, ref } from 'vue'
import type { Answer } from './answer'
import PasteSchema from './PasteSchema.vue'
import { button, mountsApps } from '../../testing'

const { mount } = mountsApps()

/** The dialog opened from a button that has the focus; what it reads is kept in `read`. */
async function opened(): Promise<{ dialog: HTMLDialogElement; opener: HTMLButtonElement; read: Answer[]; paste: { open(): Promise<void> } }> {
  const paste = ref<InstanceType<typeof PasteSchema> | null>(null)
  const read: Answer[] = []
  const { root } = mount({ render: () => [h('button', { type: 'button', class: 'opener' }, 'Paste a schema'), h(PasteSchema, { ref: paste, onRead: (answer: Answer) => read.push(answer) })] })
  const opener = root.querySelector<HTMLButtonElement>('button.opener')!
  opener.focus()
  await paste.value!.open()
  await nextTick()

  return { dialog: root.querySelector('dialog')!, opener, read, paste: paste.value! }
}

const box = (dialog: HTMLDialogElement): HTMLTextAreaElement => dialog.querySelector('textarea')!

async function pasted(dialog: HTMLDialogElement, text: string): Promise<void> {
  box(dialog).value = text
  box(dialog).dispatchEvent(new Event('input'))
  await nextTick()
  button(dialog, 'Read it into the list').click()
  await nextTick()
  await nextTick()
}

describe('PasteSchema', () => {
  // Fails without: the pasted text read by listed() and said in `read`, the dialog closed and the focus given back.
  it('reads a schema into an answer, closes and gives the focus back', async () => {
    const { dialog, opener, read } = await opened()

    expect(document.activeElement).toBe(box(dialog))

    await pasted(dialog, '{"type": "object", "properties": {"fit": {"type": "integer", "enum": [0, 1]}}, "required": ["fit"]}')

    expect(read).toEqual([{ fields: [{ name: 'fit', type: 'integer', required: true, what: '', values: ['0', '1'], fields: [], also: {}, each: {} }], also: {} }])
    expect(dialog.open).toBe(false)
    expect(document.activeElement).toBe(opener)
  })

  // Fails without: each refusal said in an alert that takes the focus, the box marked, the dialog left open.
  it.each([
    ['no JSON', '{"type": "object",', 'This is not valid JSON.'],
    ['anyOf', '{"type": "object", "properties": {"when": {"anyOf": [{"type": "string"}, {"type": "null"}]}}}', 'The list cannot hold this: the property when holds anyOf. Nothing was changed.'],
    [
      'a group on the third level',
      '{"type": "object", "properties": {"a": {"type": "object", "properties": {"b": {"type": "object", "properties": {"c": {"type": "object", "properties": {"d": {"type": "string"}}}}}}}}}',
      'The list cannot hold this: the property a › b › c is a group on the third level. Nothing was changed.',
    ],
    ['a schema of no field', '{"type": "object", "properties": {}, "additionalProperties": false}', 'This schema names no fields.'],
  ])('refuses %s with its sentence and stays open', async (_name, text, sentence) => {
    const { dialog, read } = await opened()

    await pasted(dialog, text)

    const alert = dialog.querySelector<HTMLElement>('[role="alert"]')!
    expect(alert.textContent?.trim()).toBe(sentence)
    expect(document.activeElement).toBe(alert)
    expect(box(dialog).getAttribute('aria-invalid')).toBe('true')
    expect(box(dialog).getAttribute('aria-describedby')!.split(' ')).toContain(alert.id)
    expect(dialog.open).toBe(true)
    expect(read).toEqual([])
  })

  // Fails without: the help sentence dropped, and no description pointing at its id, while a refusal is shown; drawn again on the next opening.
  it('draws no help sentence while a refusal is shown, and draws it again on the next opening', async () => {
    const { dialog, paste } = await opened()
    const help = dialog.querySelector<HTMLElement>('p')!
    const sentence = help.textContent!.trim()

    await pasted(dialog, '{"type": "object",')

    expect([...dialog.querySelectorAll('p')].some((one) => one.textContent!.trim() === sentence)).toBe(false)
    for (const described of dialog.querySelectorAll('[aria-describedby]')) {
      for (const id of described.getAttribute('aria-describedby')!.split(' ')) {
        expect(dialog.querySelector(`[id="${id}"]`)).not.toBeNull()
      }
    }

    await paste.open()
    await nextTick()

    expect([...dialog.querySelectorAll('p')].some((one) => one.textContent!.trim() === sentence)).toBe(true)
  })

  // Fails without: "Read it into the list" off, and doing nothing, while the box holds no more than spaces.
  it.each([
    ['empty', ''],
    ['holding spaces', '  \n '],
  ])('keeps Read it into the list off while the box is %s', async (_name, text) => {
    const { dialog, read } = await opened()

    await pasted(dialog, text)

    expect(button(dialog, 'Read it into the list').getAttribute('aria-disabled')).toBe('true')
    expect(dialog.querySelector('[role="alert"]')).toBeNull()
    expect(dialog.open).toBe(true)
    expect(read).toEqual([])
  })

  // Fails without: open() emptying the box and the refusal, so each opening starts anew.
  it('starts each opening with an empty box', async () => {
    const { dialog, paste } = await opened()

    await pasted(dialog, 'no')
    button(dialog, 'Cancel').click()
    await paste.open()
    await nextTick()

    expect(box(dialog).value).toBe('')
    expect(dialog.querySelector('[role="alert"]')).toBeNull()
  })
})
