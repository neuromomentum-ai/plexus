import { describe, expect, it, vi } from 'vitest'
import { defineComponent, h, nextTick, ref } from 'vue'
import ActivateVersion from './ActivateVersion.vue'
import type { Callers } from '../types'
import { button, flush, TRIGGER_WAS_ON, mountsApps, settle, words } from '../testing'

const { post } = vi.hoisted(() => ({ post: vi.fn() }))

vi.mock('../api', async (original) => ({ ...(await original<typeof import('../api')>()), post }))

const DOCUMENTS = 'The documents of "site" have changed at their source since this version was made. Version 2 would answer with the documents it was made with.'

const { mount } = mountsApps()

/** The dialog opened on version 2 with what the caller read of it. */
async function opened(version: { trigger_on?: boolean; documents?: { behind: string[]; unreadable: string[] }; times_misfit?: string[] }, callers?: Callers): Promise<HTMLDialogElement> {
  const dialog = ref<InstanceType<typeof ActivateVersion> | null>(null)
  const { root } = mount(defineComponent({ setup: () => () => h(ActivateVersion, { ref: dialog }) }))
  await dialog.value!.open({ id: 7, number: 2, passed_by: null, ...version }, 'Greeter', 1, callers)
  await nextTick()

  return root.querySelector('dialog')!
}

describe('ActivateVersion', () => {
  // Fails without: the paragraph of a trigger that is on, and the dialog described by it.
  it('says that the trigger is on as a paragraph of its own, and describes the dialog by it', async () => {
    const dialog = await opened({ trigger_on: true })
    const paragraph = [...dialog.querySelectorAll('p')].find((one) => one.textContent === TRIGGER_WAS_ON)!

    expect(paragraph.className).toContain('text-warn-ink')
    expect(dialog.getAttribute('aria-describedby')).toBe(paragraph.id)
  })

  // Fails without: both ids in `aria-describedby`; the documents' paragraph alone would be read.
  it('is described by the documents too, where both stand', async () => {
    const dialog = await opened({ trigger_on: true, documents: { behind: ['site'], unreadable: [] } })
    const ids = dialog.getAttribute('aria-describedby')!.split(' ')

    expect(ids.map((id) => document.getElementById(id)?.textContent)).toEqual([DOCUMENTS, TRIGGER_WAS_ON])
  })

  // Fails without: the sentence drawn only for a trigger that is on.
  it('draws nothing of it without trigger_on', async () => {
    const dialog = await opened({ trigger_on: false })

    expect(dialog.textContent).not.toContain('trigger was turned on')
    expect(dialog.getAttribute('aria-describedby')).toBeNull()
  })
})

describe('ActivateVersion: a success that names no version', () => {
  // Fails without: the version's number looked for in the answer before the dialog closes; the page would find nothing to say of it.
  it.each([[{}], [{ version: {}, notes: [] }]])('says of %j that the version may have been activated, in the open dialog, and has the page read again', async (answer) => {
    post.mockReset().mockResolvedValue(answer)
    const heard: string[] = []
    const dialog = ref<InstanceType<typeof ActivateVersion> | null>(null)
    const { root } = mount(
      defineComponent({ setup: () => () => h(ActivateVersion, { ref: dialog, onActivated: () => heard.push('activated'), onRefused: () => heard.push('refused') }) }),
    )
    await dialog.value!.open({ id: 7, number: 2, passed_by: null }, 'Greeter', 1)
    await settle()
    button(root, 'Activate version 2').form!.dispatchEvent(new Event('submit', { cancelable: true }))
    await flush()
    await settle()

    expect(words(root.querySelector('dialog [role="alert"]'))).toBe("No answer came: the version may have been activated. Look at the flow's versions before activating it again.")
    expect(heard).toEqual(['refused'])
  })
})

describe('ActivateVersion: a time the version does not take', () => {
  const MISFIT = 'The time morning gives an input that version 2 does not take: order is required. Its runs are refused until the time is changed.'

  // Fails without: the version's times_misfit drawn in the dialog, names in code type, the dialog described by each.
  it('says each time whose input the version does not take, before the press, its names in code type', async () => {
    const dialog = await opened({ times_misfit: [MISFIT, MISFIT.replace('morning', 'evening')] })
    const lines = [...dialog.querySelectorAll('p')].filter((one) => (one.textContent ?? '').startsWith('The time '))

    expect(lines.map((one) => one.textContent)).toEqual([MISFIT, MISFIT.replace('morning', 'evening')])
    expect([...lines[0]!.querySelectorAll('code')].map((one) => one.textContent)).toEqual(['morning', 'order'])
    expect(dialog.getAttribute('aria-describedby')!.split(' ')).toEqual(lines.map((one) => one.id))
    expect(dialog.querySelector('button[type="submit"]')?.getAttribute('aria-disabled')).toBeNull()
  })
})

describe('ActivateVersion: the versions of other flows that call this one', () => {
  const callers: Callers = {
    versions: 51, flows: 2, shown: [{ flow: { slug: 'order-help', name: 'Order help' }, number: 6, state: 'active', calls: 1 }], more: 50,
  }

  // Fails without: the callers handed to the dialog and drawn, their list reached by keyboard under a name.
  it('lists them before the press, then how many more and what activating means for them', async () => {
    const dialog = await opened({}, callers)
    const list = dialog.querySelector('ul')!

    expect(list.tabIndex).toBe(0)
    expect(list.getAttribute('aria-label')).toBe('Versions that call this flow (1)')
    expect([...list.parentElement!.children].map((one) => one.textContent?.trim())).toEqual([
      '51 versions of 2 other flows call a version of this flow:',
      'Order help: its active version 6 calls version 1',
      'and 50 more.',
      expect.stringMatching(/^An active version goes on .*version 1 is retired here.* To call version 2, a flow whose version calls another one needs/),
    ])
  })

  // Fails without: the list drawn by whether there is a caller.
  it('draws a list only where a version calls the flow', async () => {
    expect((await opened({}, callers)).querySelector('ul')).not.toBeNull()
    expect((await opened({}, { versions: 0, flows: 0, shown: [], more: 0 })).querySelector('ul')).toBeNull()
  })
})
