import { beforeEach, describe, expect, it, vi } from 'vitest'
import { ApiError } from '../api'
import { TIMES_UNANSWERED } from '../testing'
import type { Entry } from './write'
import { saveTimes } from './save'

const put = vi.hoisted(() => vi.fn())

vi.mock('../api', async (original) => ({ ...(await original<typeof import('../api')>()), put }))

const list: Entry[] = [{ name: 'monday-morning', cron: '0 8 * * 1', timezone: 'Europe/Vilnius', input: { text: 'Hi' }, on: true }]

beforeEach(() => put.mockReset())

describe('saveTimes', () => {
  it("puts the whole list with the stamp to the flow's schedules, the slug encoded", async () => {
    put.mockResolvedValue({ stamp: 'abc' })

    const outcome = await saveTimes('a b', list, 'old')

    expect(put).toHaveBeenCalledWith('flows/a%20b/schedules', { schedules: list, stamp: 'old' })
    expect(outcome).toEqual({ done: true, stamp: 'abc', stale: false, alert: null })
  })

  it('reads a refusal as stale on a 409', async () => {
    put.mockRejectedValueOnce(new ApiError(409, null, { message: 'stale' }))

    const outcome = await saveTimes('a', list, 'old')

    expect(outcome.stale).toBe(true)
    expect(outcome.done).toBe(false)
  })

  it('reads a 422 by its problems, and a request with no answer as one that may have been made', async () => {
    put.mockRejectedValueOnce(new ApiError(422, null, { problems: { name: ['The name is taken.'] } }))
    expect((await saveTimes('a', list, 'old')).alert).toBe('The name is taken.')

    put.mockRejectedValueOnce(new Error('offline'))
    expect(await saveTimes('a', list, 'old')).toEqual({ done: false, stamp: null, stale: false, readAgain: true, alert: TIMES_UNANSWERED })
  })
})
