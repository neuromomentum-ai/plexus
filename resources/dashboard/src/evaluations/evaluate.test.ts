import { describe, expect, it } from 'vitest'
import {
  elsewhereLine,
  estimateLine,
  estimateFailure,
  dialogHeading,
  editsReason,
  isEstimate,
  limitProblem,
  limitToSend,
  monthLines,
  NO_WORKER,
  playButton,
  playsForReal,
  playsLine,
  spentLine,
  startRefusal,
} from './evaluate'
import type { EvaluationEstimate } from '../types'
import { NO_ANSWERS } from '../testing'

const month = (over: Partial<EvaluationEstimate['month']> = {}): EvaluationEstimate['month'] => ({
  usd: '3.90',
  evaluations: 2,
  reserved: '0.00',
  ceiling: null,
  left: null,
  ...over,
})

const shape = (over: Partial<EvaluationEstimate> = {}): EvaluationEstimate => ({
  plays: 20,
  cases: 4,
  runs: 5,
  estimate: { usd: '1.95', evaluation: 12, on: '2026-11-28T10:00:00+00:00' },
  elsewhere: null,
  limit: { suggested: '2.93', spent: '0.00' },
  month: month(),
  worker: true,
  command: 'php artisan plexus:eval decide 1',
  refusal: null,
  unpriced: [],
  calls: [],
  ...over,
})

describe('playsLine', () => {
  it('multiplies the cases by the runs', () => {
    expect(playsLine(75, 5, 375)).toBe('75 cases × 5 runs = 375 plays.')
    expect(playsLine(1, 1, 1)).toBe('1 case × 1 run = 1 play.')
    expect(playsLine(1, 3, 3)).toBe('1 case × 3 runs = 3 plays.')
  })

  it('says how many are missing when fewer plays are to be played than the cases and runs make: a replay', () => {
    expect(playsLine(4, 5, 12)).toBe('4 cases × 5 runs = 20 plays: 12 are missing.')
    expect(playsLine(4, 5, 1)).toBe('4 cases × 5 runs = 20 plays: 1 is missing.')
  })

  it('writes a large number with its thousands marked', () => {
    expect(playsLine(250, 5, 1250)).toBe('250 cases × 5 runs = 1,250 plays.')
  })
})

describe('estimateLine', () => {
  it('says the estimate, the evaluation it comes from and its day in UTC', () => {
    expect(estimateLine({ usd: '1.95', evaluation: 12, on: '2026-11-28T10:00:00+00:00' })).toBe(
      'Estimated cost: about 1.95 USD, from evaluation 12 of 28 Nov 2026.',
    )
    expect(estimateLine({ usd: '0.40', evaluation: 3, on: '2026-11-28T23:30:00-02:00' })).toBe('Estimated cost: about 0.40 USD, from evaluation 3 of 29 Nov 2026.')
  })

  it('says there is none when the flow has not been evaluated here', () => {
    expect(estimateLine(null)).toBe('No estimate: this flow has not been evaluated here before.')
  })
})

describe('elsewhereLine', () => {
  it('says what as many plays cost elsewhere, and that its prices may differ', () => {
    expect(elsewhereLine('1.82')).toBe('Played elsewhere, as many plays cost about 1.82 USD, at prices that may not be these.')
  })

  it('is null when nothing was played elsewhere', () => {
    expect(elsewhereLine(null)).toBeNull()
  })
})

describe('spentLine', () => {
  it('says what a replayed evaluation has spent, and that the limit is of the whole', () => {
    expect(spentLine('1.10')).toBe('It has spent 1.10 USD so far; the limit is for the whole evaluation.')
    expect(spentLine('0.01')).toBe('It has spent 0.01 USD so far; the limit is for the whole evaluation.')
  })

  it('is null when nothing is spent', () => {
    expect(spentLine('0.00')).toBeNull()
    expect(spentLine('0')).toBeNull()
  })
})

describe('monthLines', () => {
  it('says what evaluations have cost this month, and how many', () => {
    expect(monthLines(month())).toEqual(['Evaluations have cost 3.90 USD this month (2 evaluations).'])
    expect(monthLines(month({ usd: '1.95', evaluations: 1 }))).toEqual(['Evaluations have cost 1.95 USD this month (1 evaluation).'])
  })

  it('says what evaluations have cost as at least that when one of them had a call with no price', () => {
    expect(monthLines(month({ partial: true }))).toEqual(['Evaluations have cost at least 3.90 USD this month (2 evaluations): some calls have no price.'])
    expect(monthLines(month({ partial: false }))).toEqual(['Evaluations have cost 3.90 USD this month (2 evaluations).'])
  })

  it('says none has been played when none has', () => {
    expect(monthLines(month({ usd: '0.00', evaluations: 0 }))).toEqual(['No evaluation has been played this month.'])
  })

  it('says the ceiling and what is left of it, when there is one', () => {
    expect(monthLines(month({ ceiling: '10.00', left: '6.10' }))).toEqual([
      'Evaluations have cost 3.90 USD this month (2 evaluations).',
      'The ceiling for a month is 10.00 USD: 6.10 USD is left.',
    ])
    expect(monthLines(month({ usd: '0.00', evaluations: 0, ceiling: '10.00', left: '10.00' }))).toEqual([
      'No evaluation has been played this month.',
      'The ceiling for a month is 10.00 USD: 10.00 USD is left.',
    ])
  })

  it('says what is held for evaluations being played, when something is', () => {
    expect(monthLines(month({ reserved: '2.50', ceiling: '10.00', left: '3.60' }))).toEqual([
      'Evaluations have cost 3.90 USD this month (2 evaluations).',
      'The ceiling for a month is 10.00 USD: 3.60 USD is left, with 2.50 USD held for evaluations being played.',
    ])
  })

  it('says what is left as at most that when a call this month had no price', () => {
    expect(monthLines(month({ partial: true, ceiling: '10.00', left: '6.10' }))).toEqual([
      'Evaluations have cost at least 3.90 USD this month (2 evaluations): some calls have no price.',
      'The ceiling for a month is 10.00 USD: at most 6.10 USD is left.',
    ])
    expect(monthLines(month({ partial: true, reserved: '2.50', ceiling: '10.00', left: '3.60' }))).toEqual([
      'Evaluations have cost at least 3.90 USD this month (2 evaluations): some calls have no price.',
      'The ceiling for a month is 10.00 USD: at most 3.60 USD is left, with 2.50 USD held for evaluations being played.',
    ])
    expect(monthLines(month({ partial: false, ceiling: '10.00', left: '6.10' }))[1]).toBe('The ceiling for a month is 10.00 USD: 6.10 USD is left.')
  })

  it('says nothing of what is held without a ceiling', () => {
    expect(monthLines(month({ reserved: '2.50' }))).toEqual(['Evaluations have cost 3.90 USD this month (2 evaluations).'])
  })
})

describe('limitToSend', () => {
  it('writes a limit the server takes with two decimals, trimmed', () => {
    expect(limitToSend('3')).toBe('3.00')
    expect(limitToSend('2.5')).toBe('2.50')
    expect(limitToSend('2.50')).toBe('2.50')
    expect(limitToSend(' 2.93 ')).toBe('2.93')
    expect(limitToSend('007.1')).toBe('7.10')
    expect(limitToSend('100000')).toBe('100000.00')
    expect(limitToSend('0.01')).toBe('0.01')
  })

  it('is null for what the server refuses', () => {
    for (const text of ['', ' ', '1,50', '1e3', '-1', '0', '0.00', '2.999', '.5', '5.', '+2', '100000.01', '1 000', 'abc', '2.5.1', 'Infinity', '0x10']) {
      expect(limitToSend(text), text).toBeNull()
    }
  })
})

describe('limitProblem', () => {
  const FORMAT = 'Write the limit as a number of USD with a point, such as 2.50.'

  it('is null for a limit the server would take', () => {
    expect(limitProblem('2.93', '0.00', month())).toBeNull()
    expect(limitProblem('100000', '0.00', month())).toBeNull()
  })

  it('says how to write a limit the server would refuse as written', () => {
    for (const text of ['', '1,50', '1e3', '-1', '0', '2.999', '100000.01']) {
      expect(limitProblem(text, '0.00', month()), text).toBe(FORMAT)
    }
  })

  it('says the format first, whatever else would be wrong', () => {
    expect(limitProblem('1,00', '1.10', month({ ceiling: '10.00', left: '0.00' }))).toBe(FORMAT)
  })

  it('asks a replay for more than what the evaluation has spent', () => {
    expect(limitProblem('1.10', '1.10', month())).toBe('The limit must be more than what the evaluation has spent, 1.10 USD.')
    expect(limitProblem('1', '1.10', month())).toBe('The limit must be more than what the evaluation has spent, 1.10 USD.')
    expect(limitProblem('1.11', '1.10', month())).toBeNull()
  })

  it('says the spent before the ceiling', () => {
    expect(limitProblem('1.00', '1.10', month({ ceiling: '10.00', left: '0.00' }))).toBe('The limit must be more than what the evaluation has spent, 1.10 USD.')
  })

  it('refuses a limit that would pass the month\'s ceiling, by what it may still spend', () => {
    const capped = month({ ceiling: '10.00', left: '6.10' })
    expect(limitProblem('7', '0.00', capped)).toBe("A limit of 7.00 USD would pass the month's ceiling: 6.10 USD is left of 10.00 USD.")
    expect(limitProblem('6.11', '0.00', capped)).toBe("A limit of 6.11 USD would pass the month's ceiling: 6.10 USD is left of 10.00 USD.")
    expect(limitProblem('6.10', '0.00', capped)).toBeNull()
    // A replay counts only what it may still spend: 7.20 − 1.10 = 6.10.
    expect(limitProblem('7.20', '1.10', capped)).toBeNull()
    expect(limitProblem('7.21', '1.10', capped)).toBe("A limit of 7.21 USD would pass the month's ceiling: 6.10 USD is left of 10.00 USD.")
  })

  it('compares in cents, where a float would not: 0.30 left takes 0.10 + 0.20', () => {
    expect(limitProblem('0.30', '0.00', month({ ceiling: '0.30', left: '0.30' }))).toBeNull()
    expect(limitProblem('0.31', '0.01', month({ ceiling: '0.30', left: '0.30' }))).toBeNull()
  })

  it('refuses everything when nothing is left', () => {
    expect(limitProblem('0.01', '0.00', month({ ceiling: '10.00', left: '0.00' }))).toBe("A limit of 0.01 USD would pass the month's ceiling: 0.00 USD is left of 10.00 USD.")
  })
})

describe('editsReason', () => {
  // Fails without: the reason naming the verbs of the buttons that are there, Run first.
  it('says which buttons unsaved edits hold back', () => {
    const all = { run: true, evaluate: true, activate: true }

    expect(editsReason(true, all)).toBe('Save or discard your edits to run, evaluate or activate.')
    expect(editsReason(true, { ...all, activate: false })).toBe('Save or discard your edits to run or evaluate.')
    expect(editsReason(true, { ...all, evaluate: false })).toBe('Save or discard your edits to run or activate.')
    expect(editsReason(true, { ...all, run: false })).toBe('Save or discard your edits to evaluate or activate.')
    expect(editsReason(true, { run: true, evaluate: false, activate: false })).toBe('Save or discard your edits to run.')
    expect(editsReason(true, { run: false, evaluate: false, activate: true })).toBe('Save or discard your edits to activate.')
    expect(editsReason(true, { run: false, evaluate: false, activate: false })).toBeNull()
    expect(editsReason(false, all)).toBeNull()
  })
})

describe('playButton', () => {
  it('plays an evaluation, or replays the plays that are missing', () => {
    expect(playButton(false, 375)).toBe('Play the evaluation')
    expect(playButton(true, 163)).toBe('Replay 163 plays')
    expect(playButton(true, 1)).toBe('Replay 1 play')
    expect(playButton(true, 0)).toBe('Settle the evaluation')
    expect(playButton(false, 0)).toBe('Play the evaluation')
  })
})

describe('dialogHeading', () => {
  const replay = { evaluation: { id: 13 }, version: { number: 2 }, flow: 'support' }

  it('names a version to evaluate', () => {
    expect(dialogHeading({ version: { id: 7, number: 2 }, flow: 'support' }, null)).toBe('Evaluate version 2?')
    expect(dialogHeading({ version: { id: 7, number: 2 }, flow: 'support' }, { plays: 0 })).toBe('Evaluate version 2?')
  })

  it('follows the target for a replay until the estimate is read', () => {
    expect(dialogHeading(replay, null)).toBe('Replay evaluation 13?')
    expect(dialogHeading({ ...replay, settle: true }, null)).toBe('Settle evaluation 13?')
  })

  it('follows the estimate once it is read, as the lines and the button do, whatever the target said', () => {
    expect(dialogHeading(replay, { plays: 0 })).toBe('Settle evaluation 13?')
    expect(dialogHeading(replay, { plays: 12 })).toBe('Replay evaluation 13?')
    expect(dialogHeading({ ...replay, settle: true }, { plays: 12 })).toBe('Replay evaluation 13?')
    expect(dialogHeading({ ...replay, settle: true }, { plays: 0 })).toBe('Settle evaluation 13?')
  })
})

describe('isEstimate', () => {
  it('knows the estimate\'s shape, with or without a refusal', () => {
    expect(isEstimate(shape())).toBe(true)
    expect(isEstimate({ message: 'Refused.', ...shape({ refusal: 'Refused.', running: 14 }) })).toBe(true)
  })

  it('knows what is not one', () => {
    expect(isEstimate(null)).toBe(false)
    expect(isEstimate({ message: 'Refused.' })).toBe(false)
    expect(isEstimate({ ...shape(), month: null })).toBe(false)
    expect(isEstimate({ ...shape(), limit: 'x' })).toBe(false)
    expect(isEstimate({ ...shape(), worker: 'yes' })).toBe(false)
  })
})

describe('estimateFailure', () => {
  it('says an ended session and a refused permission in the page\'s words, with nothing to read again', () => {
    expect(estimateFailure(401)).toEqual({ message: 'Your session has ended: reload the page to evaluate.', again: false })
    expect(estimateFailure(419)).toEqual({ message: 'Your session has ended: reload the page to evaluate.', again: false })
    expect(estimateFailure(403)).toEqual({ message: 'You may not evaluate.', again: false })
  })

  it('offers to read it again otherwise', () => {
    expect(estimateFailure(500)).toEqual({ message: 'The estimate could not be read.', again: true })
    expect(estimateFailure(0)).toEqual({ message: 'The estimate could not be read.', again: true })
  })
})

describe('startRefusal', () => {
  it('says an ended session and a refused permission in the page\'s words', () => {
    expect(startRefusal(419, { message: 'CSRF token mismatch.' })).toEqual({ kind: 'said', message: 'Your session has ended: reload the page to evaluate.', open: null })
    expect(startRefusal(401, null)).toEqual({ kind: 'said', message: 'Your session has ended: reload the page to evaluate.', open: null })
    expect(startRefusal(403, { message: 'This action is unauthorized.' })).toEqual({ kind: 'said', message: 'You may not evaluate.', open: null })
  })

  it('says a refused limit under the field', () => {
    expect(startRefusal(422, { message: 'Write the limit as a number of USD with a point, such as 2.50.' })).toEqual({
      kind: 'field',
      message: 'Write the limit as a number of USD with a point, such as 2.50.',
    })
  })

  it('carries a new estimate with its message', () => {
    const body = { message: 'The estimate has changed since it was shown: read it again.', ...shape() }
    const refusal = startRefusal(409, body)
    expect(refusal.kind).toBe('estimate')
    expect(refusal.message).toBe('The estimate has changed since it was shown: read it again.')
    expect(refusal.kind === 'estimate' ? refusal.estimate.plays : null).toBe(20)
  })

  it('says a refusal with no estimate as it is', () => {
    expect(startRefusal(409, { message: 'Refused.' })).toEqual({ kind: 'said', message: 'Refused.', open: null })
  })

  it('names the evaluation the queue could not take', () => {
    const message = 'The evaluation could not be handed to the queue, so nothing was played: Connection refused'
    expect(startRefusal(503, { message, evaluation: { id: 13, status: 'error' } })).toEqual({ kind: 'said', message, open: 13 })
  })

  it('is never silent', () => {
    expect(startRefusal(404, null)).toEqual({ kind: 'said', message: 'The evaluation could not be started.', open: null })
    expect(startRefusal(422, { message: '' })).toEqual({ kind: 'field', message: 'The evaluation could not be started.' })
  })

  // Fails without: the server's sentence at every status that is a refusal, and a sentence of its own where there is none.
  it.each([404, 409, 413, 429])('says a %i in the server\'s sentence, else in its own', (status) => {
    expect(startRefusal(status, { message: 'As the server says it.' })).toEqual({ kind: 'said', message: 'As the server says it.', open: null })
    expect(startRefusal(status, null)).toEqual({ kind: 'said', message: 'The evaluation could not be started.', open: null })
  })

  // Fails without: a 409 with the estimate and a 503 with the evaluation told by what they carry, also with no sentence.
  it('says an estimate and a named evaluation that come with no sentence in its own', () => {
    expect(startRefusal(409, shape())).toEqual({ kind: 'estimate', message: 'The evaluation could not be started.', estimate: shape() })
    expect(startRefusal(503, { evaluation: { id: 13 } })).toEqual({ kind: 'said', message: 'The evaluation could not be started.', open: 13 })
  })

  // Fails without: a lost answer read as an evaluation that may be playing, a 503 that names none among them.
  it.each([...NO_ANSWERS, [503, { message: 5, evaluation: { id: 'x' } }] as const])('says that the evaluation may have been started where no answer came (%i, %j)', (status, body) => {
    expect(startRefusal(status, body)).toEqual({ kind: 'said', message: 'No answer came: the evaluation may have been started. Look at the evaluations before starting it again.', open: null })
  })
})

describe('NO_WORKER', () => {
  it('is the sentence the command follows', () => {
    expect(NO_WORKER).toBe('This application has no queue worker to play an evaluation. Run it from the console:')
  })
})

// Fails without: each call the plays make said with the version played, and once that their cost is the evaluation's.
it.each([
  ['no call', [], []],
  [
    'one call',
    [{ node: 'note', flow: { name: 'Customer note' }, version: 5 }],
    ['Each play that reaches the node note plays Customer note, version 5, for real and outside its fences, unless its case says how that call ends.', "What that costs is part of this evaluation's cost and of its limit."],
  ],
  [
    'two calls',
    [{ node: 'note', flow: { name: 'Customer note' }, version: 5 }, { node: 'stock', flow: { name: 'Restock' }, version: 2 }],
    [
      'Each play that reaches the node note plays Customer note, version 5, for real and outside its fences, unless its case says how that call ends.',
      'Each play that reaches the node stock plays Restock, version 2, for real and outside its fences, unless its case says how that call ends.',
      "What that costs is part of this evaluation's cost and of its limit.",
    ],
  ],
])('says which called flows an evaluation plays for real: %s', (_, calls, lines) => {
  expect(playsForReal(calls)).toEqual(lines)
})
