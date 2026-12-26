import { beforeEach, describe, expect, it, vi } from 'vitest'
import { nextTick, shallowRef } from 'vue'
import { ApiError } from '../api'
import type { AskSend, AskWords } from '../components/AskFirst.vue'
import { FLOW_UNREAD } from '../runNow'
import { useTimeChanges } from '../schedules/change'
import type { FlowListener, KeptFiring } from '../types'
import { useListenerChanges } from './change'
import { listenerOf, mailListenerOf } from './fixture'
import { STALE_TRIGGER } from '../testing'

const { get, put } = vi.hoisted(() => ({ get: vi.fn(), put: vi.fn() }))

vi.mock('../api', async (original) => ({ ...(await original<typeof import('../api')>()), get, put }))

const UNREAD = 'The earlier ones could not be read.'
const STAMP = listenerOf().stamp

/** Twenty kept firings older than `id`, newest first. */
const olderThan = (id: number): KeptFiring[] => Array.from({ length: 20 }, (_, i) => ({ ...listenerOf().firings[0]!, id: id - 1 - i }))

beforeEach(() => {
  put.mockReset().mockResolvedValue({ saved: true })
  get.mockReset().mockImplementation(async (path: string) => ({ firings: olderThan(Number(path.split('=')[1])), more: true }))
})

/** What a page shows, and what its next read gives: undefined for one that fails. */
interface Page {
  slug: string
  may: boolean
  queue: string | null
  next: () => FlowListener | null | undefined
}

/** A page that holds a flow's listener, with every act it was asked for in order; each read gives it anew, once `wait` has ended. */
function page(wait: () => Promise<void> = async () => {}) {
  const holds = shallowRef<FlowListener | null>(listenerOf())
  const is: Page = { slug: 'order/follow-up', may: true, queue: null, next: () => listenerOf() }
  const done: string[] = []
  const asked: { words: AskWords; send: AskSend }[] = []
  const ask = (words: AskWords, send: AskSend) => void asked.push({ words, send })
  const reread = async (): Promise<boolean> => {
    done.push('reread')
    await wait()
    const read = is.next()

    if (read === undefined) {
      return false
    }

    holds.value = read

    return true
  }
  const { busy, alert, settle, writeAtOnce, writeAsked } = useTimeChanges({ timesOf: () => null, reread, say: (sentence) => void done.push(sentence), ask })
  const changes = useListenerChanges({
    slug: () => is.slug, listenerOf: () => holds.value, queueOf: () => is.queue, mayOf: () => is.may, reread, ask, busy, alert, settle, writeAtOnce, writeAsked,
  })

  return { ...changes, busy, alert, settle, holds, done, asked, is }
}

/** Holds the next answer of `call` until the test gives it. */
function held(call: typeof get) {
  const gives: { answer: (body: unknown) => void; fail: (error: Error) => void } = { answer: () => {}, fail: () => {} }
  call.mockReturnValueOnce(new Promise((answer, fail) => Object.assign(gives, { answer, fail })))

  return gives
}

const settled = (): Promise<void> => new Promise((resolve) => setTimeout(resolve))
const ids = (firings: KeptFiring[]): number[] => firings.map((firing) => firing.id)

describe("useListenerChanges: a mail trigger", () => {
  // Fails without: a mail trigger's mode set otherwise than a record trigger's, or not at all.
  it("changes a mail trigger's mode as a record trigger's", async () => {
    const { setMode, holds, asked, is } = page()
    holds.value = mailListenerOf()
    is.next = () => mailListenerOf()
    await setMode('trial')
    await setMode('off')
    await setMode('on')
    await asked[0]!.send()

    expect(put.mock.calls).toEqual(['trial', 'off', 'on'].map((mode) => ['flows/order%2Ffollow-up/trigger', { mode, stamp: STAMP }]))
  })
})

describe('useListenerChanges: turning on', () => {
  // Fails without: the question before turning on; a run may spend.
  it('asks first and writes only when the question is answered, then reads again, and says so once it has closed', async () => {
    const { setMode, asked, done } = page()
    await setMode('on')
    expect(put).not.toHaveBeenCalled()
    expect(asked[0]!.words.heading).toBe('Turn the trigger on?')

    const outcome = await asked[0]!.send()
    expect(outcome).toMatchObject({ done: true, alert: null })
    expect(put.mock.calls).toEqual([['flows/order%2Ffollow-up/trigger', { mode: 'on', stamp: STAMP }]])
    expect(done).toEqual(['reread', 'reread'])
    outcome.closed!()
    expect(done).toEqual(['reread', 'reread', 'The trigger is on.'])
  })

  // Fails without: the stamp taken at the press; the one of a later read would turn on a trigger the question did not name.
  it('is made from the trigger the question was asked over, though the page has read another since, or none', async () => {
    const { setMode, asked, holds } = page()
    await setMode('on')

    for (const read of [listenerOf({ source: 'invoices', stamp: 'b' }), null]) {
      holds.value = read
      put.mockRejectedValueOnce(new ApiError(500))
      await asked[0]!.send()
      expect(put).toHaveBeenLastCalledWith('flows/order%2Ffollow-up/trigger', { mode: 'on', stamp: STAMP })
    }
  })

  // Fails without: a stale answer taken for the end of the question, and said by the box; any other refusal kept in the question, over a trigger read again.
  it('is over for the question when the answer is stale, which the box says; any other refusal stays in the question, and the box is read again', async () => {
    const { setMode, asked, alert, done } = page()
    await setMode('on')
    done.length = 0
    put.mockRejectedValueOnce(new ApiError(422, null, { message: 'The fields differ.' }))
    expect(await asked[0]!.send()).toEqual({ done: false, alert: 'The fields differ.' })
    expect([alert.value, done]).toEqual([null, ['reread']])

    put.mockRejectedValueOnce(new ApiError(409, null, { message: 'x' }))
    expect(await asked[0]!.send()).toEqual({ done: true, alert: STALE_TRIGGER })
    expect([alert.value, done]).toEqual([STALE_TRIGGER, ['reread', 'reread']])
  })

  // Fails without: the question answered before the read after a refusal has ended, its next write sent over that read, and the box held until the last read has.
  it('answers a refused question at once, and sends again while the box is still being read', async () => {
    const ends: (() => void)[] = []
    const { setMode, asked, busy } = page(() => new Promise((resolve) => ends.push(resolve)))
    void setMode('on')
    ends.shift()!()
    await settled()

    for (const [status, said] of [[403, 'You may not set this trigger.'], [500, 'The trigger could not be set.']] as const) {
      put.mockRejectedValueOnce(new ApiError(status))
      expect(await asked[0]!.send()).toEqual({ done: false, alert: said })
    }

    for (const [read, held] of [[0, true], [1, false]] as const) {
      ends[read]!()
      await settled()
      expect(busy.value).toBe(held)
    }
  })
})

describe('useListenerChanges: the read before the question', () => {
  // Fails without: the flow read again before the question; its count, its stamp and the queue's sentence would be as old as the page.
  it('asks from the flow as it is read at the press', async () => {
    const { setMode, asked, is } = page()
    is.next = () => listenerOf({ watched: 40_000, stamp: 'now' })
    is.queue = 'The queue plays nothing.'
    await setMode('on')

    expect(asked[0]!.words.text.at(-1)).toMatch(/ it would have started 40,000 runs in .+\. The queue plays nothing\.$/)
    await asked[0]!.send()
    expect(put.mock.calls).toEqual([['flows/order%2Ffollow-up/trigger', { mode: 'on', stamp: 'now' }]])
  })

  // Fails without: the box held over that read; a second press would ask twice, or set a mode under the question.
  it('asks once, and sets nothing, however often it is pressed while the flow is being read', async () => {
    let ended: () => void = () => {}
    const { setMode, asked, busy, done } = page(() => new Promise((resolve) => (ended = resolve)))
    void setMode('on')
    expect([busy.value, asked.length]).toEqual([true, 0])
    await setMode('on')
    await setMode('off')

    ended()
    await settled()
    expect([busy.value, asked.length, done, put.mock.calls]).toEqual([false, 1, ['reread'], []])
  })

  // Fails without: the look at whether the read came back, its sentence in the box, and only that one taken back by the next press.
  it('asks nothing where the read fails, says so in the box, and the next press takes that back', async () => {
    const { setMode, asked, alert, is } = page()
    is.next = () => undefined
    await setMode('on')
    expect([asked, alert.value]).toEqual([[], FLOW_UNREAD])

    is.next = () => listenerOf()
    await setMode('on')
    expect([asked.length, alert.value]).toEqual([1, null])

    alert.value = STALE_TRIGGER
    await setMode('on')
    expect([asked.length, alert.value]).toEqual([2, STALE_TRIGGER])
  })

  // Fails without: the look at what the read gave: whether the trigger can still be turned on, and by this person.
  it.each([
    ['the flow has no such trigger any more', () => null, true],
    ['the fields differ', () => listenerOf({ fixed: true }), true],
    ['it is on already', () => listenerOf({ mode: 'on' }), true],
    ['one may not set it any more', () => listenerOf(), false],
  ])('asks nothing, and says nothing, where by then %s', async (_, next, may) => {
    const { setMode, asked, alert, is } = page()
    Object.assign(is, { next, may })
    await setMode('on')

    expect([asked, alert.value]).toEqual([[], null])
  })

  // Fails without: the flow taken at the press; the question would be asked, or the failure said, over another flow.
  it.each([
    ['asks', () => listenerOf()],
    ['says', () => undefined],
  ])('%s nothing on the page of another flow', async (_, next) => {
    let ended: () => void = () => {}
    const { setMode, asked, alert, is } = page(() => new Promise((resolve) => (ended = resolve)))
    is.next = next
    void setMode('on')
    is.slug = 'paid-thanks'
    ended()
    await settled()

    expect([asked, alert.value]).toEqual([[], null])
  })
})

describe('useListenerChanges: turning off and watching', () => {
  // Fails without: these two written at the press, and an earlier refusal of the box taken back by a write.
  it.each([
    ['off', 'The trigger is off.'],
    ['trial', 'The trigger watches only.'],
  ] as const)('writes %s at once, reads again and says so', async (mode, said) => {
    const { setMode, asked, alert, done } = page()
    alert.value = 'An earlier refusal.'
    await setMode(mode)

    expect(put.mock.calls).toEqual([['flows/order%2Ffollow-up/trigger', { mode, stamp: STAMP }]])
    expect(done).toEqual(['reread', said])
    expect([alert.value, asked]).toEqual([null, []])
  })

  // Fails without: the box's alert for a write no question stands before, and the read after it, but not once the session has ended.
  it.each([
    [422, 'The fields differ.', ['reread']],
    [403, 'You may not set this trigger.', ['reread']],
    [409, STALE_TRIGGER, ['reread']],
    [0, 'The trigger could not be set.', ['reread']],
    [401, 'Your session has ended: reload the page to save.', []],
    [419, 'Your session has ended: reload the page to save.', []],
  ])("says a refusal of %i as the box's alert", async (status, said, reads) => {
    const { setMode, alert, done } = page()
    put.mockRejectedValueOnce(status === 0 ? new Error('No answer.') : new ApiError(status, null, { message: 'The fields differ.' }))
    await setMode('off')
    expect([alert.value, done]).toEqual([said, reads])
  })

  // Fails without: a refusal said before the read after it has ended, the box held over that read, and the alert left by it.
  it('says a refusal at once, holds the box until it is read again, and says it still', async () => {
    let ended: () => void = () => {}
    const { setMode, alert, busy } = page(() => new Promise((resolve) => (ended = resolve)))
    put.mockRejectedValueOnce(new ApiError(403))
    void setMode('off')
    await settled()
    expect([alert.value, busy.value]).toEqual(['You may not set this trigger.', true])

    ended()
    await settled()
    expect([alert.value, busy.value]).toEqual(['You may not set this trigger.', false])
  })
})

describe('useListenerChanges: one write of the box at a time', () => {
  // Fails without: the hold while a write or the read after it is on its way, the trigger's own or another of the box.
  it('writes nothing and asks nothing while another write or its read is on its way, nor where the flow has no listener', async () => {
    const { setMode, asked, busy, settle, holds } = page()
    const answer = held(put)
    const first = setMode('off')
    expect(busy.value).toBe(true)
    await setMode('trial')
    await setMode('on')
    expect([put.mock.calls.length, asked.length]).toEqual([1, 0])
    answer.answer({})
    await first

    let ended: () => void = () => {}
    const read = settle(() => new Promise<void>((resolve) => (ended = resolve)))
    await setMode('off')
    ended()
    await read

    holds.value = null
    await setMode('off')
    expect(put).toHaveBeenCalledTimes(1)
  })
})

describe('useListenerChanges: what was recorded', () => {
  // Fails without: the read older than the last row shown, its rows in a new array after those shown, and `more` from its answer.
  it("shows the read's five, adds twenty older than the last one shown at each press, and asks no more where none are kept", async () => {
    const { firings, more, showMore } = page()
    const five = firings.value
    expect([ids(five), more.value]).toEqual([[9120, 9119, 9118, 9117, 9116], true])

    await showMore()
    expect(get).toHaveBeenLastCalledWith('flows/order%2Ffollow-up/firings?before=9116')
    expect(firings.value).not.toBe(five)
    expect(ids(firings.value)).toEqual([...ids(five), ...ids(olderThan(9116))])

    get.mockResolvedValueOnce({ firings: olderThan(9096).slice(0, 2), more: false })
    await showMore()
    expect(get).toHaveBeenLastCalledWith('flows/order%2Ffollow-up/firings?before=9096')
    expect([firings.value.length, more.value]).toEqual([27, false])

    await showMore()
    expect(get).toHaveBeenCalledTimes(2)
  })

  // Fails without: `loading` of its own; the box's buttons would wait for a read that changes nothing.
  it('reads once at a time, and leaves the box free meanwhile', async () => {
    const { showMore, loading, busy } = page()
    const answer = held(get)
    const first = showMore()
    await showMore()
    expect([get.mock.calls.length, loading.value, busy.value]).toEqual([1, true, false])

    answer.answer({ firings: [], more: false })
    await first
    expect(loading.value).toBe(false)
  })

  // Fails without: the rows kept when the read fails, and only this alert taken back by the next press.
  it('keeps the rows and says so when the read fails, and a press takes that back and asks for the same', async () => {
    const { firings, more, loading, showMore, alert } = page()
    get.mockRejectedValueOnce(new ApiError(500))
    await showMore()
    expect([firings.value.length, more.value, loading.value, alert.value]).toEqual([5, true, false, UNREAD])

    await showMore()
    expect([firings.value.length, alert.value]).toEqual([25, null])
    expect(get.mock.calls[1]).toEqual(get.mock.calls[0])

    alert.value = STALE_TRIGGER
    await showMore()
    expect(alert.value).toBe(STALE_TRIGGER)
  })

  // Fails without: this alert taken back with the rows it was said of when the flow is read again, and no other alert.
  it('takes back that the earlier ones could not be read once the flow is read again', async () => {
    const { showMore, holds, alert } = page()
    get.mockRejectedValueOnce(new ApiError(500))
    await showMore()

    for (const [stands, after] of [[UNREAD, null], [STALE_TRIGGER, STALE_TRIGGER]] as const) {
      alert.value = stands
      holds.value = listenerOf()
      await nextTick()
      expect(alert.value).toBe(after)
    }
  })

  // Fails without: the rows put back to the read's own at every new read of the flow.
  it("goes back to the read's five whenever the box was read again", async () => {
    const { firings, more, showMore, holds } = page()
    await showMore()
    holds.value = listenerOf({ more: false })
    await nextTick()
    expect([firings.value.length, more.value]).toEqual([5, false])

    holds.value = null
    await nextTick()
    expect([firings.value, more.value]).toEqual([[], false])
  })

  // Fails without: the look at whose read it was; older rows would stand under a list they do not follow.
  it('drops an answer that comes after the box was read again, and a failure too, and can ask anew', async () => {
    const { firings, loading, showMore, holds, alert } = page()

    for (const ends of [(read: ReturnType<typeof held>) => read.answer({ firings: olderThan(9116), more: false }), (read: ReturnType<typeof held>) => read.fail(new ApiError(500))]) {
      const old = held(get)
      const first = showMore()
      holds.value = listenerOf()
      await nextTick()
      expect(loading.value).toBe(false)

      const fresh = held(get)
      const second = showMore()
      ends(old)
      await first
      expect([firings.value.length, loading.value, alert.value]).toEqual([5, true, null])

      fresh.answer({ firings: [], more: true })
      await second
    }
  })

  // Fails without: the flow taken at the press; until the other flow is read the page still holds the rows it was asked for.
  it.each([
    ['answer', (read: ReturnType<typeof held>) => read.answer({ firings: olderThan(9116), more: false })],
    ['failure', (read: ReturnType<typeof held>) => read.fail(new ApiError(500))],
  ])("drops the %s that comes on another flow's page", async (_, ends) => {
    const { firings, showMore, alert, is } = page()
    const read = held(get)
    const asked = showMore()
    is.slug = 'paid-thanks'
    ends(read)
    await asked

    expect([firings.value.length, alert.value]).toEqual([5, null])
  })
})
