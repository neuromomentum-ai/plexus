/** A run's statuses, as its row holds them and the API sends them. */
export const RUN_STATUS = { queued: 'queued', running: 'running', waiting: 'waiting', done: 'done', failed: 'failed', refused: 'refused' } as const

/** The kinds of start, as a run's row holds them. */
export const STARTED_BY = { manual: 'manual', draft: 'draft', chat: 'chat', evaluation: 'evaluation', schedule: 'schedule', webhook: 'webhook', record: 'record', event: 'event', flow: 'flow', subflow: 'subflow', mail: 'mail', mcp: 'mcp' } as const

/** The statuses the runs' filter offers, in the order it shows them, each with its word. */
export const STATUS_OPTIONS: readonly { value: string; words: string }[] = [
  { value: RUN_STATUS.done, words: 'Done' },
  { value: RUN_STATUS.failed, words: 'Failed' },
  { value: RUN_STATUS.running, words: 'Running' },
  { value: RUN_STATUS.queued, words: 'Queued' },
  { value: RUN_STATUS.waiting, words: 'Waiting' },
  { value: RUN_STATUS.refused, words: 'Refused' },
]

/** What the runs' filter offers: the statuses, with three more readings of a run that the API filters by. */
export const STATUS_FILTERS: readonly { value: string; words: string }[] = [
  ...STATUS_OPTIONS.flatMap((one) => (one.value === RUN_STATUS.done ? [one, { value: 'done_failed_step', words: 'Done, a step failed' }] : [one])),
  { value: 'expired', words: 'Expired' },
  { value: 'unwell', words: 'Did not end well' },
]

/** Whether a run of this status has not ended: it waits on the queue, waits for an answer, a time or a called run, or is being played. */
export function unended(status: string): boolean {
  return status === RUN_STATUS.queued || status === RUN_STATUS.running || status === RUN_STATUS.waiting
}
