import { beforeEach, describe, expect, it, vi } from 'vitest'
import { h, nextTick, ref } from 'vue'
import { ApiError, UnreadAnswer } from '../api'
import Versions from './Versions.vue'
import { listenerOf } from '../listener/fixture'
import { notOffered, offered } from '../offers/fixture'
import type { Callers, FlowListener, FlowShown, ListedVersion, NodeCall, ScheduleEntry } from '../types'
import { configuredAt, DELETE_UNANSWERED, mountsApps, NO_ANSWERS, TIMES_READ_AGAIN, TIMES_UNREAD, TIMES_UNSHOWN, TRIGGER_READ_AGAIN, TRIGGER_UNREAD, TRIGGER_UNSHOWN, AnchorStub, words } from '../testing'
import { buttonNamed, pressing, questionOf, storedOf, submitting } from './testing'

const { get, post, put, remove } = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn(), put: vi.fn(), remove: vi.fn() }))

vi.mock('../api', async (original) => ({ ...(await original<typeof import('../api')>()), get, post, put, remove }))
vi.mock('vue-router', async () => (await import('../drafts/testing')).routerStub)

const entry = (name: string, change: Partial<ScheduleEntry> = {}): ScheduleEntry => ({
  name, cron: '0 7 * * *', words: 'Every day at 07:00', timezone: 'UTC', on: true, last: null, next: null, fault: null, input: {}, missed: null, ...change,
})
const stored = storedOf(entry)
/** The flow with these times, as its page reads it for one who may set them. */
const shown = (stamp: string, schedules: ScheduleEntry[]): FlowShown => ({
  flow: { slug: 'daily-news', name: 'Daily news', active_version: null, latest_version: null },
  trigger: { kind: 'trigger.schedule', schedules, hooks: { address: null, off: null, tokens: [] }, asleep: [], queue: null, stamp },
  can: { run: false, trigger: true, fences: false },
  fences: { settings: {}, stamp: 'f', spend: null, resting_until: null, problems: [], changes: [] },
  cases_box: { count: 0, groups: 0, runs: null, readable: true, can_read: false, can_change: false, threw: null },
  threads_box: null,
  actor: null,
  run_now: null,
  tool: notOffered,
})

/** A version of the flow, as its list gives it. */
const listed = (over: Partial<ListedVersion> = {}) => ({
  id: 5, number: 2, state: 'draft', note: null, author: null, hash: 'abcdef0123456789', created_at: null, passed_at: null, nodes: 2, calls_model: false, components_changed: false,
  other_components_changed: false, calls: [], why_not_activatable: null, readable: true, passed_by: null, documents: { behind: [], unreadable: [] }, held_skills: [], evaluation: null,
  evaluation_checked: true, latest_evaluation: null, evaluations: [], evaluations_count: 0, problems: [], ...over,
})

/** The flow whose active version starts at a record, with this listener and a time that is asleep. */
const listening = (over: Partial<FlowListener> = {}): FlowShown => {
  const flow = shown('a', [entry('morning')])

  return { ...flow, trigger: { ...flow.trigger, kind: 'trigger.record', listener: listenerOf(over) } }
}

let root: HTMLElement
/** The flow of the address: the route gives the same page another one. */
const slug = ref('daily-news')
/** The reads of the flow after the first, each answered by the test, in the order they were sent. */
let reads: { answer: (body: FlowShown) => void; fail: (error: Error) => void }[]

beforeEach(async () => {
  configuredAt()
  reads = []
  post.mockReset().mockResolvedValue({ words: 'Every day at 07:00', next: [], problems: { cron: [], timezone: [] }, timezones: ['UTC'] })
  put.mockReset().mockResolvedValue({ saved: true, stamp: 'z' })
  remove.mockReset().mockResolvedValue({ deleted: true })
  await open(shown('a', [entry('morning')]))
})

/** Mounts the flow's page, whose first read of the flow gives `body`. */
async function open(body: FlowShown, versions: unknown[] = [], can: { activate?: boolean; edit?: boolean } = {}, callers?: Callers): Promise<void> {
  unmount()
  slug.value = 'daily-news'
  let first = true
  get.mockReset().mockImplementation(async (path: string) => {
    if (path.endsWith('/versions')) {
      return { flow: { slug: 'daily-news', name: 'Daily news' }, versions, callers, can: { export: false, edit: false, activate: false, evaluate: false, ...can } }
    }

    if (path !== 'flows/daily-news' && path !== 'flows/other') {
      return { runs: [], page: 1, pages: 1, total: 0 }
    }

    if (first) {
      first = false

      return body
    }

    return new Promise((answer, fail) => reads.push({ answer, fail }))
  })

  ;({ root } = mount({ render: () => h(Versions, { slug: slug.value }) }, { tag: 'main', attach: 'replace', before: (app) => app.component('RouterLink', AnchorStub) }))
  await settled()
}

const { mount, unmount } = mountsApps()

async function settled(): Promise<void> {
  await new Promise((resolve) => setTimeout(resolve))
  await nextTick()
}

const buttonOf = (name: string): HTMLButtonElement => buttonNamed(root, name)

const press = pressing(buttonOf, settled)

const save = submitting(() => root.querySelector('dialog[open] form')!, settled)

/** Answers every read of the flow that is on its way: with the flow as it is now, or with a failure. */
async function came(body: FlowShown | Error): Promise<void> {
  reads.splice(0).forEach((read) => (body instanceof Error ? read.fail(body) : read.answer(body)))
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

  const statuses = () => [...root.querySelectorAll('[role="status"]')].map((line) => line.textContent)

  /** A switch that got no answer, up to the read after it. */
  async function lost(): Promise<void> {
    put.mockRejectedValueOnce(new ApiError(502, null, null))
    await press(SWITCH)
    expect(statuses()).toContain(TIMES_READ_AGAIN)
  }

  // Fails without: the reading after a lost answer told in the line under the box until the read has ended.
  it.each([
    ['as made', shown('b', [entry('morning', { on: false })]), 'morning is off.', undefined],
    ['as not found', shown('b', [entry('morning')]), '', TIMES_UNSHOWN],
    ['as uncertain, for the read fails', new ApiError(500), '', TIMES_UNREAD],
  ])('says that it reads again after a switch with no answer, and then tells the switch %s', async (_, now, status, alert) => {
    await lost()
    expect(root.querySelector('svg.plexus-wait')?.closest('p')?.textContent).toBe(TIMES_READ_AGAIN)
    expect(root.querySelector('[role="alert"]')).toBeNull()
    expect(document.activeElement).toBe(buttonOf(SWITCH))

    await came(now)
    expect(statuses()).not.toContain(TIMES_READ_AGAIN)
    expect(statuses()).toContain(status)
    expect(root.querySelector('[role="alert"]')?.textContent).toBe(alert)
  })

  // Fails without: the reading told to the question, and the ending said by what the reading found.
  it.each([
    ['is gone', shown('b', []), null],
    ['is still there', shown('b', [entry('morning')]), TIMES_UNSHOWN],
    ['is not known, for the read fails', new ApiError(500), TIMES_UNREAD],
  ])('says in the question of a delete with no answer that it reads again, and then that the time %s', async (_, now, alert) => {
    await press(DELETE)
    put.mockRejectedValueOnce(new ApiError(502, null, null))
    await save()
    expect(questionOf(root)).toEqual({ reading: TIMES_READ_AGAIN, mark: true, alert: null, waits: ['true', 'true'], focus: 'Keep it' })
    expect(statuses().filter((line) => line === TIMES_READ_AGAIN)).toHaveLength(1)

    await came(now)
    expect(questionOf(root)).toEqual(alert === null ? null : { reading: '', mark: false, alert, waits: [null, null], focus: alert })
    expect(statuses().includes('morning is deleted.')).toBe(alert === null)
  })

  // Fails without: the sentence kept to the flow whose page sent the switch.
  it("says nothing of that reading once the page is another flow's", async () => {
    await lost()
    slug.value = 'other'
    await settled()
    expect(statuses()).not.toContain(TIMES_READ_AGAIN)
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

describe("A flow's page: a trigger that listens", () => {
  const ON = 'Turn on the trigger'
  const OFF = 'Turn off the trigger'
  const part = () => root.querySelector('[role="group"]')

  // Fails without: the box's modes, its rows and its wish for more wired to the write and the further read.
  it('writes the mode pressed, with every button of the box held until it is read again, and shows the earlier firings asked for', async () => {
    await open(listening())
    get.mockResolvedValueOnce({ firings: [{ ...listenerOf().firings[0]!, id: 9115, subject: '4690' }], more: false })
    await press('Show 20 more')
    expect(get).toHaveBeenLastCalledWith('flows/daily-news/firings?before=9116')
    expect(root.textContent).toContain('orders 4690')

    await press(OFF)
    expect(put.mock.calls).toEqual([['flows/daily-news/trigger', { mode: 'off', stamp: listenerOf().stamp }]])
    expect([ON, OFF, SWITCH, DELETE].map((name) => buttonOf(name).getAttribute('aria-disabled'))).toEqual(['true', 'true', 'true', 'true'])

    await came(listening({ mode: 'off' }))
    expect([...root.querySelectorAll('[role="status"]')].map((line) => line.textContent)).toContain('The trigger is off.')
  })

  /** Presses "Turn on", whose question waits for the flow to be read: that read gives `now`. */
  async function askOn(now: FlowShown = listening()): Promise<void> {
    await press(ON)
    await came(now)
  }

  // Fails without: the flow read before the question, and the focus left to the trigger's part where that read takes the button away.
  it('keeps the focus on the button while the flow is read, and asks nothing where the trigger is on by then', async () => {
    await open(listening())
    await press(ON)
    expect([root.querySelector('dialog[open]'), document.activeElement]).toEqual([null, buttonOf(ON)])

    await came(listening({ mode: 'on' }))
    expect([root.querySelector('dialog[open]'), document.activeElement]).toEqual([null, part()])
  })

  /** Turns on, in a browser that gives the focus back to the pressed button as a dialog closes. */
  async function turnOn(now: FlowShown): Promise<void> {
    await askOn(now)
    root.querySelector('dialog[open]')!.addEventListener('close', () => buttonOf(ON).focus(), { once: true })
    await save()
  }

  // Fails without: the focus moved once the question is closed, to the alert where there is one, else to the trigger's part.
  it("moves the focus after the question to the box's alert, or to the trigger's part where nothing was refused", async () => {
    await open(listening({ mode: 'off' }))
    put.mockRejectedValueOnce(new ApiError(409))
    await turnOn(listening({ mode: 'off' }))
    await came(listening({ mode: 'off' }))
    expect(root.querySelector('dialog[open]')).toBeNull()
    expect(document.activeElement?.getAttribute('role')).toBe('alert')
    expect(document.activeElement?.textContent).toContain('nothing was changed.')

    await turnOn(listening({ mode: 'off' }))
    await came(listening({ mode: 'off' }))
    expect(root.querySelector('[role="alert"]')).toBeNull()
    expect(document.activeElement).toBe(part())
  })

  // Fails without: the queue's sentence of the flow's read handed to the question.
  it('ends the question with why this host cannot start a run', async () => {
    const queue = 'The trigger cannot start a run on this host.'
    const flow = listening()
    await open(flow)
    await askOn({ ...flow, trigger: { ...flow.trigger, queue } })

    expect(root.querySelector('dialog[open] p')!.textContent!.endsWith(` ${queue}`)).toBe(true)
  })

  // Fails without: the sentence kept until the question has closed; the live region behind an open one is inert.
  it('says that the trigger is on once the question has closed, not behind it', async () => {
    await open(listening())
    await askOn()
    const lines = () => [...root.querySelectorAll('[role="status"]')].map((line) => line.textContent)
    let behind: (string | null)[] = []
    root.querySelector('dialog[open]')!.addEventListener('close', () => (behind = lines()), { once: true })
    await save()
    await came(listening({ mode: 'on' }))

    expect(behind.join('')).toBe('')
    expect(lines()).toContain('The trigger is on.')
  })

  // Fails without: the reading told to the question, and the ending said by what the reading found.
  it.each([
    ['is on', listening({ mode: 'on' }), null],
    ['is as it was', listening(), TRIGGER_UNSHOWN],
    ['is not known, for the flow has none any more', shown('b', []), TRIGGER_UNREAD],
    ['is not known, for the read fails', new ApiError(500), TRIGGER_UNREAD],
  ])('says in the question with no answer that it reads again, and then that the trigger %s', async (_, now, alert) => {
    await open(listening())
    await askOn()
    put.mockRejectedValueOnce(new ApiError(502))
    await save()
    expect(questionOf(root)).toEqual({ reading: TRIGGER_READ_AGAIN, mark: true, alert: null, waits: ['true', 'true'], focus: 'Cancel' })

    await came(now)
    expect(questionOf(root)).toEqual(alert === null ? null : { reading: '', mark: false, alert, waits: [null, null], focus: alert })
    expect(root.textContent!.includes('The trigger is on.')).toBe(alert === null)
  })

  // Fails without: the refusal said before the box is read again, the question kept open with it over that read, and its closing answered where its button is gone.
  it.each([
    ['the fields have changed meanwhile', new ApiError(422, null, { message: 'The application now gives other fields.' }), 'The application now gives other fields.', listening({ fixed: true, watched: null, watched_since: null }), true],
    ['one may not set it any more', new ApiError(403), 'You may not set this trigger.', listening(), false],
  ])("keeps the refusal in the question when %s, and gives the focus to the trigger's part once it is closed", async (_, refusal, said, now, may) => {
    await open(listening())
    await askOn()
    put.mockRejectedValueOnce(refusal)
    await save()
    const told = () => root.querySelector('dialog[open] [role="alert"]')?.textContent
    expect(told()).toBe(said)
    await came({ ...now, can: { ...now.can, trigger: may } })
    expect(told()).toBe(said)
    expect([...part()!.querySelectorAll('button')].map((button) => button.textContent?.trim())).toEqual(may ? ['Turn off'] : [])

    await press('Cancel')
    expect(root.querySelector('dialog[open]')).toBeNull()
    expect(document.activeElement).toBe(part())
  })

  // Fails without: the focus moved for the trigger's question alone, also when that one was asked before and cancelled.
  it('leaves the focus as it is after a time is deleted', async () => {
    await open(listening())
    await askOn()
    await press('Cancel')
    expect(document.activeElement).toBe(buttonOf(ON))

    await press(DELETE)
    await save()
    await came(listening())
    expect(root.querySelector('dialog[open]')).toBeNull()
    expect(document.activeElement).not.toBe(part())
  })

  // Fails without: the sentence of a deleted token kept until the question has closed; the live region behind an open one is inert.
  it('says that a token is deleted once the question has closed, not behind it', async () => {
    const flow = shown('a', [])
    const token = { id: 7, name: 'ci', last_four: 'abcd', author: null, created_at: null, last_used_at: null }
    await open({ ...flow, trigger: { ...flow.trigger, kind: 'trigger.webhook', hooks: { address: 'https://example.test/hook', off: null, tokens: [token] } } })
    await press('Delete the token ci')
    const lines = () => [...root.querySelectorAll('[role="status"]')].map((line) => line.textContent)
    let behind: (string | null)[] = []
    root.querySelector('dialog[open]')!.addEventListener('close', () => (behind = lines()), { once: true })
    await save()
    await came(flow)

    expect(remove).toHaveBeenCalledWith('flows/daily-news/hook-tokens/7')
    expect(behind.join('')).toBe('')
    expect(lines()).toContain('ci is deleted.')
  })
})

describe("A flow's page: the window of a webhook's token", () => {
  // Fails without: the focus given to the box as the window closes, where a read has taken the button that opened it.
  it('leaves the focus in the box once the right went', async () => {
    const flow = shown('a', [])
    const webhook: FlowShown = { ...flow, trigger: { ...flow.trigger, kind: 'trigger.webhook', hooks: { address: 'https://example.test/hook', off: null, tokens: [] } } }
    await open(webhook)
    buttonOf('Make a token').focus()
    await press('Make a token')
    post.mockRejectedValueOnce(new ApiError(403))
    await save()
    await came({ ...webhook, can: { ...webhook.can, trigger: false } })
    await press('Cancel')
    await settled()

    expect(root.querySelector('dialog[open]')).toBeNull()
    expect(document.activeElement).toBe([...root.querySelectorAll('h2')].find((heading) => words(heading).startsWith('How this flow is started'))!.closest('section'))
  })
})

describe('The answer of a deleted token', () => {
  const FAILED = 'It could not be deleted.'
  const ENDED = 'Your session has ended: reload the page to delete it.'
  const MESSAGE = { message: 'As the server says it.' }
  const token = { id: 7, name: 'ci', last_four: 'abcd', author: null, created_at: null, last_used_at: null }
  const flow = shown('a', [])

  /** Presses the token's delete with one answer to give; what the question then says, null once it has closed. */
  async function deleted(gives: () => Promise<unknown>): Promise<string | null> {
    await open({ ...flow, trigger: { ...flow.trigger, kind: 'trigger.webhook', hooks: { address: 'https://example.test/hook', off: null, tokens: [token] } } })
    remove.mockImplementationOnce(gives)
    await press('Delete the token ci')
    await save()
    await came(flow)
    const question = root.querySelector('dialog[open]')

    return question === null ? null : (question.querySelector('[role="alert"]')?.textContent?.trim() ?? '')
  }

  // Fails without: a success that says nothing of the delete, or a request that failed, said as one that may have been made.
  it('closes only over an answer that says it is deleted', async () => {
    expect(await deleted(async () => ({ deleted: true }))).toBeNull()
    expect(await deleted(async () => ({}))).toBe(DELETE_UNANSWERED)
    expect(await deleted(async () => null)).toBe(DELETE_UNANSWERED)
    expect(await deleted(() => Promise.reject(new UnreadAnswer(200)))).toBe(DELETE_UNANSWERED)
  })

  // Fails without: the status and the body of a refusal read by the outcome of a token's delete.
  it.each<readonly [number, unknown, string | null]>([
    [401, null, ENDED],
    [419, null, ENDED],
    [403, MESSAGE, "You may not make or delete this flow's tokens."],
    [404, null, null],
    [409, MESSAGE, FAILED],
    [413, null, FAILED],
    [422, MESSAGE, 'As the server says it.'],
    [422, null, FAILED],
    [429, null, FAILED],
    ...NO_ANSWERS.map(([status, body]) => [status, body, DELETE_UNANSWERED] as const),
  ])('says of a %i, %j what came of it', async (status, body, says) => {
    expect(await deleted(() => Promise.reject(status === 0 ? new TypeError('Failed to fetch') : new ApiError(status, null, body)))).toBe(says)
  })
})

describe("A flow's page that the address gives to another flow", () => {
  const token = { id: 7, name: 'ci', last_four: 'abcd', author: null, created_at: null, last_used_at: null }
  const held = (): FlowShown => {
    const flow = listening()

    return { ...flow, trigger: { ...flow.trigger, hooks: { address: null, off: null, tokens: [token] } } }
  }

  /** Goes to the other flow, and reads it. */
  async function goOn(): Promise<void> {
    slug.value = 'other'
    await settled()
    await came(shown('b', [entry('noon')]))
  }

  /** What the box says: its sentences of a write, and its alert. */
  const told = () => [...root.querySelectorAll('[role="status"], [role="alert"]')].map((line) => line.textContent).join('')

  // Fails without: the one question of a time, a token and the trigger closed as the flow changes, and the answer of what it sent not said there.
  it.each([
    ['Delete the time morning', put],
    ['Delete the token ci', remove],
    ['Turn on the trigger', put],
  ])('closes the question of "%s", also once it is answered, and says nothing of it there', async (button, call) => {
    for (const answered of [false, true]) {
      await open(held())
      await press(button)
      await came(held())
      expect(root.querySelector('dialog[open]')).not.toBeNull()
      let wrote: (body: unknown) => void = () => {}

      if (answered) {
        call.mockReturnValueOnce(new Promise((resolve) => (wrote = resolve)))
        await save()
      }

      await goOn()
      expect(root.querySelector('dialog[open]')).toBeNull()
      wrote({ deleted: true })
      await settled()
      await came(shown('b', [entry('noon')]))
      expect(told()).toBe('')
    }
  })

  // Fails without: the flow of the address given to the writes of the box; a switch asks nothing, so no question holds its answer back.
  it('says nothing there of a time that was being switched', async () => {
    let wrote: (body: unknown) => void = () => {}
    put.mockReturnValueOnce(new Promise((resolve) => (wrote = resolve)))
    await press(SWITCH)
    await goOn()
    wrote({})
    await settled()
    await came(shown('b', [entry('noon')]))

    expect(told()).toBe('')
  })

  // Fails without: the box's sentence and its alert taken back as the flow changes.
  it('takes back what the box said of the flow left', async () => {
    await press(SWITCH)
    await came(shown('b', [entry('morning', { on: false })]))
    expect(told()).toContain('morning is off.')
    await goOn()
    expect(told()).toBe('')

    await open(shown('a', [entry('morning')]))
    put.mockRejectedValueOnce(new ApiError(403))
    await press(SWITCH)
    expect(told()).toContain("You may not set this flow's times.")
    await goOn()
    expect(told()).toBe('')
  })

  // Fails without: the flow the form saved, compared with the page's.
  it('says nothing there of a time the form saved', async () => {
    await press(EDIT)
    let wrote: (body: unknown) => void = () => {}
    put.mockReturnValueOnce(new Promise((resolve) => (wrote = resolve)))
    await save()
    await goOn()
    wrote({})
    await settled()
    await came(shown('b', [entry('noon')]))

    expect(told()).toBe('')
  })
})

describe("A flow's page: the dialog that activates a version", () => {
  // Fails without: the version read again reaching the dialog with its `trigger_on`; the dialog would not warn.
  it('warns of a trigger that comes on at once', async () => {
    await open(shown('a', [entry('morning')]), [listed({ trigger_on: true })], { activate: true })

    await press('Activate version 2')
    await came(shown('a', [entry('morning')]))

    expect(root.querySelector('dialog[open]')?.textContent).toContain("This version's trigger was turned on before")
  })
})

describe("A flow's page: the versions of other flows a version calls", () => {
  const CHANGED = 'A component this version uses has changed since it was made.'
  const CALLS = 'It calls version 4 of Customer note, and version 5 is active there now.'
  const call: NodeCall = {
    node: 'note', flow: { slug: 'customer-note', name: 'Customer note' }, version: { number: 4, hash: 'aa' }, active: { number: 5, hash: 'bb' }, behind: true,
  }
  const card = () => words(root.querySelector('article')!)
  const opened = (over: Partial<ListedVersion>, can = {}) => open(shown('a', [entry('morning')]), [listed({ components_changed: true, calls: [call], ...over })], can)

  // Fails without: the component's line drawn for the other components alone, and the call's line of its own.
  it('says a called flow that moved on apart from a component that changed', async () => {
    await opened({})
    expect(card()).toContain(CALLS)
    expect(card()).not.toContain(CHANGED)

    await opened({ other_components_changed: true })
    expect(card()).toContain(CALLS)
    expect(card()).toContain(CHANGED)
  })

  // Fails without: the button of a version behind in a call alone, its press sent to the calls' address, or the refusal said on its card.
  it("drafts with the versions active now, and says the server's refusal", async () => {
    await opened({}, { edit: true })
    const NAME = 'Draft with the version active now, version 2'
    expect([...root.querySelectorAll('article button')].map((one) => words(one as HTMLElement))).not.toContain('Draft with the current documents')

    post.mockRejectedValueOnce(new ApiError(409, null, { message: 'note: the input of customer-note needs name' }))
    await press(NAME)

    expect(post).toHaveBeenLastCalledWith('versions/5/calls', {})
    expect(words(root.querySelector('article [role="alert"]')!)).toBe('note: the input of customer-note needs name')
    await came(shown('a', [entry('morning')]))
    expect(document.activeElement).toBe(buttonOf(NAME))
  })

  // Fails without: the kind pressed held; both buttons would say they draft.
  it('says of the pressed button alone that it drafts, and lets neither be pressed meanwhile', async () => {
    await opened({ documents: { behind: ['manual'], unreadable: [] } }, { edit: true })
    post.mockReturnValueOnce(new Promise(() => {}))
    await press('Draft with the version active now, version 2')

    const drafts = [...root.querySelectorAll<HTMLElement>('article button[aria-disabled]')]
    expect(drafts.map(words)).toEqual(['Draft with the current documents', 'Drafting…'])
  })

  // Fails without: the callers of the list read again handed to the dialog.
  it('lists who calls the flow in the dialog that activates a version', async () => {
    const callers: Callers = { versions: 1, flows: 1, shown: [{ flow: { slug: 'order-help', name: 'Order help' }, number: 6, state: 'active', calls: 1 }], more: 0 }
    await open(shown('a', [entry('morning')]), [listed()], { activate: true }, callers)

    await press('Activate version 2')
    await came(shown('a', [entry('morning')]))

    expect(root.querySelector('dialog[open]')?.textContent).toContain('Order help: its active version 6 calls version 1')
  })

  // Fails without: the callers' line under what is said of the activation, on its card and in the region that is heard.
  it('says under an activation what the callers go on calling', async () => {
    await open(shown('a', [entry('morning')]), [listed()], { activate: true })
    post.mockResolvedValueOnce({ version: { id: 5, number: 2, state: 'active' }, flow: {}, retired: null, notes: [], callers: { active: 0, passed: 2, later: false } })

    await press('Activate version 2')
    await came(shown('a', [entry('morning')]))
    await save()
    await came(shown('a', [entry('morning')]))

    const drawn = [...root.querySelectorAll('article p')].find((one) => one.textContent === 'Version 2 is active.')!
    expect(drawn.nextElementSibling!.textContent).toBe('2 passed versions can no longer be activated.')
    expect(words(root.querySelector('p[role="status"]')!)).toBe('Version 2 is active. 2 passed versions can no longer be activated.')
  })

  // Fails without: the right to edit asked for.
  it('offers the draft only to one who may edit', async () => {
    await opened({}, { edit: true })
    expect(words(root)).toContain('Draft with')

    await opened({}, { edit: false })
    expect(words(root)).not.toContain('Draft with')
  })
})

describe("A flow's page: the flow as a tool", () => {
  // Fails without: the box given the page's own read of the flow, and what it says given to the page's line.
  it('reads the flow again after an offer is ended, and then says so', async () => {
    await open({ ...shown('a', []), tool: offered })
    await press('Stop offering')
    await save()
    await came(shown('a', []))

    expect(root.textContent).toContain('This flow is not offered.')
    expect([...root.querySelectorAll('[role="status"]')].map((line) => line.textContent)).toContain('The flow is no longer offered.')
  })

  // Fails without: the page's new read given to the box before the save that got no answer is looked for in it.
  it('finds in the flow read again a save that got no answer', async () => {
    await open({ ...shown('a', []), tool: offered })
    await press('Edit')
    put.mockRejectedValueOnce(new ApiError(502))
    const name = root.querySelector<HTMLInputElement>('dialog[open] input')!
    name.value = 'stories'
    name.dispatchEvent(new Event('input'))
    await save()
    await came({ ...shown('a', []), tool: { ...offered, offer: { ...offered.offer!, name: 'stories' } } })

    expect(root.querySelector('dialog[open]')).toBeNull()
    expect([...root.querySelectorAll('[role="status"]')].map((line) => line.textContent)).toContain('The tool is saved.')
  })

  // Fails without: a box of its own for each flow, so that its question and its write say nothing on another's page.
  it('says nothing of it on the page of another flow', async () => {
    await open({ ...shown('a', []), tool: offered })
    await press('Stop offering')
    let wrote: (body: unknown) => void = () => {}
    put.mockReturnValueOnce(new Promise((resolve) => (wrote = resolve)))
    await save()
    slug.value = 'other'
    await settled()
    const other = shown('b', [])
    await came({ ...other, flow: { ...other.flow, slug: 'other' } })
    expect(root.querySelector('dialog[open]')).toBeNull()
    wrote({})
    await settled()
    await came({ ...other, flow: { ...other.flow, slug: 'other' } })

    expect(root.textContent).not.toContain('no longer offered')
  })
})
