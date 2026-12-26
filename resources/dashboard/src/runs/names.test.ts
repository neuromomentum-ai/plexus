import { describe, expect, it } from 'vitest'
import { RUN_STATUS, STARTED_BY, STATUS_FILTERS, STATUS_OPTIONS, unended } from './names'

describe('the names of a run', () => {
  it('names each status by the word the API sends', () => {
    expect(RUN_STATUS).toEqual({ queued: 'queued', running: 'running', waiting: 'waiting', done: 'done', failed: 'failed', refused: 'refused' })
  })

  // Fails without: the mail's word in STARTED_BY.
  it('names mail among the values of Triggered by', () => {
    expect(STARTED_BY).toEqual({ manual: 'manual', chat: 'chat', schedule: 'schedule', webhook: 'webhook', evaluation: 'evaluation', record: 'record', event: 'event', flow: 'flow', subflow: 'subflow', mail: 'mail' })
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
    expect(STATUS_FILTERS).toEqual([...STATUS_OPTIONS, { value: 'expired', words: 'Expired' }, { value: 'unwell', words: 'Did not end well' }])
  })

  it('reads a run that waits or is played as not ended, and any other word as ended', () => {
    expect(['queued', 'running', 'waiting', 'done', 'failed', 'refused', 'held'].map(unended)).toEqual([true, true, true, false, false, false, false])
  })
})
