import { describe, expect, it } from 'vitest'
import type { RunDetail } from '../types'
import { toldOf } from './told'

const run = (status: string, over: Partial<RunDetail> = {}) => ({ id: 412, status, expired: false, ...over }) as RunDetail
const WAIT = { id: 7, step: 2, node_id: 'review', kind: 'person', answer: null, round: 1, rounds: null, due_at: null }
const waiting = (over: Partial<RunDetail> = {}) => run('waiting', { waits: [WAIT] as unknown as RunDetail['waits'], ...over })

describe('toldOf', () => {
  // Fails without: nothing told of a run on arrival, of another run, or of a reading that changed nothing.
  it('tells nothing of a run newly shown, and leaves what was told where nothing changed', () => {
    const first = toldOf(null, run('running'))

    expect([first.told, first.changed]).toEqual(['', false])
    expect(toldOf(first.shown, run('done', { id: 413 })).told).toBe('')
    expect(toldOf(first.shown, run('running'))).toMatchObject({ told: null, changed: false })
  })

  // Fails without: a changed status, or a run sent on that reads the same word again, told in a sentence.
  it('tells a new status, and a run that failed again after it was sent on', () => {
    const first = toldOf(null, run('running'))

    expect(toldOf(first.shown, run('done'))).toMatchObject({ told: 'Run 412 is now Done.', changed: true })
    expect(toldOf(toldOf(null, run('failed')).shown, run('failed', { halts: [{}] as unknown as RunDetail['halts'] }))).toMatchObject({ told: 'Run 412 is now Failed.', changed: true })
  })

  // Fails without: another wait, or an answered one, told though the status reads the same.
  it('tells a wait that opened and one that was answered', () => {
    const first = toldOf(null, waiting({ waits: [] }))
    const opened = toldOf(first.shown, waiting())

    expect(opened).toMatchObject({ told: 'Now waiting: step 2, review, for a person.', changed: true })
    expect(toldOf(opened.shown, waiting({ waits: [{ ...WAIT, answer: 'approved' }] as unknown as RunDetail['waits'] })).changed).toBe(true)
  })
})
