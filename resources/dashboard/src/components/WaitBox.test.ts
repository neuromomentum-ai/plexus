import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { h, nextTick, reactive, ref } from 'vue'
import WaitBox from './WaitBox.vue'
import { NO_NOTE, NOTE_TOO_LONG, WAIT, type Refusal } from '../runs/waits'
import type { CalledRun, RunWait } from '../types'
import { configuredAt, describing, LinkStub, mountsApps, stubResizes, type, words } from '../testing'

const SHOWN =
  'Runs can now wait for a person. Plexus 0.4.0 adds an approval node: a flow stops, shows what it drafted, and goes on when someone answers yes or no. A no sends the draft back with a note that says what should change.'
const LATE = 'The run should have gone on 7 minutes ago. Check that php artisan plexus:schedule runs every minute and that a queue worker plays the queue.'

const wait = (change: Partial<RunWait> = {}): RunWait => ({
  id: 7, node_id: 'review', kind: 'person', round: 2, rounds: 3, question: 'Publish this?', shown: SHOWN, due_at: '2026-12-13T14:20:00Z',
  answer: null, note: null, answered_by: null, answered_at: null, resumed_at: null, step: 6, waiting_since: '2026-12-10T07:00:41Z', run: null, ...change,
})

const CALLED: CalledRun = { id: 5411, stored: true, flow: { slug: 'customer-note', name: 'Customer note' }, version: 2, status: 'waiting', failure: null, duration_ms: null, cost_usd: null, wait: { kind: 'person', due_at: null } }

/** A wait for the run that the node called; `due_at` is the moment it began. */
const forRun = (run: Partial<CalledRun> = {}): RunWait =>
  wait({ node_id: 'check', kind: 'run', round: 1, rounds: null, question: null, shown: null, due_at: '2026-12-11T09:00:00Z', step: 2, run: { ...CALLED, ...run } })

const ANSWERED = { answer: 'yes', note: 'Good. Publish.', answered_by: 'gediminas', answered_at: '2026-12-11T09:12:00Z' }

interface Drawn {
  wait: RunWait
  approve: boolean
  late: string | null
  gone: boolean
  awaitedBy: number | null
  goOn: boolean
}

beforeEach(() => {
  vi.useFakeTimers({ toFake: ['setTimeout', 'clearTimeout'] })
  configuredAt()
})

afterEach(() => {
  vi.unstubAllGlobals()
  vi.useRealTimers()
})

const { mount, unmount } = mountsApps()

/**
 * The box in the page, keyed by its wait; `state` is what the page gives it, changed as a read changes it, and `heard`
 * what the page is told.
 */
function draw(given: Partial<Drawn> = {}) {
  const state = reactive<Drawn>({ wait: wait(), approve: true, late: null, gone: false, awaitedBy: null, goOn: false, ...given })
  const heard: [string, unknown?][] = []
  const { root } = mount({
    render: () =>
      state.gone
        ? null
        : h(WaitBox, {
            key: state.wait.id,
            runId: 2048,
            wait: state.wait,
            approve: state.approve,
            late: state.late,
            goOn: state.goOn,
            awaitedBy: state.awaitedBy,
            now: Date.parse('2026-12-11T10:00:00Z'),
            settled: (runId: number, refusal: Refusal | null) => heard.push(['settled', [runId, refusal]]),
            onPressed: () => heard.push(['pressed']),
            onGone: () => heard.push(['gone']),
          }),
  }, { before: (app) => app.component('RouterLink', LinkStub) })

  return { root, state, heard }
}

/** The buttons of the wait itself; those of the viewer stand in the region of the text. */
const own = (root: HTMLElement): HTMLButtonElement[] => [...root.querySelectorAll('button')].filter((one) => one.closest('[role="region"]') === null)
const buttons = (root: HTMLElement): string[] => own(root).map(words)
const button = (root: HTMLElement, word: string): HTMLButtonElement => [...root.querySelectorAll('button')].find((one) => words(one) === word)!
const field = (root: HTMLElement): HTMLTextAreaElement => root.querySelector('textarea')!
const typeInBox = (root: HTMLElement, text: string): Promise<void> => type(field(root), text)

/** Each of `parts` stands in the box, after the one before it. */
function inOrder(root: HTMLElement, parts: string[]): void {
  let from = 0

  for (const part of parts) {
    const at = words(root).indexOf(part, from)
    expect(at, part).toBeGreaterThanOrEqual(from)
    from = at + part.length
  }
}

/** A click at once, the button holding the focus. */
async function click(root: HTMLElement, word: string): Promise<void> {
  button(root, word).focus()
  button(root, word).click()
  await flushed()
}

/** A press as a person makes it, once the box has stood still for a second. */
async function press(root: HTMLElement, word: string): Promise<void> {
  await passed(1000)
  await click(root, word)
}

/** The browser's own timer, which the tests' clock does not hold. */
const later = setTimeout
const flushed = () => new Promise((resolve) => later(resolve))

async function passed(ms: number): Promise<void> {
  vi.advanceTimersByTime(ms)
  await nextTick()
}

const off = (root: HTMLElement): [string, string | null][] => own(root).map((one) => [words(one), one.getAttribute('aria-disabled')])

function answers(status: number, body: unknown) {
  const fetchMock = vi.fn(async (_url: string, _init: RequestInit) => new Response(JSON.stringify(body), { status }))
  vi.stubGlobal('fetch', fetchMock)

  return fetchMock
}

/** A request held until `answer` is called. */
function held() {
  let answer: (response: Response) => void = () => undefined
  const fetchMock = vi.fn((_url: string, _init: RequestInit) => new Promise<Response>((resolve) => (answer = resolve)))
  vi.stubGlobal('fetch', fetchMock)

  return { fetchMock, answer: (status: number, body: unknown) => answer(new Response(JSON.stringify(body), { status })) }
}

const TAKEN = { run: {}, can: { approve: true } }
const STALE = { message: 'The wait was already answered yes by gediminas at 11 Dec 09:12.', answer: 'yes', by: 'gediminas', at: '2026-12-11T09:12:00Z' }

describe('WaitBox: the text a person reads', () => {
  // Fails without: the buttons of a wait resting again when the box of its text changes its height under them.
  it('rests its buttons anew when the text a person reads changes its height', async () => {
    localStorage.clear()
    const resized = stubResizes()
    const { root } = draw({ wait: wait({ shown: '{"draft": "Dear guest"}' }) })
    // The box is watched once it is drawn, and is heard of then.
    await flushed()

    await passed(1000)
    expect(button(root, 'Yes').getAttribute('aria-disabled')).toBeNull()

    await click(root, 'JSON')
    resized()
    await nextTick()

    expect(button(root, 'Yes').getAttribute('aria-disabled')).toBe('true')

    await passed(1000)
    expect(button(root, 'Yes').getAttribute('aria-disabled')).toBeNull()
  })

  // Fails without: the text a person is asked about read by its fields.
  it('reads a text that is JSON by its fields inside its region', () => {
    localStorage.clear()
    const { root } = draw({ wait: wait({ shown: '{"draft": "Dear guest"}' }) })
    const region = root.querySelector('[role="region"]')!

    expect(region.getAttribute('aria-label')).toBe('What the person reads')
    expect(words(region)).toContain('The text is JSON. Shown by its fields.')
    expect(words(region.querySelector('dd')!)).toBe('Dear guest')
  })

  // Fails without: a text a person approves held behind a button.
  it('shows a long text whole', () => {
    const lines = Array.from({ length: 26 }, (_, at) => `line ${at + 1}`).join('\n')
    const { root } = draw({ wait: wait({ shown: lines }) })

    expect(words(root)).toContain('line 26')
    expect(words(root)).not.toContain('Show all')
  })
})

describe('WaitBox: a JSON text a person is asked about', () => {
  // Fails without: a long text and a long list among the fields of a wait's JSON shown whole, with no "Show all".
  it('holds nothing back by its fields or as JSON', async () => {
    localStorage.clear()
    const shown = JSON.stringify({ outer: { body: 'b'.repeat(942), list: Array.from({ length: 51 }, (_, at) => `item ${at + 1}`) } })
    const { root } = draw({ wait: wait({ shown }) })
    const region = root.querySelector('[role="region"]')!

    expect(region.querySelectorAll('li')).toHaveLength(51)
    expect(words(region)).not.toContain('Show all')
    expect(region.querySelector('[class*="line-clamp"]')).toBeNull()

    await click(root, 'JSON')

    expect(words(region)).toContain('item 51')
    expect(words(region)).not.toContain('Show all')
  })
})

describe('WaitBox: what it draws', () => {
  // Fails without: the question, the text, the note, the two answers and the stop, in the order a person reads them.
  it('draws a person\'s open wait', () => {
    const { root } = draw()

    inOrder(root, [
      'Waiting for a person', 'until 13 Dec, 14:20 (2 days left)', 'Publish this?', SHOWN, 'Note',
      'A no needs a note that says what should change. A yes may have one.', 'Yes', 'No', 'Round 2 of 4',
      'Stop this run', 'Stopping ends the run as failed. It asks once before it stops.',
    ])
    expect(words(document.getElementById(root.querySelector('section')!.getAttribute('aria-labelledby')!))).toBe('Waiting for a person')
    expect(words(document.getElementById(field(root).getAttribute('aria-describedby')!))).toBe(WAIT.noteHelp)
    expect((root.querySelector('label') as HTMLLabelElement).control).toBe(field(root))
    expect(button(root, 'Yes').classList.contains('primary-action')).toBe(true)
  })

  // Fails without: the reader's ability asked before a field or a button is drawn.
  it('draws the text, the line and no control without the ability', () => {
    const { root } = draw({ approve: false, late: LATE })

    expect(root.querySelector('textarea')).toBeNull()
    expect(buttons(root)).toEqual([])
    inOrder(root, [LATE, 'Publish this?', SHOWN, WAIT.cannot, 'Round 2 of 4'])
  })

  // Fails without: a scrolling region a keyboard reaches, and text that breaks anywhere, for the long texts a run holds.
  it('keeps a long text inside its region', () => {
    const { root } = draw({ wait: wait({ shown: `${'w'.repeat(300)} ${'a draft '.repeat(2500)}` }) })
    const region = root.querySelector('[role="region"]')!

    expect(region.getAttribute('aria-label')).toBe('What the person reads')
    expect(region.getAttribute('tabindex')).toBe('0')
    expect([...region.classList]).toEqual(expect.arrayContaining(['max-h-[480px]', 'overflow-y-auto', '[overflow-wrap:anywhere]']))
  })

  // Fails without: the box of a time, which asks nothing of anyone and can only be stopped.
  it('draws a time with the stop alone, or the line without the ability', async () => {
    const { root, state } = draw({ wait: wait({ kind: 'time', question: null, shown: null, rounds: null }) })

    inOrder(root, ['Waiting until 13 Dec, 14:20.', '(in 2 days)', 'Stop this run'])
    expect(buttons(root)).toEqual(['Stop this run'])
    expect(root.querySelector('textarea')).toBeNull()

    state.approve = false
    await nextTick()
    expect(buttons(root)).toEqual([])
    expect(words(root)).toContain('You can read this, but only someone allowed to approve can stop it.')
  })

  // Fails without: an answer shown as kept while the run has not gone on, with no way to answer again.
  it('draws an answer given while the run still waits', () => {
    const { root } = draw({ wait: wait(ANSWERED) })

    inOrder(root, ['Publish this?', 'Answered yes by gediminas, 11 Dec 09:12', '"Good. Publish."', 'The run goes on within a minute.', 'Stop this run'])
    expect(buttons(root)).toEqual(['Stop this run'])
    expect(root.querySelector('textarea')).toBeNull()
  })

  // Fails without: a check beside a yes alone: a no has the cross of its button, and what nobody answered the ring of a wait.
  it.each([
    ['yes', 'M3 8.5l3.2 3.2L13 4.8'],
    ['no', 'M4 4l8 8M12 4l-8 8'],
    ['none', 'M5.6 4.9v4.2M8.4 4.9v4.2'],
    ['passed', 'M5.6 4.9v4.2M8.4 4.9v4.2'],
  ])('marks a wait closed by %s', (answer, path) => {
    const { root } = draw({ wait: wait({ ...ANSWERED, answer }) })

    expect([...root.querySelectorAll('h2 path')].map((one) => one.getAttribute('d'))).toEqual([path])
  })

  // Fails without: the item of a loop the run waits in, whatever it waits for and once it is answered.
  it.each<[string, RunWait, string]>([
    ['a person', wait(), 'Publish this?'],
    ['a run', forRun(), 'Run 5411'],
    ['nothing more', wait(ANSWERED), 'The run goes on within a minute.'],
  ])('names the item of a run that waits for %s', (_, waits, next) => {
    inOrder(draw({ wait: { ...waits, item: { loop: 'each_item', number: 3, of: 12 } } }).root, ['At item 3 of 12 of the loop each_item.', next])
  })

  // Fails without: the late line in place of a promise that the run goes on within a minute.
  it('draws the late line of an answered run in place of the words that it goes on', () => {
    const { root } = draw({ wait: wait(ANSWERED), late: LATE })

    inOrder(root, ['Answered yes by gediminas, 11 Dec 09:12', LATE, 'Stop this run'])
    expect(words(root)).not.toContain(WAIT.goesOn)
  })

  // Fails without: a late run that can still be answered and stopped from its page when the tick is down.
  it('draws the late line above a box that can still be answered and stopped', () => {
    const { root } = draw({ wait: wait({ due_at: '2026-12-11T07:00:00Z' }), late: LATE })

    inOrder(root, ['until 11 Dec, 07:00', LATE, 'Publish this?', 'Note', 'Yes', 'No', 'Stop this run'])
    expect(words(root)).not.toContain('left)')
    expect(words(root.querySelector('.font-mono'))).toBe('php artisan plexus:schedule')
  })

  // Fails without: the stop offered only while the server takes one: not for a run stopped already, nor one a job has taken on.
  it('offers no stop of a run stopped already or taken on, nor to one without the ability', async () => {
    const { root, state } = draw({ wait: wait({ ...ANSWERED, answer: 'stopped' }) })
    expect(buttons(root)).toEqual([])
    expect(words(root)).not.toContain(WAIT.goesOn)

    state.wait = wait({ ...ANSWERED, resumed_at: '2026-12-11T09:12:05Z' })
    await nextTick()
    expect(buttons(root)).toEqual([])

    state.wait = wait(ANSWERED)
    state.approve = false
    await nextTick()
    expect(buttons(root)).toEqual([])
  })
})

describe('WaitBox: an answer', () => {
  // Fails without: the answer and its note sent to the wait shown, and the page told once.
  it('sends a yes with its note and tells the page', async () => {
    const fetchMock = answers(200, TAKEN)
    const { root, heard } = draw()
    await typeInBox(root, 'Fine.')
    await press(root, 'Yes')

    const [url, init] = fetchMock.mock.calls[0]!
    expect(url).toMatch(/\/api\/waits\/7\/answer$/)
    expect([init.method, init.body]).toEqual(['POST', '{"answer":"yes","note":"Fine."}'])
    expect(fetchMock).toHaveBeenCalledTimes(1)
    expect(heard).toEqual([['pressed'], ['settled', [2048, null]]])
  })

  // Fails without: the note sent held against the one stored, when another person gave the same answer first.
  it.each<[string, string, Partial<RunWait>, string | null]>([
    ['was dropped', 'Lead with what changed.', ANSWERED, 'The wait was already answered yes by gediminas. Your note was not kept.'],
    ['was dropped for a wait without one', 'Fine.', { ...ANSWERED, note: null }, 'The wait was already answered yes by gediminas. Your note was not kept.'],
    ['was kept, trimmed', ' Good. Publish.\n', ANSWERED, null],
    ['was never sent', ' ', ANSWERED, null],
  ])('tells the page of a yes whose note %s', async (_, typed, stored, sentence) => {
    answers(200, { run: { waits: [wait({ id: 5, round: 1, answer: 'no', note: 'Shorter.', answered_by: 'ada' }), wait(stored)] }, can: { approve: true } })
    const { root, heard } = draw()
    await typeInBox(root, typed)
    await press(root, 'Yes')

    expect(heard).toEqual([['pressed'], ['settled', [2048, sentence === null ? null : { sentence, readAgain: true, kept: false }]]])
  })

  // Fails without: a press refused before it is sent, at the field, where the focus goes.
  it('refuses a no without a note and a note too long, and sends nothing', async () => {
    const fetchMock = answers(200, TAKEN)
    const { root, heard } = draw()
    await press(root, 'No')

    expect(words(root.querySelector('[role="alert"]'))).toBe(NO_NOTE)
    expect(field(root).getAttribute('aria-invalid')).toBe('true')
    expect(field(root).getAttribute('aria-describedby')!.split(' ').map((id) => words(document.getElementById(id)))).toEqual([NO_NOTE, WAIT.noteHelp])
    expect(document.activeElement).toBe(field(root))

    await typeInBox(root, 'a'.repeat(2001))
    await press(root, 'Yes')
    expect(words(root.querySelector('[role="alert"]'))).toBe(NOTE_TOO_LONG)
    expect(fetchMock).not.toHaveBeenCalled()
    expect(heard).toEqual([['pressed'], ['pressed']])
  })

  // Fails without: one flag over every button, so that a second press, of the same or another, is never sent.
  it('sends nothing more while a press is on its way, nor until the page has read the run again', async () => {
    const { fetchMock, answer } = held()
    const { root, state } = draw()
    await typeInBox(root, 'Shorter.')
    await press(root, 'Yes')

    expect(off(root)).toEqual([['Yes', 'true'], ['No', 'true'], ['Stop this run', 'true']])
    expect(field(root).readOnly).toBe(true)
    await press(root, 'Yes')
    await press(root, 'No')
    await press(root, 'Stop this run')
    expect(fetchMock).toHaveBeenCalledTimes(1)
    expect(buttons(root)).toContain('Yes')

    // A read of the same wait that comes before the press is answered brings no button back.
    state.wait = wait()
    await nextTick()
    await press(root, 'No')
    expect(fetchMock).toHaveBeenCalledTimes(1)
    expect(field(root).readOnly).toBe(true)

    answer(200, TAKEN)
    await flushed()
    await press(root, 'No')
    expect(fetchMock).toHaveBeenCalledTimes(1)

    state.wait = wait()
    await nextTick()
    expect(field(root).readOnly).toBe(false)
    await passed(1000)
    expect(button(root, 'No').getAttribute('aria-disabled')).toBeNull()
    await press(root, 'No')
    expect(fetchMock).toHaveBeenCalledTimes(2)
  })

  // Fails without: the server's refusal of a note said at the field that holds it, and the buttons back.
  it('says the sentence of a 422 under the field', async () => {
    answers(422, { message: NOTE_TOO_LONG })
    const { root, heard } = draw()
    await typeInBox(root, 'Fine.')
    await press(root, 'Yes')

    expect(words(root.querySelector('[role="alert"]'))).toBe(NOTE_TOO_LONG)
    expect(document.activeElement).toBe(field(root))
    await passed(1000)
    expect(button(root, 'Yes').getAttribute('aria-disabled')).toBeNull()
    expect(heard).toEqual([['pressed']])
  })

  // Fails without: a refused press handed to the page, which outlives the box, and not shown as a fault of the field.
  it.each([
    [409, STALE, { sentence: STALE.message, readAgain: true, kept: true }, 'true'],
    [403, { message: 'Forbidden.' }, { sentence: WAIT.forbidden, readAgain: true, kept: false }, 'true'],
    [500, {}, { sentence: WAIT.noAnswer('answer'), readAgain: true, kept: false }, 'true'],
    [429, {}, { sentence: WAIT.notSent, readAgain: false, kept: false }, null],
  ])('hands a refusal of %i to the page and draws none', async (status, body, refusal, afterASecond) => {
    answers(status, body)
    const { root, heard } = draw()
    await press(root, 'Yes')

    expect(heard).toEqual([['pressed'], ['settled', [2048, refusal]]])
    expect(root.querySelector('[role="alert"]')).toBeNull()
    expect(button(root, 'Yes').getAttribute('aria-disabled')).toBe('true')
    await passed(1000)
    expect(button(root, 'Yes').getAttribute('aria-disabled')).toBe(afterASecond)
  })

  // Fails without: a request given up on, whose answer may have been kept, and a box that can be pressed no more.
  it('gives up on a server that never answers', async () => {
    vi.stubGlobal('fetch', vi.fn((_url: string, init: RequestInit) => new Promise((_, reject) => init.signal!.addEventListener('abort', () => reject(new DOMException('Aborted', 'AbortError'))))))
    const { root, heard } = draw()
    await press(root, 'Yes')
    vi.advanceTimersByTime(30_000)
    await flushed()

    expect(heard).toEqual([['pressed'], ['settled', [2048, { sentence: WAIT.noAnswer('answer'), readAgain: true, kept: false }]]])
  })
})

describe('WaitBox: a click meant for what stood there', () => {
  // Fails without: the first second after the box is drawn, when a click may have been meant for the round before.
  it('lets a press go in the first second, while a note can be typed, and says so on every button', async () => {
    const fetchMock = answers(200, TAKEN)
    const { root, state, heard } = draw()
    await passed(1000)
    state.wait = wait({ id: 9, round: 3 })
    await nextTick()
    await click(root, 'Yes')
    await passed(999)
    await click(root, 'Yes')

    expect(off(root)).toEqual([['Yes', 'true'], ['No', 'true'], ['Stop this run', 'true']])
    expect(field(root).readOnly).toBe(false)
    expect(fetchMock).not.toHaveBeenCalled()
    expect(heard).toEqual([])

    await passed(1)
    await click(root, 'Yes')
    expect(fetchMock.mock.calls[0]![0]).toMatch(/\/api\/waits\/9\/answer$/)
  })

  // Fails without: the second click of a double click on "Keep waiting" let go, when "No" is drawn under it with its note.
  it('lets go a press that comes with the buttons that the stop question moves', async () => {
    const fetchMock = answers(200, TAKEN)
    const { root } = draw()
    await typeInBox(root, 'Shorter.')
    await press(root, 'Stop this run')
    await click(root, 'Stop the run')
    expect(fetchMock).not.toHaveBeenCalled()

    await press(root, 'Keep waiting')
    await click(root, 'No')
    expect(fetchMock).not.toHaveBeenCalled()
    await press(root, 'No')
    expect(fetchMock).toHaveBeenCalledTimes(1)
  })

  // Fails without: a second of rest after each read that moves the buttons or brings them.
  it.each<[string, Partial<Drawn>, Partial<Drawn>, string]>([
    ['the late line comes', {}, { late: LATE }, 'Yes'],
    ['the late line goes', { late: LATE }, { late: null }, 'Yes'],
    ['the ability comes', { approve: false }, { approve: true }, 'Yes'],
    ['the answer comes', {}, { wait: wait(ANSWERED) }, 'Stop this run'],
  ])('lets a press go for a second after %s', async (_, before, change, word) => {
    const { root, state } = draw(before)
    await passed(1000)
    Object.assign(state, change)
    await nextTick()
    expect(button(root, word).getAttribute('aria-disabled')).toBe('true')

    await passed(1000)
    expect(button(root, word).getAttribute('aria-disabled')).toBeNull()
  })

  // Fails without: a second of rest when the tab is shown again, where the box may be of a question asked long ago.
  it('lets a press go for a second after the tab is shown again, the wait being as it was', async () => {
    const fetchMock = answers(200, TAKEN)
    const { root } = draw()
    await passed(1000)
    document.dispatchEvent(new Event('visibilitychange'))
    await nextTick()
    await click(root, 'Yes')
    expect(fetchMock).not.toHaveBeenCalled()
    expect(button(root, 'Yes').getAttribute('aria-disabled')).toBe('true')

    await press(root, 'Yes')
    expect(fetchMock).toHaveBeenCalledTimes(1)
  })

  // Fails without: a fault's line counted among what moves the buttons.
  it('lets a press go for a second after a fault is said above the buttons', async () => {
    const fetchMock = answers(200, TAKEN)
    const { root } = draw()
    await press(root, 'No')
    await click(root, 'Yes')
    expect(fetchMock).not.toHaveBeenCalled()
  })

  // Fails without: a second of rest once a press is refused or read again, when the page's alert above the box has moved its buttons.
  it('lets a press go for a second after a press is refused, and after the read that follows one', async () => {
    const refused = answers(429, {})
    const { root, state } = draw()
    await press(root, 'Yes')
    await click(root, 'Yes')
    expect(refused).toHaveBeenCalledTimes(1)

    const failed = answers(500, {})
    await press(root, 'Yes')
    await passed(1000)
    state.wait = wait()
    await nextTick()
    await click(root, 'Yes')
    expect(failed).toHaveBeenCalledTimes(1)
    await press(root, 'Yes')
    expect(failed).toHaveBeenCalledTimes(2)
  })
})

describe('WaitBox: a stop', () => {
  // Fails without: the stop asked about before it is sent, with a note of its own and the wait it was asked of.
  it('asks once before it stops, with a note of its own', async () => {
    const fetchMock = answers(200, TAKEN)
    const { root, heard } = draw()
    await typeInBox(root, 'Lead with what changed.')
    await press(root, 'Stop this run')

    const group = root.querySelector('[role="group"]')!
    const ask = document.getElementById(group.getAttribute('aria-labelledby')!)
    expect(words(ask)).toBe('Stop run 2048? It ends as failed and cannot go on.')
    expect(document.activeElement).toBe(ask)
    expect(buttons(root)).toEqual(['Stop the run', 'Keep waiting'])
    expect(field(root).value).toBe('')
    expect(fetchMock).not.toHaveBeenCalled()

    await press(root, 'Keep waiting')
    expect(buttons(root)).toEqual(['Yes', 'No', 'Stop this run'])
    expect(field(root).value).toBe('Lead with what changed.')
    expect(document.activeElement).toBe(button(root, 'Stop this run'))

    await press(root, 'Stop this run')
    await typeInBox(root, 'Not this week.')
    await press(root, 'Stop the run')
    const [url, init] = fetchMock.mock.calls[0]!
    expect(url).toMatch(/\/api\/runs\/2048\/stop$/)
    expect(init.body).toBe('{"wait":7,"note":"Not this week."}')
    expect(heard).toEqual([['pressed'], ['settled', [2048, null]]])
  })

  // Fails without: the question of an application that keeps what a stop needs for a going on.
  it('asks about a stop with the words that it can go on later', async () => {
    const { root } = draw({ goOn: true })
    await press(root, 'Stop this run')

    expect(words(root.querySelector('[role="group"] p'))).toBe('Stop run 2048? It ends as failed. You can let it go on later.')
  })

  // Fails without: the guard on the stop's own buttons, so that a stop that worked is not followed by a refusal of a second.
  it('sends one stop, and keeps its question open, while the first is on its way', async () => {
    const { fetchMock } = held()
    const { root } = draw()
    await press(root, 'Stop this run')
    await press(root, 'Stop the run')
    await press(root, 'Stop the run')
    await press(root, 'Keep waiting')

    expect(fetchMock).toHaveBeenCalledTimes(1)
    expect(off(root)).toEqual([['Stop the run', 'true'], ['Keep waiting', 'true']])
    expect(field(root).readOnly).toBe(true)
  })

  // Fails without: a note too long refused at the stop's own field before it is sent, and a blank one left out.
  it('refuses a note too long and sends a blank one as none', async () => {
    const fetchMock = answers(200, TAKEN)
    const { root } = draw()
    await press(root, 'Stop this run')
    await typeInBox(root, 'a'.repeat(2001))
    await press(root, 'Stop the run')
    expect(words(root.querySelector('[role="group"] [role="alert"]'))).toBe(NOTE_TOO_LONG)
    expect(document.activeElement).toBe(field(root))
    expect(fetchMock).not.toHaveBeenCalled()

    await typeInBox(root, ' ')
    await press(root, 'Stop the run')
    expect(fetchMock.mock.calls[0]![1].body).toBe('{"wait":7}')
  })

  // Fails without: the stop of an answered run, which keeps its answer and takes no note.
  it('stops an answered run with no note, saying that the answer is kept', async () => {
    const fetchMock = answers(200, TAKEN)
    const { root } = draw({ wait: wait(ANSWERED) })
    await press(root, 'Stop this run')

    expect(words(root.querySelector('[role="group"]'))).toContain(WAIT.answerKept)
    expect(root.querySelector('textarea')).toBeNull()
    await press(root, 'Stop the run')
    expect(fetchMock.mock.calls[0]![1].body).toBe('{"wait":7}')
  })

  // Fails without: the note sent with a stop held against what closed the wait, when another person answered first.
  it('tells the page of a stop whose note was dropped, and not of one typed for a wait since shown answered', async () => {
    answers(200, { run: { waits: [wait(ANSWERED)] }, can: { approve: true } })
    const { root, state, heard } = draw()
    await press(root, 'Stop this run')
    await typeInBox(root, 'Not this week.')
    await press(root, 'Stop the run')
    const sentence = 'The wait was already answered yes by gediminas. The run was stopped all the same. Your note was not kept.'
    expect(heard).toEqual([['pressed'], ['settled', [2048, { sentence, readAgain: true, kept: false }]]])

    state.wait = wait(ANSWERED)
    await nextTick()
    await press(root, 'Stop this run')
    await press(root, 'Stop the run')
    expect(heard.at(-1)).toEqual(['settled', [2048, null]])
  })

  // Fails without: the line of a kept answer left out where nobody answered.
  it('says nothing of a kept answer when the limit closed the wait', async () => {
    const { root } = draw({ wait: wait({ answer: 'none', answered_at: '2026-12-13T14:20:00Z' }) })
    await press(root, 'Stop this run')

    expect(buttons(root)).toEqual(['Stop the run', 'Keep waiting'])
    expect(words(root)).not.toContain(WAIT.answerKept)
  })

  // Fails without: a question and its note kept over the page's reads of the same wait, one every ten seconds.
  it('keeps its question open over a read that changes nothing', async () => {
    const { root, state } = draw()
    await press(root, 'Stop this run')
    await typeInBox(root, 'Not this week.')
    await passed(1000)
    state.wait = wait()
    await nextTick()

    expect(field(root).value).toBe('Not this week.')
    expect(off(root)).toEqual([['Stop the run', null], ['Keep waiting', null]])
  })

  // Fails without: a question asked of an open wait closed when an answer comes, so one press never stops what was answered since.
  it('closes its question when the wait is answered meanwhile, and keeps the focus in the box', async () => {
    const { root, state } = draw()
    await press(root, 'Stop this run')
    await typeInBox(root, 'Not this week.')
    field(root).focus()
    state.wait = wait(ANSWERED)
    await nextTick()

    expect(root.querySelector('[role="group"]')).toBeNull()
    expect(buttons(root)).toEqual(['Stop this run'])
    expect(document.activeElement).toBe(root.querySelector('h2'))
  })
})

describe('WaitBox: the next read', () => {
  // Fails without: the focus moved to the answer once it is drawn, its button being gone.
  it('moves the focus to the answer that the page read after a press', async () => {
    answers(200, TAKEN)
    const { root, state } = draw()
    await press(root, 'Yes')
    expect(document.activeElement).toBe(button(root, 'Yes'))

    state.wait = wait(ANSWERED)
    await nextTick()
    expect(words(document.activeElement)).toBe('Answered yes by gediminas, 11 Dec 09:12')
  })

  // Fails without: the same in a browser that gives a button pressed by mouse no focus, where the page's body has it.
  it('moves the focus to the answer also when the pressed button never had it', async () => {
    answers(200, TAKEN)
    const { root, state } = draw()
    await passed(1000)
    button(root, 'Yes').click()
    await flushed()
    expect(document.activeElement).toBe(document.body)

    state.wait = wait(ANSWERED)
    await nextTick()
    expect(words(document.activeElement)).toBe('Answered yes by gediminas, 11 Dec 09:12')
  })

  // Fails without: the focus left alone when it is elsewhere, as on the page's own alert.
  it('leaves a focus that is not in the box where it is', async () => {
    const { root, state } = draw()
    const elsewhere = document.createElement('button')
    document.body.append(elsewhere)
    elsewhere.focus()
    state.wait = wait(ANSWERED)
    await nextTick()

    expect(root.querySelector('h2')).not.toBeNull()
    expect(document.activeElement).toBe(elsewhere)
  })

  // Fails without: a note, a fault and an open question held by the box of their wait alone.
  it('starts anew with the next wait', async () => {
    const { root, state } = draw()
    await press(root, 'No')
    await typeInBox(root, 'Shorter.')
    await press(root, 'Stop this run')
    await typeInBox(root, 'Not this week.')
    state.wait = wait({ id: 9, round: 3 })
    await nextTick()

    expect(words(root)).toContain('Round 3 of 4')
    expect(buttons(root)).toEqual(['Yes', 'No', 'Stop this run'])
    expect(field(root).value).toBe('')
    expect(root.querySelector('[role="alert"]')).toBeNull()
    await press(root, 'Stop this run')
    expect(field(root).value).toBe('')
  })

  // Fails without: an answer heard by the page after the box has gone, when what it emits is dropped.
  it.each([
    ['a refusal', 409, STALE, { sentence: STALE.message, readAgain: true, kept: true }],
    ['a success', 200, TAKEN, null],
  ])('tells the page of %s that comes after it has gone', async (_, status, body, told) => {
    const { answer } = held()
    const { root, state, heard } = draw()
    await press(root, 'Yes')
    state.gone = true
    await nextTick()
    answer(status, body)
    await flushed()

    expect(heard).toEqual([['pressed'], ['gone'], ['settled', [2048, told]]])
  })

  // Fails without: a way for the page to put the focus on the box of the next round.
  it('takes the focus on its heading when the page gives it', () => {
    const box = ref<InstanceType<typeof WaitBox> | null>(null)
    mount({ render: () => h(WaitBox, { ref: box, runId: 2048, wait: wait(), approve: true, late: null, now: 0, settled: () => undefined }) })
    box.value!.focus()

    expect(words(document.activeElement)).toBe('Waiting for a person')
  })

  // Fails without: the page told that the focus went with the box; nothing is said when the focus was elsewhere.
  it('tells the page when it goes with the focus in it', async () => {
    const one = draw()
    field(one.root).focus()
    one.state.gone = true
    await nextTick()
    expect(one.heard).toEqual([['gone']])
    unmount()

    const other = draw()
    other.state.gone = true
    await nextTick()
    expect(other.heard).toEqual([])
  })
})

describe('WaitBox: a wait for a run that the node called', () => {
  // Fails without: the kind's heading, the awaited run and what it does, and the way to it, with no question, note, answer, day or round.
  it('leads to the awaited run and can only be stopped', () => {
    const { root } = draw({ wait: forRun() })

    expect(words(root)).toBe(
      'Waiting for a runRun 5411 of Customer note waits for a personThis run goes on when that run has ended.Open run 5411 Stop this runStopping ends the run as failed. It asks once before it stops.',
    )
    expect([...root.querySelectorAll('a')].map((link) => [words(link), link.getAttribute('href')])).toEqual([['Run 5411 of Customer note', '/runs/5411'], ['Open run 5411', '/runs/5411']])
    expect(buttons(root)).toEqual(['Stop this run'])
  })

  // Fails without: a run that is gone said by its number, with no way to a page that is not there.
  it('leads nowhere when the awaited run is no longer stored', () => {
    const { root } = draw({ wait: forRun({ stored: false, flow: null, version: null, status: null, wait: null }) })

    expect(words(root)).toContain('Run 5411 is no longer stored')
    expect(root.querySelector('a')).toBeNull()
  })

  // Fails without: the line of one who may not approve, in the box of this kind too.
  it('tells one who may not stop it', () => {
    const { root } = draw({ wait: forRun(), approve: false })

    inOrder(root, ['Open run 5411', WAIT.cannotStop])
    expect(buttons(root)).toEqual([])
  })

  // Fails without: the sentence that the awaited run is stopped too, read with the question, the awaited run still said above it.
  it('says before a stop that the awaited run is stopped too', async () => {
    const { root } = draw({ wait: forRun() })
    await press(root, 'Stop this run')

    inOrder(root, ['Open run 5411', 'Stop run 2048? It ends as failed and cannot go on.', 'Run 5411, which it waits for, is stopped too.', 'Note', 'Stop the run', 'Keep waiting'])
    expect(describing(root, root.querySelector('[role="group"]')!)).toBe('Run 5411, which it waits for, is stopped too.')
  })

  // Fails without: the sentence for a called run that was answered and that no job has taken on, which the server stops as well.
  it('says so of a run that was answered and does not go on yet', async () => {
    const { root } = draw({ wait: forRun({ wait: null, answer: 'yes' }) })
    await press(root, 'Stop this run')

    inOrder(root, ['Run 5411 of Customer note was answered and goes on soon', 'Run 5411, which it waits for, is stopped too.'])
  })

  // Fails without: the sentence left out for a run being played, which the server does not stop.
  it('does not say so of a run that is being played', async () => {
    const { root } = draw({ wait: forRun({ status: 'running', wait: null }) })
    await press(root, 'Stop this run')

    expect(words(root)).not.toContain('is stopped too')
    expect(root.querySelector('[role="group"]')!.hasAttribute('aria-describedby')).toBe(false)
  })

  // Fails without: a second of rest when a read brings or takes the sentence above the stop's buttons.
  it('lets a press go for a second after that sentence comes or goes', async () => {
    const { root, state } = draw({ wait: forRun() })
    await press(root, 'Stop this run')
    const played = forRun({ status: 'running', wait: null })

    for (const read of [played, forRun()]) {
      await passed(1000)
      expect(button(root, 'Stop the run').getAttribute('aria-disabled')).toBeNull()
      state.wait = read
      await nextTick()
      expect(button(root, 'Stop the run').getAttribute('aria-disabled')).toBe('true')
    }
  })

  // Fails without: the last line of a called run's box, which says how the run that waits for it goes on.
  it('says at the end of a called run\'s box how the run that waits for it goes on', () => {
    const { root } = draw({ awaitedBy: 5410 })

    expect(words(root).endsWith('It asks once before it stops.When this run ends, run 5410 goes on: by out when it ended done, by failed when it was stopped or failed.')).toBe(true)
  })
})
