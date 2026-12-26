import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { h } from 'vue'
import { createMemoryHistory, createRouter } from 'vue-router'
import VersionActions from './VersionActions.vue'
import { editsReason } from '../evaluations/evaluate'
import type { Callers, NodeCall, VersionDetail } from '../types'
import { button, configuredAt, mountsApps, words } from '../testing'

const { mount } = mountsApps()

beforeEach(() => configuredAt())
afterEach(() => vi.unstubAllGlobals())

const WITH_ACTIVE = 'Draft with the version active now'
const BEHIND: NodeCall = { node: 'note', flow: { slug: 'customer-note', name: 'Customer note' }, version: { number: 4, hash: 'aa' }, active: { number: 5, hash: 'bb' }, behind: true }

/** A version of flow "support", as much of a detail as the actions read. */
function versionOf(over: Partial<VersionDetail> = {}): VersionDetail {
  return {
    id: 7,
    number: 3,
    state: 'draft',
    readable: true,
    passed_by: null,
    why_not_activatable: null,
    flow: { slug: 'support', name: 'Support', active_version: null },
    can: { change: true, export: true, edit: true, activate: true, evaluate: true },
    ...over,
  } as unknown as VersionDetail
}

/** Mounts the actions with a router, the save's one button as the default slot. */
async function mounted(over: { version?: VersionDetail; isEdited?: boolean; mayEdit?: boolean; said?: string; callers?: Callers } = {}): Promise<HTMLElement> {
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: '/flows/:slug/versions/:number', name: 'canvas', component: { render: () => null } },
      { path: '/evaluations/:id', name: 'evaluation', component: { render: () => null } },
    ],
  })
  await router.push('/flows/support/versions/3')
  const { root } = mount({
    render: () =>
      h(
        VersionActions,
        {
          slug: 'support',
          number: '3',
          version: over.version ?? versionOf(),
          flowName: 'Support',
          callers: over.callers ?? null,
          isEdited: over.isEdited ?? false,
          mayEdit: over.mayEdit ?? true,
          said: over.said ?? '',
          saidFailing: false,
          otherAnswer: null,
          readAgain: () => Promise.resolve(true),
          readList: () => Promise.resolve(true),
        },
        { default: () => h('button', { type: 'button', class: 'save' }, 'Save as version 4') },
      ),
  }, { before: (app) => app.use(router) })

  return root
}

describe('VersionActions', () => {
  // Fails without: the version read again reaching the dialog with its `trigger_on`; the dialog would not warn.
  it('opens the activation dialog with the warning of a trigger that comes on at once', async () => {
    const root = await mounted({ version: versionOf({ trigger_on: true }) })

    ;[...root.querySelectorAll('button')].find((button) => button.textContent?.trim() === 'Activate')!.click()
    await vi.waitFor(() => expect(document.querySelector('dialog[open]')).not.toBeNull())

    expect(document.querySelector('dialog')!.textContent).toContain("This version's trigger was turned on before")
  })

  // Fails without: the version read again reaching the dialog with its `trigger_queue`; the dialog would promise runs.
  it('opens the activation dialog with the sentence of a queue that starts no run', async () => {
    const root = await mounted({ version: versionOf({ trigger_on: true, trigger_queue: 'Its queue starts no run.' }) })

    ;[...root.querySelectorAll('button')].find((button) => button.textContent?.trim() === 'Activate')!.click()
    await vi.waitFor(() => expect(document.querySelector('dialog[open]')).not.toBeNull())

    expect(document.querySelector('dialog')!.textContent).toContain("This version's trigger was turned on before. Its queue starts no run.")
  })

  // Fails without: the callers the canvas read reaching the dialog.
  it('opens the activation dialog with the versions that call the flow', async () => {
    const root = await mounted({ callers: { versions: 1, flows: 1, shown: [{ flow: { slug: 'order-help', name: 'Order help' }, number: 6, state: 'active', calls: 1 }], more: 0 } })

    button(root, 'Activate').click()
    await vi.waitFor(() => expect(document.querySelector('dialog[open]')).not.toBeNull())

    expect(document.querySelector('dialog')!.textContent).toContain('Order help: its active version 6 calls version 1')
  })

  // Fails without: the callers' line inside the status line that says the activation.
  it('says in its status line, under the activation, what the callers go on calling', async () => {
    vi.stubGlobal('fetch', vi.fn(async () => new Response(JSON.stringify({ version: { id: 7, number: 3, state: 'active' }, flow: {}, retired: null, notes: [], callers: { active: 0, passed: 1, later: false } }))))
    const root = await mounted()
    button(root, 'Activate').click()
    await vi.waitFor(() => expect(document.querySelector('dialog[open] form')).not.toBeNull())
    document.querySelector('dialog[open] form')!.dispatchEvent(new Event('submit', { cancelable: true }))

    await vi.waitFor(() => expect(words(root.querySelector('p[role="status"]')!)).toBe('Version 3 is active. 1 passed version can no longer be activated.'))
  })

  // Fails without: the version's actions drawn by a component of their own, as the canvas drew them.
  it('says what a save said in its status line, drawn and not only heard', async () => {
    const root = await mounted({ said: 'Version 3 was saved.' })
    const status = root.querySelector('p[role="status"]')!

    expect(status.textContent?.trim()).toBe('Version 3 was saved.')
    expect(status.classList.contains('sr-only')).toBe(false)
  })

  it('makes Evaluate and Activate inert while edits are not saved, both described by the one reason', async () => {
    const root = await mounted({ isEdited: true })
    const buttons = [...root.querySelectorAll('button')]
    const evaluate = buttons.find((button) => button.textContent?.trim() === 'Evaluate')!
    const activate = buttons.find((button) => button.textContent?.trim() === 'Activate')!

    for (const button of [evaluate, activate]) {
      expect(button.getAttribute('aria-disabled')).toBe('true')
      const described = document.getElementById(button.getAttribute('aria-describedby')!)!
      expect(described.tagName).toBe('P')
      expect(described.textContent).toBe(editsReason(true, true, true))
    }
  })

  it('draws the default slot last in the group, after the Draft group', async () => {
    const documents = { behind: ['manual'], unreadable: [], library: { behind: [], gone: [] } }
    const root = await mounted({ version: versionOf({ documents } as Partial<VersionDetail>) })
    const save = root.querySelector('button.save')!
    const group = save.parentElement!
    const draft = [...root.querySelectorAll('button')].find((button) => button.textContent?.trim() === 'Draft with the current documents')!

    expect(group.lastElementChild).toBe(save)
    expect(save.previousElementSibling).toBe(draft.parentElement)
  })

  // Fails without: a button of its own for a version behind in a call, after the documents', its press sent to the calls' address, or the group holding both.
  it('offers to draft with the version active now, beside the current documents where both are behind', async () => {
    const sent = vi.fn(async (_: string) => new Response(JSON.stringify({ version: { id: 7, number: 3, hash: 'h', state: 'draft' }, created: false, notes: ['Version 3 already calls the versions active now: no version was made.'] })))
    vi.stubGlobal('fetch', sent)
    const documents = { behind: ['manual'], unreadable: [] }
    const root = await mounted({ version: versionOf({ documents, calls: [BEHIND] }) })
    const pressed = button(root, WITH_ACTIVE)
    expect(pressed.previousElementSibling).toBe(button(root, 'Draft with the current documents'))

    pressed.click()
    await vi.waitFor(() => expect(pressed.parentElement!.querySelector('[role="status"]')!.textContent).toContain('Version 3 already calls the versions active now: no version was made.'))
    expect(sent.mock.calls[0]![0]).toContain('/versions/7/calls')
  })

  // Fails without: the reason of this button, which names what it does, on an edited canvas.
  it('makes it inert while edits are not saved, with its own reason', async () => {
    const root = await mounted({ version: versionOf({ calls: [BEHIND] }), isEdited: true })
    const pressed = button(root, WITH_ACTIVE)

    expect(pressed.getAttribute('aria-disabled')).toBe('true')
    expect(document.getElementById(pressed.getAttribute('aria-describedby')!)!.textContent).toBe('Save or discard your edits to draft with the version active now.')
  })

  it('draws nothing of the group for a version that may not be activated, evaluated, edited or drafted, with nothing said', async () => {
    const root = await mounted({
      version: versionOf({ can: { change: false, export: false, edit: false, activate: false, evaluate: false } }),
      mayEdit: false,
    })

    expect(root.querySelector('[role="status"]')).toBeNull()
    expect(root.querySelector('button')).toBeNull()
    expect(root.querySelector('dialog')).toBeNull()
  })
})
