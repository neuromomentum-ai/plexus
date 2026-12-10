import { describe, expect, it } from 'vitest'
import type { EvaluationComparison } from '../types'
import { againstHeading, againstNotes, comparable, countedOverruled, history, legendOf, optionWords, statusWords, withOf } from './against'

const comparison = (over: Partial<EvaluationComparison> = {}): EvaluationComparison => ({
  with: { id: 3, version: { id: 8, number: 2 }, status: 'failed', finished_at: '2026-11-28T09:00:00+00:00', overruled: 0 },
  same_version: false,
  same_cases: true,
  before: true,
  better: [],
  worse: [],
  overruled: 0,
  ...over,
})

describe('againstHeading', () => {
  it('names the evaluation and its version', () => {
    for (const before of [true, false, null]) {
      expect(againstHeading(comparison({ before }))).toBe('Against evaluation 3 of version 2')
    }
  })

  it('says the same version was played before when the API says the other was played before this one', () => {
    expect(againstHeading(comparison({ same_version: true, before: true }))).toBe('Against evaluation 3, the same version played before')
  })

  it('says only that it is of the same version when the other finished after this one began, or it is not known', () => {
    expect(againstHeading(comparison({ same_version: true, before: false }))).toBe('Against evaluation 3, also of version 2')
    expect(againstHeading(comparison({ same_version: true, before: null }))).toBe('Against evaluation 3, also of version 2')
  })

  it('reads no date: it says what the API says, a shared second counting only for the one that began first', () => {
    const same = comparison({ same_version: true, before: true })
    same.with.finished_at = null

    expect(againstHeading(same)).toBe('Against evaluation 3, the same version played before')
  })
})

describe('legendOf', () => {
  it('says which evaluation each side of a line is', () => {
    expect(legendOf(comparison())).toBe('Each line reads: evaluation 3, then this one.')
  })
})

describe('againstNotes', () => {
  it('says the questions differ when the case sets do, as "Against the active version" says it', () => {
    expect(againstNotes(comparison({ same_cases: false }))).toEqual(['It was played with a different case set, so this compares different questions.'])
  })

  it('says nothing when the case sets are one, or when it is not known', () => {
    expect(againstNotes(comparison({ same_cases: true }))).toEqual([])
    expect(againstNotes(comparison({ same_cases: null }))).toEqual([])
  })
})

describe('countedOverruled', () => {
  it('says of each evaluation compared that has overrules that it counts them as passed, the other first', () => {
    expect(countedOverruled([{ id: 5, overruled: 1 }, { id: 7, overruled: 2 }])).toEqual([
      'Evaluation 5 counts 1 play overruled as passed.',
      'Evaluation 7 counts 2 plays overruled as passed.',
    ])
  })

  it('says nothing of an evaluation with none', () => {
    expect(countedOverruled([{ id: 5, overruled: 0 }, { id: 7, overruled: 1200 }])).toEqual(['Evaluation 7 counts 1,200 plays overruled as passed.'])
    expect(countedOverruled([{ id: 5, overruled: 0 }, { id: 7, overruled: 0 }])).toEqual([])
  })
})

describe('statusWords', () => {
  it('words each status the engine stores, and reads any other as not passed', () => {
    expect(statusWords('passed')).toBe('passed')
    expect(statusWords('failed')).toBe('not passed')
    expect(statusWords('error')).toBe('ended in an error')
    expect(statusWords('running')).toBe('being played')
    expect(statusWords('<b>odd</b>')).toBe('not passed')
  })
})

describe('comparable', () => {
  it('is true only of an evaluation that ended as passed or failed', () => {
    expect(comparable('passed')).toBe(true)
    expect(comparable('failed')).toBe(true)
    expect(comparable('running')).toBe(false)
    expect(comparable('error')).toBe(false)
    expect(comparable('')).toBe(false)
  })
})

describe('optionWords', () => {
  it('names an evaluation of the chooser by its id, version and status', () => {
    expect(optionWords({ id: 4, version: { number: 3 }, status: 'passed' })).toBe('Evaluation 4, version 3, passed')
    expect(optionWords({ id: 1, version: { number: 1 }, status: 'failed' })).toBe('Evaluation 1, version 1, not passed')
  })
})

describe('history', () => {
  const ev = (id: number, status: string) => ({ id, status })

  it('says nothing of none, nor of one: the verdict line says it', () => {
    expect(history([], 0)).toBeNull()
    expect(history([ev(1, 'passed')], 1)).toBeNull()
  })

  it('words more, oldest first, joined by "then"', () => {
    expect(history([ev(1, 'passed'), ev(2, 'failed'), ev(3, 'error'), ev(4, 'running')], 4)).toBe(
      'Evaluated 4 times: passed, then not passed, then ended in an error, then being played.',
    )
  })

  it('reads a status it does not know as not passed', () => {
    expect(history([ev(1, 'odd'), ev(2, 'passed')], 2)).toBe('Evaluated 2 times: not passed, then passed.')
  })

  it('says it shows the latest only when there are more than it was given', () => {
    const latest = Array.from({ length: 20 }, (_, i) => ev(i + 4, 'passed'))

    expect(history(latest, 23)).toBe(`Evaluated 23 times: … ${Array(20).fill('passed').join(', then ')} (the latest 20 of 23).`)
  })

  it('counts what it was given when the count says less', () => {
    expect(history([ev(1, 'passed'), ev(2, 'passed')], 0)).toBe('Evaluated 2 times: passed, then passed.')
  })

  it('reads the latest evaluation as abandoned when it is the one given as abandoned and is running', () => {
    expect(history([ev(1, 'passed'), ev(2, 'running')], 2, 2)).toBe('Evaluated 2 times: passed, then abandoned.')
  })

  it('reads as before with no abandoned evaluation, or one that is not running', () => {
    expect(history([ev(1, 'passed'), ev(2, 'running')], 2, null)).toBe('Evaluated 2 times: passed, then being played.')
    expect(history([ev(1, 'passed'), ev(2, 'running')], 2, 1)).toBe('Evaluated 2 times: passed, then being played.')
  })

  it('puts the thousands apart', () => {
    expect(history([ev(1, 'passed'), ev(2, 'failed')], 1234)).toBe('Evaluated 1,234 times: … passed, then not passed (the latest 2 of 1,234).')
  })
})

describe('withOf', () => {
  it('reads the address\'s last "with" as given, text and all', () => {
    expect(withOf({ with: '7' })).toBe('7')
    expect(withOf({ with: ['2', '9'] })).toBe('9')
    expect(withOf({ with: '<img src=x>' })).toBe('<img src=x>')
  })

  it('is null when there is none to read', () => {
    expect(withOf({})).toBeNull()
    expect(withOf({ with: '' })).toBeNull()
    expect(withOf({ with: null })).toBeNull()
    expect(withOf({ with: [] })).toBeNull()
  })
})
