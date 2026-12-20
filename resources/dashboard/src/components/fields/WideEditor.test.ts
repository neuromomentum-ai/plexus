import { afterEach, describe, expect, it } from 'vitest'
import { createApp, h, nextTick, type App } from 'vue'
import WideEditor from './WideEditor.vue'
import { counted } from './wide'

// jsdom may lack the dialog's methods.
HTMLDialogElement.prototype.showModal ??= function (this: HTMLDialogElement) {
  this.setAttribute('open', '')
}
HTMLDialogElement.prototype.close ??= function (this: HTMLDialogElement) {
  this.removeAttribute('open')
}

let app: App | null = null

afterEach(() => {
  app?.unmount()
  app = null
  document.body.innerHTML = ''
})

type Props = {
  heading: string
  help: string | null
  changed: string | null
  error: string | null
  text: string
  count?: (text: string) => { text: string; over: boolean }
}

/** Mounts the editor, opens its dialog, and gives the root once the dialog's contents are drawn. */
async function opened(props: Props): Promise<HTMLElement> {
  const root = document.createElement('div')
  document.body.append(root)
  let editor: InstanceType<typeof WideEditor> | null = null
  app = createApp({ render: () => h(WideEditor, { ...props, ref: (instance) => (editor = instance as InstanceType<typeof WideEditor> | null) }) })
  app.mount(root)
  await editor!.open()
  await nextTick()

  return root
}

describe('WideEditor', () => {
  it('without a count, says how long the text is in characters and lines, and is described by its help alone', async () => {
    // A pin: SkillForm.vue, JsonField.vue and LongTextField.vue pass no count. Tried by giving `count` a default.
    const root = await opened({ heading: 'Instructions', help: 'Help.', changed: null, error: null, text: 'abc' })
    const area = root.querySelector('textarea')!

    expect(root.textContent).toContain(counted('abc'))
    expect(area.getAttribute('aria-describedby')!.split(' ')).toHaveLength(1)
  })

  it('with a count, says it under the text in the failing ink when over, and is described by it', async () => {
    // Fails without: `props.count?.(props.text)` and the count's id in `described` of WideEditor.vue.
    const root = await opened({ heading: 'Text', help: 'Help.', changed: null, error: null, text: 'abc', count: () => ({ text: '300 of 256 KiB', over: true }) })
    const line = [...root.querySelectorAll('p')].find((p) => p.textContent === '300 of 256 KiB')!

    expect(line.classList.contains('text-fail-ink')).toBe(true)
    expect(root.querySelector('textarea')!.getAttribute('aria-describedby')!.split(' ')).toContain(line.id)
    expect(root.textContent).not.toContain(counted('abc'))
  })
})

describe('WideEditor with a slot', () => {
  // Fails without: the default slot standing in the place of the dialog's own textarea in WideEditor.vue.
  it('draws what it is given in the place of its own text, named by its heading and described by its help', async () => {
    const root = document.createElement('div')
    document.body.append(root)
    let editor: InstanceType<typeof WideEditor> | null = null
    app = createApp({
      render: () =>
        h(
          WideEditor,
          { heading: 'Prompt', help: 'Help.', changed: null, error: null, text: 'abc', ref: (instance) => (editor = instance as InstanceType<typeof WideEditor> | null) },
          { default: (given: { labelledBy: string; describedBy: string }) => h('div', { id: 'given', 'aria-labelledby': given.labelledBy, 'aria-describedby': given.describedBy }, 'An editor of its own') },
        ),
    })
    app.mount(root)
    await editor!.open()
    await nextTick()

    expect(root.querySelector('dialog textarea')).toBeNull()
    expect(root.querySelector('dialog #given')!.textContent).toBe('An editor of its own')
    const given = root.querySelector('#given')!
    expect(root.querySelector(`[id="${given.getAttribute('aria-labelledby')}"]`)!.textContent).toBe('Prompt')
    expect(given.getAttribute('aria-describedby')!.split(' ').map((id) => root.querySelector(`[id="${id}"]`)!.textContent)).toEqual(['Help.'])
    expect(root.textContent).toContain(counted('abc'))
  })
})
