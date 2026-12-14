import { afterEach, describe, expect, it, vi } from 'vitest'
import { createApp, h, type App } from 'vue'
import { createMemoryHistory, createRouter } from 'vue-router'
import VersionActions from './VersionActions.vue'
import { editsReason } from '../evaluations/evaluate'
import type { VersionDetail } from '../types'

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
async function mounted(over: { version?: VersionDetail; isEdited?: boolean; mayEdit?: boolean; said?: string } = {}): Promise<HTMLElement> {
  const root = document.createElement('div')
  document.body.append(root)
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: '/flows/:slug/versions/:number', name: 'canvas', component: { render: () => null } },
      { path: '/evaluations/:id', name: 'evaluation', component: { render: () => null } },
    ],
  })
  await router.push('/flows/support/versions/3')
  app = createApp({
    render: () =>
      h(
        VersionActions,
        {
          slug: 'support',
          number: '3',
          version: over.version ?? versionOf(),
          flowName: 'Support',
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
  })
  app.use(router)
  app.mount(root)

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
