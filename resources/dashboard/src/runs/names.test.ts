import { describe, expect, it } from 'vitest'
import { RUN_STATUS, STARTED_BY, STATUS_FILTERS, STATUS_OPTIONS, unended } from './names'

describe('the names of a run', () => {
  it('names each status by the word the API sends', () => {
    expect(RUN_STATUS).toEqual({ queued: 'queued', running: 'running', waiting: 'waiting', done: 'done', failed: 'failed', refused: 'refused' })
  })

  // Fails without: the word of each kind of start in STARTED_BY, the outside agent's last.
  it('names every value of Triggered by', () => {
    expect(STARTED_BY).toEqual({ manual: 'manual', chat: 'chat', schedule: 'schedule', webhook: 'webhook', evaluation: 'evaluation', record: 'record', event: 'event', flow: 'flow', subflow: 'subflow', mail: 'mail', mcp: 'mcp' })
  })

  it('offers the statuses in the order the filter shows them', () => {
    expect(STATUS_OPTIONS).toEqual([
      { value: 'done', words: 'Done' },
      { value: 'failed', words: 'Failed' },
      { value: 'running', words: 'Running' },
      { value: 'queued', words: 'Queued' },
      { value: 'waiting', words: 'Waiting' },
      { value: 'refused', words: 'Refused' },
    ])
  })

  // Fails without: `done_failed_step` right after Done among the filters.
  it('offers the done runs in which a step failed right after Done', () => {
    const [done, ...rest] = STATUS_OPTIONS
    expect(STATUS_FILTERS).toEqual([done, { value: 'done_failed_step', words: 'Done, a step failed' }, ...rest, { value: 'expired', words: 'Expired' }, { value: 'unwell', words: 'Did not end well' }])
  })

  it('reads a run that waits or is played as not ended, and any other word as ended', () => {
    expect(['queued', 'running', 'waiting', 'done', 'failed', 'refused', 'held'].map(unended)).toEqual([true, true, true, false, false, false, false])
  })
})
