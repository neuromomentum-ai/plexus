/** A run's statuses, as its row holds them and the API sends them. */
export const RUN_STATUS = { queued: 'queued', running: 'running', done: 'done', failed: 'failed', refused: 'refused' } as const

/** The kinds of start, as a run's row holds them. */
export const STARTED_BY = { manual: 'manual', chat: 'chat', schedule: 'schedule', webhook: 'webhook', evaluation: 'evaluation' } as const

/** The statuses the runs' filter offers, in the order it shows them, each with its word. */
export const STATUS_OPTIONS: readonly { value: string; words: string }[] = [
  { value: RUN_STATUS.done, words: 'Done' },
  { value: RUN_STATUS.failed, words: 'Failed' },
  { value: RUN_STATUS.running, words: 'Running' },
  { value: RUN_STATUS.queued, words: 'Queued' },
  { value: RUN_STATUS.refused, words: 'Refused' },
]

/** Whether a run of this status has not ended: it waits on the queue or is being played. */
export function unended(status: string): boolean {
  return status === RUN_STATUS.queued || status === RUN_STATUS.running
}
