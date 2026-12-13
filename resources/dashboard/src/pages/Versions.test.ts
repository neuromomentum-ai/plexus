import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { createApp, defineComponent, h, nextTick, type App } from 'vue'
import { ApiError } from '../api'
import Versions from './Versions.vue'
import type { FlowShown, ScheduleEntry } from '../types'

const { get, post, put } = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn(), put: vi.fn() }))

vi.mock('../api', async (original) => ({ ...(await original<typeof import('../api')>()), get, post, put }))
vi.mock('../leaving', () => ({ useLeaving: () => undefined }))
vi.mock('vue-router', async (original) => ({ ...(await original<typeof import('vue-router')>()), useRouter: () => ({ push: vi.fn() }) }))

// jsdom may lack the dialog's methods: a closing is heard as the browser says it, by a `close` event, and only of a
// dialog that is open.
HTMLDialogElement.prototype.showModal ??= function (this: HTMLDialogElement) {
  this.setAttribute('open', '')
}
HTMLDialogElement.prototype.close ??= function (this: HTMLDialogElement) {
  if (this.hasAttribute('open')) {
    this.removeAttribute('open')
    this.dispatchEvent(new Event('close'))
  }
}

const entry = (name: string, change: Partial<ScheduleEntry> = {}): ScheduleEntry => ({
  name, cron: '0 7 * * *', words: 'Every day at 07:00', timezone: 'UTC', on: true, last: null, next: null, fault: null, input: {}, missed: null, ...change,
})
const stored = (name: string, change: Partial<ScheduleEntry> = {}) => {
  const { cron, timezone, input, on } = entry(name, change)

  return { name, cron, timezone, input, on }
}
/** The flow with these times, as its page reads it for one who may set them. */
const shown = (stamp: string, schedules: ScheduleEntry[]): FlowShown => ({
  flow: { slug: 'daily-news', name: 'Daily news', active_version: null },
  trigger: { kind: 'trigger.schedule', schedules, hooks: { address: null, off: null, tokens: [] }, asleep: [], queue: null, stamp },
  can: { run: false, trigger: true, fences: false },
  fences: { settings: {}, stamp: 'f', spend: null, resting_until: null, problems: [], changes: [] },
  cases_box: { count: 0, groups: 0, runs: null, readable: true, can_read: false, can_change: false, threw: null },
  threads_box: null,
  actor: null,
  run_now: null,
})

let app: App | null = null
let root: HTMLElement
/** The reads of the flow after the first, each answered by the test, in the order they were sent. */
let reads: { answer: (body: FlowShown) => void; fail: (error: Error) => void }[]

beforeEach(async () => {
  reads = []
  post.mockReset().mockResolvedValue({ words: 'Every day at 07:00', next: [], problems: { cron: [], timezone: [] }, timezones: ['UTC'] })
  put.mockReset().mockResolvedValue({ saved: true, stamp: 'z' })
  let first = true
  get.mockReset().mockImplementation(async (path: string) => {
    if (path === 'flows/daily-news/versions') {
      return { flow: { slug: 'daily-news', name: 'Daily news' }, versions: [], can: { export: false, edit: false, activate: false, evaluate: false } }
    }

    if (path !== 'flows/daily-news') {
      return { runs: [], page: 1, pages: 1, total: 0 }
    }

    if (first) {
      first = false

      return shown('a', [entry('morning')])
    }

    return new Promise((answer, fail) => reads.push({ answer, fail }))
  })

  root = document.createElement('main')
  document.body.replaceChildren(root)
  app = createApp({ render: () => h(Versions, { slug: 'daily-news' }) })
  app.component('RouterLink', defineComponent({ setup: (_, { slots }) => () => h('a', slots.default?.()) }))
  app.mount(root)
  await settled()
})

afterEach(() => {
  app?.unmount()
  app = null
  document.body.innerHTML = ''
})

async function settled(): Promise<void> {
  await new Promise((resolve) => setTimeout(resolve))
  await nextTick()
}

function buttonOf(name: string): HTMLButtonElement {
  const found = [...root.querySelectorAll('button')].find((one) => (one.getAttribute('aria-label') ?? one.textContent ?? '').trim() === name)

  if (found === undefined) {
    throw new Error(`no button ${name}`)
  }

  return found
}

/** Presses a button as a person does, with the focus on it. */
async function press(name: string): Promise<void> {
  const button = buttonOf(name)
  button.focus()
  button.click()
  await settled()
}

async function save(): Promise<void> {
  root.querySelector('dialog[open] form')!.dispatchEvent(new Event('submit', { cancelable: true }))
  await settled()
}

/** Answers every read of the flow that is on its way with the times as another person has them now. */
async function came(body: FlowShown): Promise<void> {
  reads.splice(0).forEach((read) => read.answer(body))
  await settled()
}

const ADD = 'Add a time'
const EDIT = 'Edit the time morning'
const SWITCH = 'Switch off the time morning'
const DELETE = 'Delete the time morning'
const THEIRS = { cron: '0 5 * * *' }
const bodies = () => put.mock.calls.map(([, body]) => body)

describe("A flow's page: the form of a time", () => {
  // Fails without: the times and the stamp held when the form opens; the new stamp would go up with the old fields.
  it('saves from the read it was opened with, also when a read sent before comes back meanwhile', async () => {
    await press(ADD)
    put.mockRejectedValueOnce(new ApiError(409, null, {}))
    await save()
    await press('Cancel')
    await press(EDIT)
    expect(reads).toHaveLength(1)
    await came(shown('b', [entry('morning', THEIRS), entry('noon')]))
    expect(root.textContent).toContain('noon')

    await save()
    expect(bodies()[1]).toEqual({ schedules: [stored('morning')], stamp: 'a' })
  })

  // Fails without: the new read kept to the opening that went stale; a form opened since would undo another's change.
  it('gives the read after a stale save to no form that was opened since', async () => {
    await press(EDIT)
    put.mockRejectedValueOnce(new ApiError(409, null, {}))
    await save()
    await press('Cancel')
    await press(EDIT)
    expect(reads).toHaveLength(1)
    await came(shown('b', [entry('morning', THEIRS)]))

    await save()
    expect(bodies()).toEqual([0, 1].map(() => ({ schedules: [stored('morning')], stamp: 'a' })))
  })

  // Fails without: the times held when "Add a time" opens; the new time alone would go up, with no stamp.
  // Fails without: the times held anew after a stale answer; each save would be refused again.
  it('saves again after a stale save from the read that followed it', async () => {
    await press(ADD)
    const name = root.querySelector<HTMLInputElement>('dialog[open] input[type="text"], dialog[open] input:not([type])')!
    name.value = 'noon'
    name.dispatchEvent(new Event('input'))
    put.mockRejectedValueOnce(new ApiError(409, null, {}))
    await save()
    await came(shown('b', [entry('morning', THEIRS)]))
    expect(name.value).toBe('noon')

    await save()
    expect(bodies()[0]).toEqual({ schedules: [stored('morning'), expect.objectContaining({ name: 'noon' })], stamp: 'a' })
    expect(bodies()[1]).toEqual({ schedules: [stored('morning', THEIRS), expect.objectContaining({ name: 'noon' })], stamp: 'b' })
  })
})

describe("A flow's page: after one's own write", () => {
  const dialog = () => root.querySelector('dialog[open]')

  /** Every button of the times waits: it says so, and a press of it opens nothing and sends nothing. */
  async function allWait(): Promise<void> {
    const sent = put.mock.calls.length

    for (const name of [ADD, EDIT, SWITCH, DELETE]) {
      await press(name)
      expect([name, buttonOf(name).getAttribute('aria-disabled'), dialog() === null, put.mock.calls.length]).toEqual([name, 'true', true, sent])
    }
  }

  const free = () => expect([ADD, EDIT, DELETE].map((name) => buttonOf(name).getAttribute('aria-disabled'))).toEqual([null, null, null])

  // Fails without: the wait for the read after a write; a form opened before it would be refused for the reader's own change.
  it('lets no time be added, edited, switched or deleted until a switch and its read are back, and then edits from that read', async () => {
    let wrote: (body: unknown) => void = () => {}
    put.mockReturnValueOnce(new Promise((resolve) => (wrote = resolve)))
    await press(SWITCH)
    await allWait()
    wrote({})
    await settled()
    expect(reads).toHaveLength(1)
    await allWait()

    await came(shown('b', [entry('morning', { on: false })]))
    free()
    await press(EDIT)
    await save()
    expect(bodies()[1]).toEqual({ schedules: [stored('morning', { on: false })], stamp: 'b' })
  })

  // Fails without: the refusal taken back by a save from the form; "nothing was changed" would stand beside "is saved".
  it('takes an old refusal back when a time is saved from the form', async () => {
    put.mockRejectedValueOnce(new ApiError(409, null, {}))
    await press(SWITCH)
    await came(shown('b', [entry('morning', THEIRS)]))
    expect(root.textContent).toContain('nothing was changed.')

    await press(EDIT)
    await save()
    await came(shown('c', [entry('morning', THEIRS)]))
    expect(root.textContent).toContain('morning is saved.')
    expect(root.textContent).not.toContain('nothing was changed.')
  })

  it('waits for the read after a save too, with the focus kept on the button that opened the form', async () => {
    await press(EDIT)
    await save()
    expect(dialog()).toBeNull()
    expect(document.activeElement).toBe(buttonOf(EDIT))
    await allWait()

    await came(shown('b', [entry('morning')]))
    free()
  })

  // Fails without: the wait ended by a read that fails too; nothing could be set until the page is loaded again.
  it('waits no longer when that read fails', async () => {
    await press(SWITCH)
    await allWait()
    reads.splice(0).forEach((read) => read.fail(new ApiError(500)))
    await settled()

    free()
    await press(EDIT)
    expect(dialog()).not.toBeNull()
  })
})
