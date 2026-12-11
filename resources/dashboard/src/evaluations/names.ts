/** An evaluation's statuses, as its row holds them and the API sends them. */
export const EVALUATION_STATUS = { running: 'running', passed: 'passed', failed: 'failed', error: 'error' } as const

/** What a play's `result` holds: the engine's verdict on one play. */
export const PLAY_RESULT = { pass: 'pass', warn: 'warn', fail: 'fail', error: 'error' } as const

/** What the API calls a play's `mark`: how the page draws and words it. */
export const PLAY_MARK = { passed: 'passed', overruled: 'overruled', error: 'error', judge: 'judge', check: 'check' } as const

/** A version's states, as its row holds them. */
export const VERSION_STATE = { draft: 'draft', passed: 'passed', active: 'active', retired: 'retired' } as const
