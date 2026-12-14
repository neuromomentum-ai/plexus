import { beforeEach, describe, expect, it, vi } from 'vitest'
import { ApiError } from '../api'
import type { AskSend, AskWords } from '../components/AskFirst.vue'
import { type TimesRead, useTimeChanges } from './change'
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
  const is = { flow: 'daily-news' }
  const holds: { news: TimesRead | null } = { news: { entries: [entry('morning'), entry('month-end', false)], stamp: 'a' } }
  const changes = useTimeChanges({
    timesOf: (slug) => (slug === 'daily-news' ? holds.news : null),
    reread: async () => void done.push(`reread, writing ${changes.writing.value}`),
    say: (sentence) => void done.push(sentence),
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
      put.mockRejectedValueOnce(new ApiError(500, null, {}))
      await asked[0]!.send()
      expect(put.mock.lastCall).toEqual(['flows/daily-news/schedules', { schedules: [entry('morning')], stamp: 'a' }])
    }
    expect(put).toHaveBeenCalledTimes(2)
  })

  it('is over for the question when the answer is stale, which the page says; any other refusal stays in the question', async () => {
    const { deleteTime, asked, alert } = page()
    deleteTime('daily-news', 'month-end')
    put.mockRejectedValueOnce(new ApiError(500, null, {}))
    expect(await asked[0]!.send()).toEqual({ done: false, alert: 'The times could not be saved.' })
    expect(alert.value).toBeNull()

    put.mockRejectedValueOnce(new ApiError(409, null, {}))
    expect(await asked[0]!.send()).toEqual({ done: true, alert: STALE })
    expect(alert.value).toBe(STALE)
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
