import { afterEach, describe, expect, it } from 'vitest'
import { createApp, defineComponent, h, nextTick, ref, type App } from 'vue'
import ActivateVersion from './ActivateVersion.vue'

const SENTENCE = "This version's trigger was turned on before: it starts runs as soon as the version is active."
const DOCUMENTS = 'The documents of "site" have changed at their source since this version was made. Version 2 would answer with the documents it was made with.'

// jsdom may lack the dialog's methods.
HTMLDialogElement.prototype.showModal ??= function (this: HTMLDialogElement) {
  this.setAttribute('open', '')
}
HTMLDialogElement.prototype.close ??= function (this: HTMLDialogElement) {
  if (this.hasAttribute('open')) {
    this.removeAttribute('open')
    this.dispatchEvent(new Event('close'))
  }
}

let app: App | null = null

afterEach(() => {
  app?.unmount()
  app = null
  document.body.innerHTML = ''
})

/** The dialog opened on version 2 with what the caller read of it. */
async function opened(version: { trigger_on?: boolean; documents?: { behind: string[]; unreadable: string[] } }): Promise<HTMLDialogElement> {
  const dialog = ref<InstanceType<typeof ActivateVersion> | null>(null)
  const root = document.createElement('div')
  document.body.append(root)
  app = createApp(defineComponent({ setup: () => () => h(ActivateVersion, { ref: dialog }) }))
  app.mount(root)
  await dialog.value!.open({ id: 7, number: 2, passed_by: null, ...version }, 'Greeter', 1)
  await nextTick()

  return root.querySelector('dialog')!
}

describe('ActivateVersion', () => {
  // Fails without: the paragraph of a trigger that is on, and the dialog described by it.
  it('says that the trigger is on as a paragraph of its own, and describes the dialog by it', async () => {
    const dialog = await opened({ trigger_on: true })
    const paragraph = [...dialog.querySelectorAll('p')].find((one) => one.textContent === SENTENCE)!

    expect(paragraph.className).toContain('text-warn-ink')
    expect(dialog.getAttribute('aria-describedby')).toBe(paragraph.id)
  })

  // Fails without: both ids in `aria-describedby`; the documents' paragraph alone would be read.
  it('is described by the documents too, where both stand', async () => {
    const dialog = await opened({ trigger_on: true, documents: { behind: ['site'], unreadable: [] } })
    const ids = dialog.getAttribute('aria-describedby')!.split(' ')

    expect(ids.map((id) => document.getElementById(id)?.textContent)).toEqual([DOCUMENTS, SENTENCE])
  })

  // Fails without: the sentence drawn only for a trigger that is on.
  it('draws nothing of it without trigger_on', async () => {
    const dialog = await opened({ trigger_on: false })

    expect(dialog.textContent).not.toContain('trigger was turned on')
    expect(dialog.getAttribute('aria-describedby')).toBeNull()
  })
})
