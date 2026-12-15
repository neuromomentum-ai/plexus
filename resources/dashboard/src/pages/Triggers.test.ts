import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { createApp, defineComponent, h, nextTick, type App } from 'vue'
import { ApiError } from '../api'
import { schedulerOf, statesOf, triggersReadOf } from '../triggers/fixture'
import type { TriggersFlow, TriggersRead } from '../types'
import Triggers from './Triggers.vue'

const { get, put } = vi.hoisted(() => ({ get: vi.fn(), put: vi.fn() }))

vi.mock('../api', async (original) => ({ ...(await original<typeof import('../api')>()), get, put }))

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

const QUEUE = 'No trigger can start a run on this host: its queue would play the run inside the request that raised the event.'
const STALE = 'The trigger had been changed since the page read it. It is read again as it is now: nothing was changed.'
const NOTHING = 'No flow starts at a record or an event yet.'
const READER = "A trigger is turned on by someone who may set a flow's times, or with php artisan plexus:settings {flow} --trigger=on."
const FIELDS = 'The fields of orders differ.'

const FLOWS = statesOf()
const [ON, WATCHES] = ['order-follow-up', 'paid-thanks']
const stampOf = (slug: string): string => FLOWS.find((flow) => flow.slug === slug)!.listener.stamp

/** The flows with one trigger set anew, as another read gives them. */
const moved = (slug: string, change: Partial<TriggersFlow['listener']>): TriggersRead =>
  triggersReadOf({ flows: FLOWS.map((flow) => (flow.slug === slug ? { ...flow, listener: { ...flow.listener, stamp: 'b', ...change } } : flow)) })
const without = (slug: string): TriggersRead => triggersReadOf({ flows: FLOWS.filter((flow) => flow.slug !== slug) })

let app: App | null = null
let root: HTMLElement

beforeEach(() => {
  vi.useFakeTimers({ now: new Date('2026-12-13T14:20:00Z') })
  get.mockReset()
  put.mockReset().mockResolvedValue({ saved: true, stamp: 'b' })
})

afterEach(() => {
  app?.unmount()
  app = null
  document.body.innerHTML = ''
  vi.useRealTimers()
})

const settled = () => vi.advanceTimersByTimeAsync(0)
const minute = () => vi.advanceTimersByTimeAsync(60_000)

async function mounted(): Promise<void> {
  // The page's heading is looked for in the page's main.
  root = document.createElement('main')
  document.body.replaceChildren(root)
  app = createApp({ render: () => h(Triggers) })
  app.component('RouterLink', defineComponent({ props: { to: { type: String, required: true } }, setup: (props, { slots }) => () => h('a', { href: props.to }, slots.default?.()) }))
  app.mount(root)
  await settled()
}

async function opened(answer: TriggersRead = triggersReadOf()): Promise<void> {
  get.mockResolvedValue(answer)
  await mounted()
}

/** Holds the next answer of a read or a write until the test gives it; an error is one that refuses it. */
function held(call: typeof get): (answer: unknown) => Promise<void> {
  let give: (answer: unknown) => void = () => {}
  call.mockReturnValueOnce(new Promise((resolve, reject) => (give = (answer) => (answer instanceof Error ? reject(answer) : resolve(answer)))))

  return async (answer) => {
    give(answer)
    await settled()
  }
}

const words = (of: Element | null | undefined): string => (of?.textContent ?? '').replace(/\s+/g, ' ').trim()
const said = () => words(root)
/** The page's sentences in their order, each apart. */
const sentences = () => [...root.querySelectorAll('p, [role="status"] > span')].map(words).filter((one) => one !== '')
const statuses = () => [...root.querySelectorAll('[role="status"]')].map(words).filter((one) => one !== '')
const alertOf = () => root.querySelector<HTMLElement>('[role="alert"]')
const dialog = () => root.querySelector('dialog[open]')
/** The open menu of a row, drawn over the page. */
const menu = () => document.querySelector('[role="menu"]')
const list = () => root.querySelector<HTMLElement>('section[aria-label="The triggers"]')
const row = (slug: string) => root.querySelector<HTMLElement>(`tbody [data-trigger="${slug}"]`)!
const focused = () => document.activeElement?.getAttribute('aria-label') ?? words(document.activeElement)
/** The page's reads since it was opened, the first apart. */
const rereads = () => get.mock.calls.length - 1

const buttonOf = (name: string): HTMLButtonElement => {
  const found = [...root.querySelectorAll('button')].find((one) => (one.getAttribute('aria-label') ?? words(one)) === name)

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

async function answerYes(): Promise<void> {
  dialog()!.querySelector('form')!.dispatchEvent(new Event('submit', { cancelable: true }))
  await settled()
}

const TURN_ON = 'Turn on the trigger of Paid thanks'
const TURN_OFF = 'Turn off the trigger of Order follow-up'
const WATCH = 'Have the trigger of Order follow-up watch only'
const MENU = 'Actions for the trigger of Order follow-up'

describe('Triggers', () => {
  it('says that it reads, and shows nothing else under its heading until it has', async () => {
    const answer = held(get)
    await mounted()
    expect(get.mock.calls.map(([path]) => path)).toEqual(['triggers'])
    expect([words(root.querySelector('h1')), statuses(), list()]).toEqual(['Triggers', ['Reading…'], null])

    await answer(triggersReadOf())
    expect([statuses(), list() !== null]).toEqual([[], true])
  })

  it('says in the place of the list that the tables are not there', async () => {
    await opened(triggersReadOf({ migrated: false, registered: { records: [], events: [] }, flows: [] }))

    expect(sentences()).toEqual(['Triggers need tables that are not in this database yet.', 'Run php artisan migrate. Until then no record and no event starts a flow.'])
    expect([...root.querySelectorAll('code')].map(words)).toEqual(['php artisan migrate'])
  })

  // Fails without: the queue's sign kept to a list; there is no trigger here that it could be said of.
  it.each([
    [
      'names what the application registers, and how a trigger comes to be,',
      { records: ['orders', 'products', 'invoices'], events: ['order-paid'] },
      [
        'Give a flow a version that starts at a record trigger or an event trigger on its canvas, and activate it. It appears here and only watches until someone turns it on.',
        'Your application registers the records orders, products and invoices and the event order-paid.',
      ],
      ['orders', 'products', 'invoices', 'order-paid'],
    ],
    [
      'says how a record and an event are registered, where none is,',
      { records: [], events: [] },
      ['Your application registers no record and no event. It names them in its code with Plexus::record() and Plexus::event(); then a flow can start at one.'],
      ['Plexus::record()', 'Plexus::event()'],
    ],
  ])('%s when there is nothing to list', async (_, registered, text, codes) => {
    for (const trigger of [true, false]) {
      app?.unmount()
      await opened(triggersReadOf({ registered, flows: [], can: { trigger }, queue: QUEUE }))
      expect(sentences()).toEqual([NOTHING, ...text])
      expect([...root.querySelectorAll('code')].map(words)).toEqual(codes)
    }
  })

  it('lists the triggers with their counts and the note under them, and says to a reader alone how one is turned on', async () => {
    const note = "What a trigger listens to is part of a flow's version"
    const after = () => [...root.querySelectorAll('p')].map(words).filter((line) => line.startsWith('5 triggers') || line.startsWith('A trigger is') || line.startsWith(note))

    await opened()
    expect(root.querySelectorAll('tbody tr')).toHaveLength(5)
    expect(after()).toEqual(['5 triggers: 1 on, 3 watching only, 1 off.', expect.stringContaining(note)])
    expect(statuses()).toEqual([])

    app?.unmount()
    await opened(triggersReadOf({ can: { trigger: false } }))
    expect(after()).toEqual(['5 triggers: 1 on, 3 watching only, 1 off.', READER, expect.stringContaining(note)])
    expect(root.querySelectorAll('button')).toHaveLength(0)
  })

  // Fails without: the queue's sentence above the list, in an element that is there before it, and handed to the list,
  // whose button is then not filled.
  it("says above the list why this host cannot start a run, also when a later read says it first", async () => {
    await opened()
    const live = [...root.querySelectorAll('[role="status"]')]
    expect(buttonOf(TURN_ON).className).toContain('primary-action')

    get.mockResolvedValue(triggersReadOf({ queue: QUEUE }))
    await minute()
    expect(sentences().slice(0, 2)).toEqual([QUEUE, 'A trigger that watches still records. Set a queue connection that a worker plays.'])
    const sign = [...root.querySelectorAll('[role="status"]')].find((one) => words(one) !== '')!
    expect(live).toContain(sign)
    expect(sign.compareDocumentPosition(list()!) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy()
    expect(buttonOf(TURN_ON).className).not.toContain('primary-action')
  })

  it.each([
    [500, 'The dashboard could not read this. Reload the page.'],
    [403, 'You may not view this.'],
  ])('says it when the first read is answered with %i', async (status, sentence) => {
    get.mockRejectedValue(new ApiError(status))
    await mounted()

    expect([statuses(), list()]).toEqual([[sentence], null])
  })

  it('keeps the list when a later read fails, and says when it was read', async () => {
    await opened()
    get.mockRejectedValue(new ApiError(500))
    await minute()

    expect(said()).toContain('What this page shows was read at')
    expect(root.querySelectorAll('tbody tr')).toHaveLength(5)
  })
})

describe('Triggers: Turn off and Watch only', () => {
  // Fails without: the focus after a write left to the write; the list would take it first, and a screen reader would
  // say the list.
  it.each([
    [TURN_OFF, 'off', 'The trigger of Order follow-up is off.', WATCH],
    [WATCH, 'trial', 'The trigger of Order follow-up watches only.', 'Turn on the trigger of Order follow-up'],
  ] as const)('%s is sent at once with the stamp of its row, said, read again, and the focus goes to the first button of the row', async (name, mode, sentence, first) => {
    await opened()
    const listFocused = vi.fn()
    list()!.addEventListener('focus', listFocused)
    get.mockResolvedValue(moved(ON, { mode, given: mode }))
    await press(name)

    expect(put.mock.calls).toEqual([['flows/order-follow-up/trigger', { mode, stamp: stampOf(ON) }]])
    expect(dialog()).toBeNull()
    expect(rereads()).toBe(1)
    expect(statuses()).toEqual([sentence])
    expect(alertOf()).toBeNull()
    expect(focused()).toBe(first)
    expect(listFocused).not.toHaveBeenCalled()
  })

  // Fails without: one write at a time on the whole page, until its read is back, and no read of the minute meanwhile.
  it('lets nothing else be done, and reads nothing of its own, while the write or its read is on its way', async () => {
    await opened()
    const wrote = held(put)
    buttonOf(TURN_OFF).click()
    buttonOf(TURN_ON).click()
    await minute()
    expect(rereads()).toBe(0)

    const came = held(get)
    for (const step of [() => wrote({}), () => came(moved(ON, { mode: 'off' }))]) {
      for (const name of [TURN_OFF, WATCH, TURN_ON, MENU]) {
        await press(name)
        expect(buttonOf(name).getAttribute('aria-disabled')).toBe('true')
      }
      expect([dialog(), menu(), put.mock.calls.length]).toEqual([null, null, 1])
      await step()
    }

    expect(buttonOf(TURN_ON).getAttribute('aria-disabled')).toBeNull()
    expect(rereads()).toBe(1)
    await minute()
    expect(rereads()).toBe(2)
  })

  // Fails without: the read after a write that supersedes the one sent before the press; the row would go back to what
  // it was.
  it('is not undone by a read that was sent before the press and comes back after it', async () => {
    await opened()
    const late = held(get)
    await minute()
    get.mockResolvedValue(moved(ON, { mode: 'off', given: 'off' }))
    await press(TURN_OFF)
    expect(words(row(ON))).toContain('Off')

    await late(triggersReadOf())
    expect(words(row(ON))).toContain('Off')
  })

  it('answered as stale is an alert that names the flow and has the focus, and the list is read again', async () => {
    await opened()
    put.mockRejectedValueOnce(new ApiError(409, null, {}))
    get.mockResolvedValue(moved(ON, { mode: 'trial' }))
    await press(TURN_OFF)

    expect(words(alertOf())).toBe(`Order follow-up: ${STALE}`)
    expect(document.activeElement).toBe(alertOf())
    expect(rereads()).toBe(1)
    expect(words(row(ON))).toContain('Watching only')
    expect(statuses()).toEqual([])

    await press(TURN_OFF)
    expect(put).toHaveBeenLastCalledWith('flows/order-follow-up/trigger', { mode: 'off', stamp: 'b' })
    expect(alertOf()).toBeNull()
  })

  // Fails without: the name taken at the press; the row it was read from is gone when the alert is said.
  it('names the flow in the alert also when its trigger has gone', async () => {
    await opened()
    put.mockRejectedValueOnce(new ApiError(409, null, {}))
    get.mockResolvedValue(without(ON))
    await press(TURN_OFF)

    expect(row(ON)).toBeNull()
    expect(words(alertOf())).toBe(`Order follow-up: ${STALE}`)
    expect(document.activeElement).toBe(alertOf())
  })

  // Fails without: the list read again after a refusal, or no answer at all, for the write may have been made; the row
  // would say for a minute what is not so. A session that has ended reads nothing.
  it.each([
    ['422', new ApiError(422, null, { message: FIELDS }), FIELDS, 1],
    ['403', new ApiError(403), 'You may not set this trigger.', 1],
    ['500', new ApiError(500), 'The trigger could not be set.', 1],
    ['no answer', new TypeError('Failed to fetch'), 'The trigger could not be set.', 1],
    ['401', new ApiError(401), 'Your session has ended: reload the page to save.', 0],
  ])('refused with %s says why at once, reads again, and goes on reading by the minute', async (_, error, why, reads) => {
    await opened()
    put.mockRejectedValueOnce(error)
    const came = held(get)
    await press(TURN_OFF)
    expect(words(alertOf())).toBe(`Order follow-up: ${why}`)
    expect(document.activeElement).toBe(alertOf())
    expect(rereads()).toBe(reads)

    await came(moved(ON, { mode: 'trial', given: 'trial' }))
    expect(words(row(ON))).toContain(reads === 1 ? 'Watching only' : 'On')
    expect(document.activeElement).toBe(alertOf())
    await minute()
    expect(rereads()).toBe(reads + 1)
  })

  // Fails without: the mode asked of the list as it is read after the refusal; the page would say that a trigger it
  // shows as set could not be set.
  it.each([
    [TURN_OFF, 'off', 'The trigger of Order follow-up is off.', WATCH],
    [WATCH, 'trial', 'The trigger of Order follow-up watches only.', 'Turn on the trigger of Order follow-up'],
  ] as const)('%s ends as done where the read after a refusal has the row in the mode pressed', async (name, mode, sentence, first) => {
    await opened()
    put.mockRejectedValueOnce(new TypeError('Failed to fetch'))
    const came = held(get)
    await press(name)
    expect(document.activeElement).toBe(alertOf())

    await came(moved(ON, { mode, given: mode }))
    expect(alertOf()).toBeNull()
    expect(statuses()).toEqual([sentence])
    expect(focused()).toBe(first)
  })

  // Fails without: a stale refusal kept apart; another person's press of the same mode would be said as this one.
  it('answered as stale keeps its alert where the read has the row in the mode pressed', async () => {
    await opened()
    put.mockRejectedValueOnce(new ApiError(409, null, {}))
    get.mockResolvedValue(moved(ON, { mode: 'off', given: 'off' }))
    await press(TURN_OFF)

    expect(words(alertOf())).toBe(`Order follow-up: ${STALE}`)
    expect(statuses()).toEqual([])
  })

  // Fails without: the focus kept by the read after a refusal too, once the refusal has been shown and the reader has
  // gone on.
  it('keeps the focus of a reader who goes on from a refusal before the list is read again', async () => {
    await opened()
    put.mockRejectedValueOnce(new ApiError(500))
    const came = held(get)
    await press(TURN_OFF)
    buttonOf(TURN_ON).focus()
    await came(moved(WATCHES, { mode: 'on', given: 'on' }))

    expect(document.activeElement).toBe(row(WATCHES).querySelector('a'))
  })

  // Fails without: the focus left alone while the write is on its way; a read that takes the pressed button away would
  // move it, and it would be taken for a reader who has gone on.
  it.each([
    ['refused as stale', new ApiError(409, null, {}), `Order follow-up: ${STALE}`],
    ['done', {}, WATCH],
  ])('%s places the focus though a read takes the pressed button away meanwhile', async (_, answer, to) => {
    await opened()
    const late = held(get)
    await minute()
    const wrote = held(put)
    await press(TURN_OFF)
    get.mockResolvedValue(moved(ON, { mode: 'off', given: 'off' }))
    await late(moved(ON, { mode: 'off', given: 'off' }))
    expect(words(row(ON))).toContain('Off')

    await wrote(answer)
    expect(focused()).toBe(to)
  })

  // Fails without: the list, and then the heading, given the focus of a row that is gone.
  it('goes to the list when the row has gone, and to the heading when no row is left', async () => {
    await opened()
    get.mockResolvedValue(without(ON))
    await press(TURN_OFF)
    expect(document.activeElement).toBe(list())

    get.mockResolvedValue(triggersReadOf({ flows: [] }))
    await press('Turn off the trigger of Paid thanks')
    expect(statuses()).toEqual(['The trigger of Paid thanks is off.'])
    expect(document.activeElement).toBe(root.querySelector('h1'))
  })

  // Fails without: the look at where the focus is; a person who went on would be taken back to the row.
  it('leaves the focus where the reader has gone meanwhile', async () => {
    await opened()
    const wrote = held(put)
    await press(TURN_OFF)
    const link = row(WATCHES).querySelector('a')!
    link.focus()
    await wrote({})

    expect(statuses()).toEqual(['The trigger of Order follow-up is off.'])
    expect(document.activeElement).toBe(link)
  })

  // Fails without: the list's own box counted as a focus that fell: it takes it when a width hides the button that was
  // pressed.
  // Fails without: the button asked whether it is still drawn; a press on the list's words gives the list the focus
  // too.
  it.each([
    ['goes to the row when the list itself has the focus, for a width hid the button that was pressed', [], WATCH],
    ['stays on the list when the reader pressed its words, with the button still there', [new DOMRect(0, 0, 80, 32)], 'The triggers'],
  ])('%s', async (_, drawn, to) => {
    await opened()
    buttonOf(TURN_OFF).getClientRects = () => drawn as unknown as DOMRectList
    const wrote = held(put)
    await press(TURN_OFF)
    list()!.focus()
    await wrote({})

    expect(focused()).toBe(to)
  })
})

describe('Triggers: Turn on', () => {
  it('asks first with the flow in the heading, and Cancel sends nothing and gives the focus back', async () => {
    await opened()
    await press(TURN_ON)
    expect(words(dialog()?.querySelector('h2'))).toBe('Turn the trigger of Paid thanks on?')
    expect(words(dialog())).toContain('From now on each time the application raises order-paid, a run of this flow starts, and a run may spend.')
    expect(words(dialog())).not.toContain(QUEUE)

    await press('Cancel')
    expect([dialog(), put.mock.calls.length, focused()]).toEqual([null, 0, TURN_ON])
  })

  // Fails without: the read's sentence handed to the question; a run that cannot start would be promised.
  it('says in the question why this host cannot start a run', async () => {
    await opened(triggersReadOf({ queue: QUEUE }))
    await press(TURN_ON)

    expect(words(dialog()?.querySelector('p'))).toMatch(new RegExp(`${QUEUE.replace(/[.]/g, '\\.')}$`))
  })

  // Fails without: the scheduler's part of the row handed to the question; a trigger that gathers would be turned on
  // with no word that nothing asks for its runs.
  it('says last in the question that nothing asks for the runs of a trigger that gathers', async () => {
    await opened(moved(WATCHES, { scheduler: schedulerOf({ ran_at: null }) }))
    await press(TURN_ON)

    expect(words(dialog()?.querySelector('p'))).toMatch(/Nothing asks for these runs: php artisan plexus:schedule has not run on this host yet\.$/)
  })

  it('sends it once the question is answered, reads again once, says so and goes to the row', async () => {
    await opened()
    await press(TURN_ON)
    get.mockResolvedValue(moved(WATCHES, { mode: 'on', given: 'on' }))
    await answerYes()

    expect(put.mock.calls).toEqual([['flows/paid-thanks/trigger', { mode: 'on', stamp: stampOf(WATCHES) }]])
    expect([dialog(), rereads()]).toEqual([null, 1])
    expect(statuses()).toEqual(['The trigger of Paid thanks is on.'])
    expect(focused()).toBe('Have the trigger of Paid thanks watch only')
  })

  // Fails without: the stamp taken at the press, and a question kept while it is open though a read has taken the
  // right away.
  it('is sent from the row it was asked over, though a read that was on its way has moved or taken it', async () => {
    await opened()
    const late = held(get)
    await minute()
    await press(TURN_ON)
    await late({ ...moved(WATCHES, { mode: 'off' }), can: { trigger: false } })
    expect(words(row(WATCHES))).toContain('Off')

    put.mockRejectedValueOnce(new ApiError(409, null, {}))
    await answerYes()
    expect(put.mock.calls).toEqual([['flows/paid-thanks/trigger', { mode: 'on', stamp: stampOf(WATCHES) }]])
    expect(dialog()).toBeNull()
    expect(words(alertOf())).toBe(`Paid thanks: ${STALE}`)
    expect(document.activeElement).toBe(alertOf())
    expect(rereads()).toBe(2)
  })

  // Fails without: the list read again behind the question, which then says why, and the focus and the reads left as
  // before the press when it is closed. On a trigger that is off the first button of the row is not the one pressed.
  it.each([
    ['422', new ApiError(422, null, { message: FIELDS }), FIELDS],
    ['no answer', new TypeError('Failed to fetch'), 'The trigger could not be set.'],
  ])('refused with %s stays in the question once the list is read again, and Cancel goes back to its button', async (_, error, why) => {
    const name = 'Turn on the trigger of Invoice sent'
    await opened()
    await press(name)
    put.mockRejectedValueOnce(error)
    await answerYes()
    expect(words(dialog()?.querySelector('[role="alert"]'))).toBe(why)
    expect(document.activeElement).toBe(dialog()?.querySelector('[role="alert"]'))
    expect(rereads()).toBe(1)
    await vi.advanceTimersByTimeAsync(300_000)
    expect(rereads()).toBe(1)

    await press('Cancel')
    expect([dialog(), focused(), rereads()]).toEqual([null, name, 2])
    await minute()
    expect(rereads()).toBe(3)
  })

  // Fails without: the mode asked of the list as it is read after the refusal; the question would say that a trigger
  // which starts runs could not be turned on.
  it('ends the question as done where the read after a refusal has the trigger on, and says nothing of a refusal before', async () => {
    await opened()
    await press(TURN_ON)
    put.mockRejectedValueOnce(new TypeError('Failed to fetch'))
    const came = held(get)
    await answerYes()
    expect(words(dialog()?.querySelector('[role="alert"]'))).toBe('')
    expect(buttonOf('Cancel').getAttribute('aria-disabled')).toBe('true')

    await came(moved(WATCHES, { mode: 'on', given: 'on' }))
    expect([dialog(), alertOf(), rereads()]).toEqual([null, null, 1])
    expect(statuses()).toEqual(['The trigger of Paid thanks is on.'])
    expect(focused()).toBe('Have the trigger of Paid thanks watch only')
  })

  // Fails without: the row of the flow asked first; the list would take the focus though the row is there.
  it('cancelled goes to the name of its flow when a read has taken its button away', async () => {
    await opened()
    const late = held(get)
    await minute()
    await press(TURN_ON)
    get.mockResolvedValue(moved(WATCHES, { mode: 'on', given: 'on' }))
    await late(moved(WATCHES, { mode: 'on', given: 'on' }))
    await press('Cancel')

    expect(document.activeElement).toBe(row(WATCHES).querySelector('a'))
  })

  // Fails without: the flow's name kept with the refusal it is of; the question of another flow would take it over.
  it('leaves an earlier refusal with the flow it is of', async () => {
    await opened()
    put.mockRejectedValueOnce(new ApiError(409, null, {}))
    await press(TURN_OFF)
    await press(TURN_ON)
    // The right taken away has the page drawn anew, and the alert with it.
    get.mockResolvedValue(triggersReadOf({ can: { trigger: false } }))
    await press('Cancel')
    expect(rereads()).toBe(2)

    expect(words(alertOf())).toBe(`Order follow-up: ${STALE}`)
  })
})

describe('Triggers: flows of one name', () => {
  // Fails without: the slug beside a name that two flows share; which of them was set, or refused, could not be told.
  it('are told apart by their slugs wherever a name is heard or said, and a name of its own stays alone', async () => {
    const twins = ['order-follow-up', 'paid-thanks', 'product-changed']
    const named = (read: TriggersRead): TriggersRead => ({ ...read, flows: read.flows.map((flow) => (twins.includes(flow.slug) ? { ...flow, name: 'Orders' } : flow)) })
    await opened(named(triggersReadOf()))
    expect([...root.querySelectorAll('tbody tr')].map((one) => words(one.querySelector('a')))).toEqual([
      'Orders (order-follow-up)', 'Orders (paid-thanks)', 'Paid order thanks', 'Invoice sent', 'Orders (product-changed)',
    ])
    expect(buttonOf('Actions for the trigger of Orders (order-follow-up)')).toBeDefined()
    expect(row('product-changed').querySelector('[aria-label]')?.getAttribute('aria-label')).toBe('Open the flow Orders (product-changed)')

    put.mockRejectedValueOnce(new ApiError(409, null, {}))
    await press('Turn off the trigger of Orders (order-follow-up)')
    expect(words(alertOf())).toBe(`Orders (order-follow-up): ${STALE}`)

    await press('Turn on the trigger of Orders (paid-thanks)')
    expect(words(dialog()?.querySelector('h2'))).toBe('Turn the trigger of Orders (paid-thanks) on?')
    await answerYes()
    expect(statuses()).toEqual(['The trigger of Orders (paid-thanks) is on.'])
  })
})

describe("Triggers: the minute's read", () => {
  // Fails without: the poll that only a tab in sight keeps; a hidden one would read on, and one shown again would wait.
  it('is not made while the tab is hidden, and is made at once when it is shown again', async () => {
    const show = (state: 'hidden' | 'visible') => {
      Object.defineProperty(document, 'visibilityState', { value: state, configurable: true })
      document.dispatchEvent(new Event('visibilitychange'))

      return settled()
    }

    try {
      await opened()
      await show('hidden')
      await vi.advanceTimersByTimeAsync(120_000)
      expect(rereads()).toBe(0)

      await show('visible')
      expect(rereads()).toBe(1)
    } finally {
      Reflect.deleteProperty(document, 'visibilityState')
    }
  })

  it('is not made while the question is open, and is made once it closes', async () => {
    await opened()
    await press(TURN_ON)
    await vi.advanceTimersByTimeAsync(300_000)
    expect(rereads()).toBe(0)

    await press('Cancel')
    expect(rereads()).toBe(1)
    await minute()
    expect(rereads()).toBe(2)
  })

  // Fails without: the open menu of a row counted with the question; its row would change under the hand.
  it("is not made while a row's menu is open, and is made once it closes", async () => {
    await opened()
    await press(MENU)
    expect(menu()).not.toBeNull()
    await vi.advanceTimersByTimeAsync(300_000)
    expect(rereads()).toBe(0)

    await press(MENU)
    expect(menu()).toBeNull()
    expect(rereads()).toBe(1)
    expect(focused()).toBe(MENU)
  })

  // Fails without: the read that a closing menu owes left out over a write that its choice began.
  it('is not made beside a write chosen from the menu, which is followed by its own alone', async () => {
    await opened()
    const choose = async () => {
      await press(MENU)
      document.querySelectorAll<HTMLElement>('[role="menuitem"]')[1]!.click()
      await settled()
    }
    const wrote = held(put)
    await choose()
    expect([put.mock.calls[0], rereads()]).toEqual([['flows/order-follow-up/trigger', { mode: 'off', stamp: stampOf(ON) }], 0])
    await wrote({})
    expect(rereads()).toBe(1)

    put.mockRejectedValueOnce(new ApiError(422, null, { message: FIELDS }))
    await choose()
    expect([words(alertOf()), rereads()]).toEqual([`Order follow-up: ${FIELDS}`, 2])
  })

  // Fails without: the guard of the list; the keyboard would start at the top of the page again.
  it('leaves the focus on its button while the row keeps it, and gives it to the list when the row is gone', async () => {
    await opened()
    buttonOf(TURN_OFF).focus()
    get.mockResolvedValue(triggersReadOf({ flows: [FLOWS[1]!, FLOWS[0]!] }))
    await minute()
    expect(rereads()).toBe(1)
    expect(focused()).toBe(TURN_OFF)

    get.mockResolvedValue(without(ON))
    await minute()
    expect(document.activeElement).toBe(list())
  })

  // Fails without: the link of the row, which sends nothing, given the focus of a button that a read takes away; a key
  // pressed for that button would set another mode.
  it.each([
    [ON, TURN_OFF, 'off', 'Order follow-up'],
    [WATCHES, TURN_ON, 'on', 'Paid thanks'],
  ] as const)('goes to the name of %s when the read takes away the button that had it', async (slug, button, mode, name) => {
    await opened()
    buttonOf(button).focus()
    get.mockResolvedValue(moved(slug, { mode, given: mode }))
    await minute()

    expect(document.activeElement).toBe(row(slug).querySelector('a'))
    expect(focused()).toBe(name)
  })

  // Fails without: the focus placed with no scroll; one who has scrolled away would be pulled back.
  it('scrolls to nothing when a read takes a button or its whole row away', async () => {
    await opened()

    for (const [button, answer, to] of [
      [TURN_ON, moved(WATCHES, { mode: 'on', given: 'on' }), () => row(WATCHES).querySelector('a')],
      [TURN_OFF, without(ON), list],
    ] as const) {
      buttonOf(button).focus()
      const focus = vi.spyOn(HTMLElement.prototype, 'focus')
      get.mockResolvedValue(answer)
      await minute()

      expect(document.activeElement).toBe(to())
      expect(focus.mock.calls).toEqual([[{ preventScroll: true }]])
      focus.mockRestore()
    }
  })

  it('takes the focus from nobody who is elsewhere', async () => {
    await opened()
    get.mockResolvedValue(without(ON))
    await minute()

    expect(row(ON)).toBeNull()
    expect(document.activeElement).toBe(document.body)
  })
})
