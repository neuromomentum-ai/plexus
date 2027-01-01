import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { h, nextTick, ref, type Ref } from 'vue'
import { createMemoryHistory, createRouter, type Router } from 'vue-router'
import VersionActions from './VersionActions.vue'
import { editsReason } from '../evaluations/evaluate'
import { FLOW_UNREAD } from '../runNow'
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

let router: Router

/** Mounts the actions with a router, the save's one button as the default slot. */
async function mounted(over: { version?: VersionDetail; isEdited?: boolean; mayEdit?: boolean; number?: Ref<string>; edited?: Ref<boolean>; shown?: Ref<VersionDetail>; said?: string; callers?: Callers; onAsked?: (run: number, of: { id: number; number: number }) => void } = {}): Promise<HTMLElement> {
  router = createRouter({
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
          number: over.number?.value ?? '3',
          version: over.shown?.value ?? over.version ?? versionOf(),
          flowName: 'Support',
          callers: over.callers ?? null,
          isEdited: over.edited?.value ?? over.isEdited ?? false,
          mayEdit: over.mayEdit ?? true,
          said: over.said ?? '',
          saidFailing: false,
          otherAnswer: null,
          readAgain: () => Promise.resolve(true),
          readList: () => Promise.resolve(true),
          flowKind: 'trigger.manual',
          actor: 'Ona',
          onAsked: over.onAsked,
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
      expect(described.textContent).toBe(editsReason(true, { run: false, evaluate: true, activate: true }))
    }
  })

  // Fails without: the button Run version N for one who may run, before Evaluate, and none for a version that cannot be run here.
  it('draws Run version N before Evaluate, for one who may run a version this application can run', async () => {
    const runs = { change: true, export: true, edit: true, activate: true, evaluate: true, run: true }
    const named = (root: HTMLElement) => [...root.querySelectorAll('button:not(.save)')].map((one) => one.textContent?.trim())

    expect(named(await mounted({ version: versionOf({ number: 7, can: runs }) }))).toEqual(['Run version 7', 'Evaluate', 'Activate'])
    expect(named(await mounted({ version: versionOf({ number: 7, can: runs, readable: false }) }))).not.toContain('Run version 7')
    expect(named(await mounted({ version: versionOf({ number: 7, can: { ...runs, run: false } }) }))).toEqual(['Evaluate', 'Activate'])

    const alone = await mounted({ version: versionOf({ number: 7, can: { ...runs, edit: false, activate: false, evaluate: false } }), mayEdit: false })
    expect(named(alone)).toEqual(['Run version 7'])

    const edited = button(await mounted({ version: versionOf({ number: 7, can: runs }), isEdited: true }), 'Run version 7')
    expect(edited.getAttribute('aria-disabled')).toBe('true')
    expect(edited.disabled).toBe(false)
    expect(document.getElementById(edited.getAttribute('aria-describedby')!)!.textContent).toBe(editsReason(true, { run: true, evaluate: true, activate: true }))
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

describe('VersionActions: a run of the version shown', () => {
  const runs = { change: true, export: true, edit: true, activate: true, evaluate: true, run: true }
  const READ = { version: 7, calls_model: false, refusal: null, reason: null, spent: { amount: '0.41', currency: 'USD', day: null }, takes: null }
  const answers = (read: () => Response) =>
    vi.fn(async (url: string) => (url.endsWith('/run') ? read() : new Response(JSON.stringify({ run: 9001, status: 'queued' }), { status: 202 })))
  const shown = (over: Partial<VersionDetail> = {}) => versionOf({ id: 42, number: 7, can: runs, ...over })

  // Fails without: the press reading what the version's run would meet and opening the window with it, as a draft's.
  it('reads the version\'s run and opens the window of a draft', async () => {
    const sent = answers(() => new Response(JSON.stringify(READ)))
    vi.stubGlobal('fetch', sent)
    const root = await mounted({ version: shown() })

    button(root, 'Run version 7').click()
    await vi.waitFor(() => expect(document.querySelector('dialog[open]')).not.toBeNull())

    expect(sent.mock.calls[0]![0]).toContain('/versions/42/run')
    expect(document.querySelector('dialog[open]')!.textContent).toContain('Version 7, a draft, is run once on the queue.')
    expect(document.querySelector('dialog[open]')!.textContent).toContain('Ona')
  })

  // Fails without: the active version's window left as built, with no draft named.
  it('opens the window of Run now for the active version', async () => {
    vi.stubGlobal('fetch', answers(() => new Response(JSON.stringify(READ))))
    const root = await mounted({ version: shown({ state: 'active' }) })

    button(root, 'Run version 7').click()
    await vi.waitFor(() => expect(document.querySelector('dialog[open]')).not.toBeNull())

    expect(document.querySelector('dialog[open]')!.textContent).toContain('Version 7, the active one, is run once on the queue.')
  })

  // Fails without: the sentence said where the version's run could not be read, and nothing opened.
  it('says that the read failed, and opens nothing', async () => {
    vi.stubGlobal('fetch', answers(() => new Response('', { status: 500 })))
    const root = await mounted({ version: shown() })

    button(root, 'Run version 7').click()
    await vi.waitFor(() => expect(root.querySelector('[role="alert"]')?.textContent?.trim()).toBe(FLOW_UNREAD))

    expect(document.querySelector('dialog[open]')).toBeNull()
  })

  // Fails without: no window opened for a version that gave way to another while the press read.
  it('opens no window once another version is shown', async () => {
    const version = ref(shown())
    vi.stubGlobal('fetch', answers(() => new Response(JSON.stringify(READ))))
    const root = await mounted({ shown: version })

    button(root, 'Run version 7').click()
    version.value = shown({ id: 43, number: 8 })
    await new Promise((resolve) => setTimeout(resolve, 20))

    expect(document.querySelector('dialog[open]')).toBeNull()
  })

  // Fails without: the window of a run left open over another version than the one it was opened for.
  it('closes the window when another version is opened', async () => {
    vi.stubGlobal('fetch', answers(() => new Response(JSON.stringify(READ))))
    const number = ref('3')
    const root = await mounted({ version: shown(), number })
    button(root, 'Run version 7').click()
    await vi.waitFor(() => expect(document.querySelector('dialog[open]')).not.toBeNull())

    number.value = '4'
    await nextTick()

    expect(document.querySelector('dialog[open]')).toBeNull()
  })

  // Fails without: no window opened over edits made while the press read, also where the reading took them off the drawing.
  it('opens no window once the graph was edited while the press read', async () => {
    vi.stubGlobal('fetch', answers(() => new Response(JSON.stringify(READ))))
    const edited = ref(false)
    const root = await mounted({ version: shown(), edited })

    button(root, 'Run version 7').click()
    edited.value = true
    await nextTick()
    edited.value = false
    await new Promise((resolve) => setTimeout(resolve, 20))

    expect(document.querySelector('dialog[open]')).toBeNull()
  })

  // Fails without: one press held until its window is there, where the window reads what the event gave before it opens.
  it('opens one window for two presses, and one key for the run', async () => {
    const event = { ...READ, takes: { version: 7, trigger: 'trigger.event', source: 'order.paid', on: [], named: [], fields: null } }
    let kept: (value: Response) => void = () => {}
    const sent = vi.fn((url: string) => (url.endsWith('/run') ? Promise.resolve(new Response(JSON.stringify(event))) : new Promise<Response>((resolve) => (kept = resolve))))
    vi.stubGlobal('fetch', sent)
    const root = await mounted({ version: shown() })

    button(root, 'Run version 7').click()
    await vi.waitFor(() => expect(sent).toHaveBeenCalledTimes(2))
    button(root, 'Run version 7').click()
    await nextTick()

    expect(sent).toHaveBeenCalledTimes(2)
    kept(new Response(JSON.stringify({ fields: [{ name: 'order', type: 'string' }] })))
    await vi.waitFor(() => expect(document.querySelector('dialog[open]')).not.toBeNull())
  })

  // Fails without: the page told of the run a press with a lost answer asked for, once a second press finds it.
  it('tells the page of the run an earlier press asked for', async () => {
    vi.stubGlobal('fetch', vi.fn(async (url: string) => new Response(JSON.stringify(url.endsWith('/run') ? READ : { run: 9001, status: 'queued' }))))
    const asked: number[][] = []
    const root = await mounted({ version: shown(), onAsked: (run, of) => asked.push([run, of.id, of.number]) })

    button(root, 'Run version 7').click()
    await vi.waitFor(() => expect(document.querySelector('dialog[open] form')).not.toBeNull())
    document.querySelector('dialog[open] form')!.dispatchEvent(new Event('submit', { cancelable: true }))

    await vi.waitFor(() => expect(asked).toEqual([[9001, 42, 7]]))
    expect(document.querySelector('dialog[open]')).not.toBeNull()
  })

  // Fails without: the run asked for told to the page by its number, the window closed and the focus back on the button.
  it('tells the page of the run asked for, and stays', async () => {
    vi.stubGlobal('fetch', answers(() => new Response(JSON.stringify(READ))))
    const asked: number[][] = []
    const root = await mounted({ version: shown(), onAsked: (run, of) => asked.push([run, of.id, of.number]) })

    button(root, 'Run version 7').focus()
    button(root, 'Run version 7').click()
    await vi.waitFor(() => expect(document.querySelector('dialog[open] form')).not.toBeNull())
    document.querySelector('dialog[open] form')!.dispatchEvent(new Event('submit', { cancelable: true }))

    await vi.waitFor(() => expect(asked).toEqual([[9001, 42, 7]]))
    expect(router.currentRoute.value.path).toBe('/flows/support/versions/3')
    expect(document.querySelector('dialog[open]')).toBeNull()
    expect(document.activeElement).toBe(button(root, 'Run version 7'))
  })
})
