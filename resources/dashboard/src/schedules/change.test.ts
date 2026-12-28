import { beforeEach, describe, expect, it, vi } from 'vitest'
import { ApiError } from '../api'
import type { AskSend, AskWords } from '../components/AskFirst.vue'
import { type TimesRead, useTimeChanges } from './change'
import { NO_ANSWERS, TIMES_READ_AGAIN, TIMES_UNREAD, TIMES_UNSHOWN, TRIGGER_UNANSWERED } from '../testing'
import type { Entry } from './write'

const put = vi.hoisted(() => vi.fn())

vi.mock('../api', async (original) => ({ ...(await original<typeof import('../api')>()), put }))

const STALE = 'The times of this flow had been changed since the page read them. They are read again as they are now: nothing was changed.'
const entry = (name: string, on = true): Entry => ({ name, cron: '0 7 * * *', timezone: 'UTC', input: {}, on })

beforeEach(() => put.mockReset().mockResolvedValue({ saved: true, stamp: 'z' }))

/** A page that holds one flow's times, with every act it was asked for in order. */
function page(called?: (slug: string, name: string) => string) {
  const done: string[] = []
  const asked: { words: AskWords; send: AskSend }[] = []
  /** The flow the page is of; what a read gives it: other times, or none for one that fails; and what the read waits for. */
  const is: { flow: string; next: TimesRead | 'failed' | null; until?: Promise<void> } = { flow: 'daily-news', next: null }
  const holds: { news: TimesRead | null } = { news: { entries: [entry('morning'), entry('month-end', false)], stamp: 'a' } }
  const changes = useTimeChanges({
    timesOf: (slug) => (slug === 'daily-news' ? holds.news : null),
    reread: async () => {
      done.push(`reread, writing ${changes.writing.value}`)
      await is.until

      if (is.next !== null && is.next !== 'failed') {
        holds.news = is.next
      }

      return is.next !== 'failed'
    },
    say: (sentence) => void (sentence !== null && done.push(sentence)),
    ask: (words, send) => void asked.push({ words, send }),
    flow: () => is.flow,
    ...(called === undefined ? {} : { called }),
  })

  return { ...changes, done, asked, holds, is }
}

describe('useTimeChanges: a switch', () => {
  it("sends the flow's whole list with one entry turned over and its stamp, reads again and then says so", async () => {
    const { switchTime, alert, done } = page()
    await switchTime('daily-news', 'morning')

    expect(put.mock.calls).toEqual([['flows/daily-news/schedules', { schedules: [entry('morning', false), entry('month-end', false)], stamp: 'a' }]])
    expect(done).toEqual(['reread, writing false', 'morning is off.'])
    expect(alert.value).toBeNull()
  })

  it('reads again after a stale answer and says it as an alert; any other refusal only says its own', async () => {
    const { switchTime, alert, done } = page()
    put.mockRejectedValueOnce(new ApiError(409, null, {}))
    await switchTime('daily-news', 'month-end')
    expect(alert.value).toBe(STALE)
    expect(done).toEqual(['reread, writing false'])

    put.mockRejectedValueOnce(new ApiError(403, null, {}))
    await switchTime('daily-news', 'month-end')
    expect(alert.value).toBe("You may not set this flow's times.")
    expect(done).toHaveLength(1)

    await switchTime('daily-news', 'month-end')
    expect(alert.value).toBeNull()
    expect(done.at(-1)).toBe('month-end is on.')
  })

  // Fails without: the guard of one write at a time, and the look for the entry and the flow before a write.
  it('sends nothing while another write is on its way, nor for a time or a flow the page does not hold', async () => {
    const { switchTime, deleteTime, writing, asked } = page()
    let answer: (body: unknown) => void = () => {}
    put.mockReturnValueOnce(new Promise((resolve) => (answer = resolve)))
    const first = switchTime('daily-news', 'morning')
    expect(writing.value).toBe(true)
    await switchTime('daily-news', 'month-end')
    deleteTime('daily-news', 'month-end')
    expect([put.mock.calls.length, asked.length]).toEqual([1, 0])
    answer({})
    await first

    await switchTime('daily-news', 'nightly')
    await switchTime('old-report', 'nightly')
    expect(put).toHaveBeenCalledTimes(1)
  })
})

describe("useTimeChanges: a write answered on another flow's page", () => {
  // Fails without: the flow taken as the write is sent, and compared before anything is said of it.
  it.each([
    ['done', async () => ({ saved: true })],
    ['stale', async () => Promise.reject(new ApiError(409, null, {}))],
    ['refused', async () => Promise.reject(new ApiError(403, null, {}))],
  ])('says nothing there of a write that is %s, made at once or asked about', async (_, answer) => {
    const { switchTime, deleteTime, asked, alert, done, is } = page()
    put.mockImplementationOnce(answer).mockImplementationOnce(answer)
    const said = () => [alert.value, done.filter((one) => !one.startsWith('reread'))]
    const first = switchTime('daily-news', 'morning')
    is.flow = 'order-follow-up'
    await first
    expect(said()).toEqual([null, []])

    is.flow = 'daily-news'
    deleteTime('daily-news', 'morning')
    const second = asked[0]!.send()
    is.flow = 'order-follow-up'
    await second
    expect(said()).toEqual([null, []])
  })
})

describe('useTimeChanges: the read after a write', () => {
  // Fails without: the pages' wait for that read, and its end when the read is refused.
  it('keeps the page busy, so that nothing is switched and no delete is asked, until it has ended, well or not', async () => {
    const { settle, busy, switchTime, deleteTime, asked } = page()
    let refuse: (error: Error) => void = () => {}
    const read = settle(() => new Promise((_, reject) => (refuse = reject)))
    expect(busy.value).toBe(true)
    await switchTime('daily-news', 'morning')
    deleteTime('daily-news', 'morning')
    expect([put.mock.calls.length, asked.length]).toEqual([0, 0])

    refuse(new Error('gone'))
    await expect(read).rejects.toThrow('gone')
    expect(busy.value).toBe(false)
  })

  // Fails without: the look at the hold before a refusal is taken back; one would go with nothing sent in its place.
  it('leaves a refusal that stands when a write is asked for meanwhile, and sends nothing', async () => {
    const { settle, alert, writeAtOnce } = page()
    const save = vi.fn()
    let ended: () => void = () => {}
    const read = settle(() => new Promise<void>((resolve) => (ended = resolve)))
    alert.value = STALE
    await writeAtOnce(save, 'morning is off.')

    expect([alert.value, save.mock.calls]).toEqual([STALE, []])
    ended()
    await read
  })
})

describe('useTimeChanges: a delete', () => {
  it('asks first, sends the list without the time only when the question is answered, and says so once it has closed', async () => {
    const { deleteTime, asked, done } = page()
    deleteTime('daily-news', 'month-end')

    expect(put).not.toHaveBeenCalled()
    expect(asked[0]!.words.heading).toBe('Delete the time month-end?')
    const outcome = await asked[0]!.send()
    expect(outcome).toMatchObject({ done: true, alert: null })
    expect(put.mock.calls).toEqual([['flows/daily-news/schedules', { schedules: [entry('morning')], stamp: 'a' }]])
    expect(done).toEqual(['reread, writing false'])

    // Fails without: the sentence left to the question's closing; behind an open question the page is inert.
    outcome.closed!()
    expect(done).toEqual(['reread, writing false', 'month-end is deleted.'])
  })

  // Fails without: the times taken when the question is asked; the new stamp would pass over another person's change.
  it('is made from the times its question was asked over, though the page has read others since, or none', async () => {
    const { deleteTime, asked, holds } = page()
    deleteTime('daily-news', 'month-end')

    for (const read of [{ entries: [entry('month-end'), entry('noon')], stamp: 'b' }, null]) {
      holds.news = read
      put.mockRejectedValueOnce(new ApiError(413, null, {}))
      await asked[0]!.send()
      expect(put.mock.lastCall).toEqual(['flows/daily-news/schedules', { schedules: [entry('morning')], stamp: 'a' }])
    }
    expect(put).toHaveBeenCalledTimes(2)
  })

  it('is over for the question when the answer is stale, which the page says; any other refusal stays in the question', async () => {
    const { deleteTime, asked, alert } = page()
    deleteTime('daily-news', 'month-end')
    put.mockRejectedValueOnce(new ApiError(413, null, {}))
    expect(await asked[0]!.send()).toEqual({ done: false, alert: 'The times could not be saved.' })
    expect(alert.value).toBeNull()

    put.mockRejectedValueOnce(new ApiError(409, null, {}))
    expect(await asked[0]!.send()).toEqual({ done: true, alert: STALE })
    expect(alert.value).toBe(STALE)
  })
})

const unanswered = (status: number, body: unknown): Error => (status === 0 ? new TypeError('Failed to fetch') : new ApiError(status, null, body))

describe('useTimeChanges: a switch that got no answer', () => {
  const off: TimesRead = { entries: [entry('morning', false), entry('month-end', false)], stamp: 'b' }

  // Fails without: the page asked again before it speaks; a switch that was made is said to be uncertain.
  it.each(NO_ANSWERS)('is said as done where the times read again have it, after %s, %s', async (status, body) => {
    const { switchTime, alert, done, is } = page()
    put.mockRejectedValueOnce(unanswered(status, body))
    is.next = off
    await switchTime('daily-news', 'morning')

    expect(done).toEqual(['reread, writing false', 'morning is off.'])
    expect(alert.value).toBeNull()
  })

  // Fails without: the sentence kept until the read is over, and chosen by whether there was a read to look in.
  it.each([
    ['has the time as it was', { entries: [entry('morning'), entry('month-end', false)], stamp: 'a' }, TIMES_UNSHOWN],
    ['has the time no more', { entries: [], stamp: 'b' }, TIMES_UNSHOWN],
    ['did not come', 'failed' as const, TIMES_UNREAD],
  ])('is not said as done where the read %s, and what the read found is said once it is over', async (_, next, said) => {
    const { switchTime, alert, busy, done, is } = page()
    put.mockRejectedValueOnce(unanswered(0, null))
    is.next = next
    let ended: () => void = () => {}
    is.until = new Promise((resolve) => (ended = resolve))
    const switching = switchTime('daily-news', 'morning')
    await vi.waitFor(() => expect(done).toHaveLength(1))
    expect(alert.value).toBeNull()
    ended()
    await switching

    expect(alert.value).toBe(said)
    expect(busy.value).toBe(false)
    expect(done).toEqual(['reread, writing false'])
  })

  // Fails without: the flow compared once the read is over; another flow's times would answer for the one left.
  it('says nothing on the page of another flow, whatever that flow holds', async () => {
    const { switchTime, deleteTime, asked, alert, done, is } = page()
    put.mockRejectedValueOnce(unanswered(0, null)).mockRejectedValueOnce(unanswered(0, null))
    is.next = { entries: [entry('morning', false)], stamp: 'other' }
    const first = switchTime('daily-news', 'morning')
    is.flow = 'order-follow-up'
    await first

    is.flow = 'daily-news'
    deleteTime('daily-news', 'month-end')
    const second = asked[0]!.send()
    is.flow = 'order-follow-up'
    expect(await second).toEqual({ done: false, alert: TIMES_UNREAD })

    expect(alert.value).toBeNull()
    expect(done).toEqual(['reread, writing false', 'reread, writing false'])
  })

  // Fails without: the wait kept to a write that says how to tell whether it was made.
  it('is answered at once where the page cannot tell whether it was made', async () => {
    const { writeAtOnce, busy, is } = page()
    is.until = new Promise(() => {})
    const outcome = { done: false, stale: false, readAgain: true, alert: TRIGGER_UNANSWERED }
    const answered = writeAtOnce(async () => outcome, 'done.')

    expect(await answered).toBe(outcome)
    expect(busy.value).toBe(true)
  })
})

describe('useTimeChanges: the reading after a switch that got no answer', () => {
  /** A switch whose read stands until `ended` or `broke`. */
  async function held(answer: Error | null, next: TimesRead | 'failed' | null = null) {
    const the = page()
    let ended: () => void = () => {}
    let broke: (error: Error) => void = () => {}
    the.is.until = new Promise((resolve, reject) => ([ended, broke] = [resolve, reject]))
    the.is.next = next

    if (answer !== null) {
      put.mockRejectedValueOnce(answer)
    }

    const switching = the.switchTime('daily-news', 'morning')
    await vi.waitFor(() => expect(the.done).toHaveLength(1))

    return { ...the, switching, ended, broke }
  }

  // Fails without: the sentence held from the lost answer to the end of the read, whatever the read gives.
  it.each<[string, TimesRead | 'failed' | null]>([['has the time switched', { entries: [entry('morning', false)], stamp: 'b' }], ['has the time as it was', null], ['did not come', 'failed']])('is told until it has ended, where it %s', async (_, next) => {
    const { readingAgain, switching, ended } = await held(unanswered(502, null), next)
    expect(readingAgain.value).toBe(TIMES_READ_AGAIN)

    ended()
    await switching
    expect(readingAgain.value).toBeNull()
  })

  // Fails without: the sentence taken back where the read throws; it would stand for good.
  it('is told no more where it throws', async () => {
    const { readingAgain, switching, broke } = await held(unanswered(0, null))
    broke(new Error('gone'))

    await expect(switching).rejects.toThrow('gone')
    expect(readingAgain.value).toBeNull()
  })

  // Fails without: the sentence kept to a write that got no answer; a reading follows these two as well.
  it.each([['done', null], ['stale', new ApiError(409, null, {})]])('is not told of after a write that is %s', async (_, answer) => {
    const { readingAgain, switching, ended } = await held(answer)
    expect(readingAgain.value).toBeNull()

    ended()
    await switching
  })

  // Fails without: the flow whose page sent the write kept with the sentence.
  it('is not told on the page of another flow', async () => {
    const { readingAgain, is, switching, ended } = await held(unanswered(0, null))
    is.flow = 'order-follow-up'
    expect(readingAgain.value).toBeNull()

    ended()
    await switching
  })
})

describe('useTimeChanges: a delete that got no answer', () => {
  const kept: TimesRead = { entries: [entry('morning'), entry('noon'), entry('month-end')], stamp: 'b' }

  // Fails without: the page asked again before the question answers; a time that is gone would be asked about once more.
  it('ends the question as done where the times read again have it no more', async () => {
    const { deleteTime, asked, alert, done, is } = page()
    deleteTime('daily-news', 'month-end')
    put.mockRejectedValueOnce(unanswered(0, null))
    is.next = { entries: [entry('morning')], stamp: 'b' }
    const outcome = await asked[0]!.send()

    expect(outcome).toMatchObject({ done: true, alert: null })
    outcome.closed!()
    expect(done).toEqual(['reread, writing false', 'month-end is deleted.'])
    expect(alert.value).toBeNull()
  })

  // Fails without: the times taken anew after such a read, or stale at the second press, and kept where no read came.
  it.each<[string, TimesRead | 'failed', object, string]>([
    ['the times read again', kept, { schedules: [entry('morning'), entry('noon')], stamp: 'b' }, TIMES_UNSHOWN],
    ['the times it was asked over, where the read failed', 'failed', { schedules: [entry('morning')], stamp: 'a' }, TIMES_UNREAD],
  ])('stays in the question, and the second press deletes from %s', async (_, next, sent, said) => {
    const { deleteTime, asked, alert, holds, is } = page()
    deleteTime('daily-news', 'month-end')
    // Another read came while the question stood.
    holds.news = kept
    put.mockRejectedValueOnce(unanswered(504, null))
    is.next = next

    expect(await asked[0]!.send()).toEqual({ done: false, alert: said })
    expect(alert.value).toBeNull()

    await asked[0]!.send()
    expect(put.mock.lastCall).toEqual(['flows/daily-news/schedules', sent])
  })

  // Fails without: the times that are not known kept apart from times without the one deleted.
  it('is not taken for done where the page does not know the times any more', async () => {
    const { deleteTime, asked, holds } = page()
    deleteTime('daily-news', 'month-end')
    holds.news = null
    put.mockRejectedValueOnce(unanswered(0, null))

    expect(await asked[0]!.send()).toEqual({ done: false, alert: TIMES_UNREAD })
  })

  // Fails without: the reading told to the question that sent the write, up to the end of the read, and to nothing behind it.
  it.each([
    ['has no answer', unanswered(502, null), [TIMES_READ_AGAIN], [TIMES_READ_AGAIN, null]],
    ['is refused', new ApiError(403, null, {}), [], []],
    ['is stale', new ApiError(409, null, {}), [], []],
    ['is done', null, [], []],
  ])('has the question told of the reading only where it %s', async (_, answer, during, after) => {
    const { deleteTime, asked, readingAgain, is } = page()
    let ended: () => void = () => {}
    is.until = new Promise((resolve) => (ended = resolve))
    deleteTime('daily-news', 'month-end')

    if (answer !== null) {
      put.mockRejectedValueOnce(answer)
    }

    const told: (string | null)[] = []
    const sent = asked[0]!.send((sentence) => void told.push(sentence))
    await new Promise((resolve) => setTimeout(resolve))
    expect([told, readingAgain.value]).toEqual([during, null])

    ended()
    await sent
    expect(told).toEqual(after)
  })
})

describe('useTimeChanges: how the page calls a time', () => {
  it("names it so in the question and in what is said, and writes it by its own name", async () => {
    const { switchTime, deleteTime, asked, done } = page((slug, name) => `${name} of ${slug}`)
    await switchTime('daily-news', 'morning')
    deleteTime('daily-news', 'morning')
    const { closed } = await asked[0]!.send()
    closed!()

    expect(asked[0]!.words.heading).toBe('Delete the time morning of daily-news?')
    expect(done.filter((one) => !one.startsWith('reread'))).toEqual(['morning of daily-news is off.', 'morning of daily-news is deleted.'])
    expect(put.mock.calls.map(([, body]) => body.schedules)).toEqual([[entry('morning', false), entry('month-end', false)], [entry('month-end', false)]])
  })
})
