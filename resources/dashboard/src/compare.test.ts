import { describe, expect, it } from 'vitest'
import { compareWords, judgeLine, readCompared } from './compare'

describe('readCompared', () => {
  it('reads what the engine writes', () => {
    expect(
      readCompared({
        with: 4,
        cases_hash: 'abc',
        better: [{ id: 'c1', before: '1/5', after: '4/5' }],
        worse: [{ id: 'c2', before: '5/5', after: '3/5' }],
      }),
    ).toEqual({
      withId: 4,
      casesHash: 'abc',
      better: [{ id: 'c1', before: '1/5', after: '4/5' }],
      worse: [{ id: 'c2', before: '5/5', after: '3/5' }],
    })
  })

  it('reads empty lists as nothing moved', () => {
    expect(readCompared({ with: 4, better: [], worse: [] })).toEqual({ withId: 4, casesHash: null, better: [], worse: [] })
  })

  it('leaves out a line that is not one', () => {
    expect(readCompared({ better: [{ id: 'c1' }, 7, null, { id: 'c2', before: '0/1', after: '1/1' }], worse: [] })?.better).toEqual([
      { id: 'c2', before: '0/1', after: '1/1' },
    ])
  })

  it.each([[null], [undefined], ['text'], [7], [[]], [{}], [{ better: 'x', worse: 3 }]])('reads %j as nothing to compare with', (stored) => {
    expect(readCompared(stored)).toBeNull()
  })
})

describe('compareWords', () => {
  const none = 'Nothing to compare with: when this was played, Support had no active version with a finished evaluation of its own.'
  const made = (extra: Record<string, unknown> = {}) => ({ with: 4, better: [], worse: [], ...extra })

  it.each([[null], [undefined], ['text'], [{}], [{ better: 'x' }]])('says there was nothing to compare with for %j', (stored) => {
    const words = compareWords(stored, 'h1', 'Support', 'failed')
    expect(words.empty).toBe(none)
    expect(words.compared).toBeNull()
    expect(words.differentSet).toBeNull()
  })

  it('has no second sentence when the case set is the same', () => {
    const words = compareWords(made({ cases_hash: 'h1' }), 'h1', 'Support', 'passed')
    expect(words.empty).toBeNull()
    expect(words.compared?.withId).toBe(4)
    expect(words.differentSet).toBeNull()
  })

  it('says the case set differs when the hashes differ', () => {
    expect(compareWords(made({ cases_hash: 'h2' }), 'h1', 'Support', 'failed').differentSet).toBe(
      'It was played with a different case set, so this compares different questions.',
    )
  })

  it('has no second sentence without a stored case set hash, or without our own', () => {
    expect(compareWords(made(), 'h1', 'Support', 'failed').differentSet).toBeNull()
    expect(compareWords(made({ cases_hash: 'h2' }), null, 'Support', 'failed').differentSet).toBeNull()
  })
})

describe('compareWords before the evaluation ends', () => {
  it('says the comparison is made at the end while the evaluation runs', () => {
    expect(compareWords(null, 'h1', 'Support', 'running')).toEqual({
      empty: 'The comparison is made when the evaluation ends.',
      compared: null,
      differentSet: null,
    })
  })

  it('says none was made when the evaluation was closed as an error with nothing stored', () => {
    expect(compareWords(null, 'h1', 'Support', 'error').empty).toBe('No comparison was made: the evaluation was closed as an error.')
  })

  it('reads a comparison stored for an evaluation that ended in an error', () => {
    expect(compareWords({ with: 4, better: [], worse: [] }, 'h1', 'Support', 'error').compared?.withId).toBe(4)
  })
})

describe('judgeLine', () => {
  it('names the judge when one was asked', () => {
    expect(judgeLine('judge-1', 4, 'failed')).toBe('judge-1')
    expect(judgeLine('judge-1', 1, 'running')).toBe('judge-1')
  })

  it('says it is not known yet while nothing has been played', () => {
    expect(judgeLine(null, 0, 'running')).toBe('Not known yet')
  })

  it('says there was no judge otherwise', () => {
    expect(judgeLine(null, 0, 'error')).toBe('No judge was asked')
    expect(judgeLine(null, 3, 'running')).toBe('No judge was asked')
    expect(judgeLine(null, 4, 'passed')).toBe('No judge was asked')
  })
})
