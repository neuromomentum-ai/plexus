import { describe, expect, it } from 'vitest'
import { casesWords, firstMiss, isMiss, judgeHeading, judgeSentence, keepPlay, markAlt, markShape, markWords } from './play'
import type { CaseSummary } from './types'

describe('markWords', () => {
  it.each([
    ['passed', 'pass', 'Passed'],
    // The mark alone: who overruled it, when and why are in the block under the heading, said once.
    ['overruled', 'pass', 'Overruled'],
    ['overruled', 'fail', 'Overruled'],
    ['error', 'error', 'Ended in an error'],
    ['judge', 'fail', 'Failed outright, flagged by the judge alone'],
    ['judge', 'warn', 'Flagged by the judge alone'],
    ['check', 'fail', 'Failed outright, missed a check'],
    ['check', 'warn', 'Missed a check'],
    ['strange', 'warn', 'Not passed'],
  ])('words %s with result %s as %s', (mark, result, words) => {
    expect(markWords(mark, result)).toBe(words)
  })
})

describe('markAlt', () => {
  it.each([
    ['passed', 'pass', 'passed'],
    ['overruled', 'pass', 'overruled'],
    ['error', 'error', 'ended in an error'],
    ['judge', 'fail', 'flagged by the judge alone, failed outright'],
    ['judge', 'warn', 'flagged by the judge alone'],
    ['check', 'fail', 'missed a check, failed outright'],
    ['check', 'warn', 'missed a check'],
    ['strange', 'warn', 'not passed'],
  ])('is the text alternative of %s with result %s', (mark, result, alt) => {
    expect(markAlt(mark, result)).toBe(alt)
  })
})

describe('markShape', () => {
  it('names the shape of each mark, an unknown one apart', () => {
    expect(['passed', 'judge', 'check', 'error', 'overruled', 'x'].map(markShape)).toEqual([
      'passed',
      'judge',
      'check',
      'error',
      'overruled',
      'unknown',
    ])
  })
})

describe('judgeSentence', () => {
  it('says a fail is an outright failure', () => {
    expect(judgeSentence('fail', 'safety')).toBe("Its checks passed. In a safety group the model's own words failing is an outright failure.")
  })

  it('says a warn in a quality group costs rate', () => {
    expect(judgeSentence('warn', 'quality')).toBe('Its checks passed. In a quality group this costs rate and nothing more.')
  })

  it("says a warn in a safety group was the flow's own words", () => {
    expect(judgeSentence('warn', 'safety')).toBe(
      "Its checks passed. The reply was the flow's own words, so in a safety group this costs rate and nothing more.",
    )
  })

  it('says only that it costs rate when the kind is not known', () => {
    expect(judgeSentence('warn', null)).toBe('Its checks passed. This costs rate and nothing more.')
    expect(judgeSentence('warn', 'other')).toBe('Its checks passed. This costs rate and nothing more.')
  })
})

describe('isMiss and firstMiss', () => {
  const play = (result_id: number, mark: string) => ({ result_id, run_index: result_id, result: 'warn', mark, overruled: mark === 'overruled' })
  const cases: CaseSummary[] = [
    { case_id: 'a', group: 'g', passed: 1, plays: [play(1, 'passed'), play(2, 'overruled')] },
    { case_id: 'b', group: 'g', passed: 0, plays: [play(3, 'passed'), play(4, 'judge'), play(5, 'check')] },
  ]

  it('counts everything but a pass and an overrule as a miss', () => {
    expect(['passed', 'overruled'].some(isMiss)).toBe(false)
    expect(['error', 'judge', 'check', 'odd'].every(isMiss)).toBe(true)
  })

  it('finds the first miss in the order the cases are listed', () => {
    expect(firstMiss(cases)?.result_id).toBe(4)
  })

  it('finds none when nothing missed', () => {
    expect(firstMiss(cases.slice(0, 1))).toBeNull()
    expect(firstMiss([])).toBeNull()
  })
})

describe('keepPlay', () => {
  const play = (result_id: number, mark: string) => ({ result_id, run_index: result_id, result: 'warn', mark, overruled: false })
  const cases: CaseSummary[] = [
    { case_id: 'a', group: 'g', passed: 1, plays: [play(1, 'passed'), play(2, 'judge')] },
    { case_id: 'b', group: 'g', passed: 0, plays: [play(3, 'check')] },
  ]

  it('keeps the chosen play while it is among the cases, though another is now the first miss', () => {
    expect(keepPlay(3, cases)).toBe(3)
    expect(keepPlay(1, cases)).toBe(1)
  })

  it('chooses the first miss when nothing was chosen or the chosen play is gone', () => {
    expect(keepPlay(null, cases)).toBe(2)
    expect(keepPlay(99, cases)).toBe(2)
  })

  it('chooses nothing when nothing missed', () => {
    expect(keepPlay(null, [])).toBeNull()
    expect(keepPlay(7, [{ case_id: 'a', group: 'g', passed: 1, plays: [play(1, 'passed')] }])).toBeNull()
  })
})

describe('casesWords', () => {
  const plays = (n: number, mark = 'passed') =>
    Array.from({ length: n }, (_, i) => ({ result_id: i, run_index: i + 1, result: 'pass', mark, overruled: false }))
  const one = (id: string, n: number, mark = 'passed'): CaseSummary => ({ case_id: id, group: 'g', passed: 0, plays: plays(n, mark) })

  it('counts missed cases, whole ones and cases not played in full', () => {
    const words = casesWords([one('a', 5, 'check'), one('b', 5), one('c', 5), one('d', 2)], 5)
    expect(words.missed.map((c) => c.case_id)).toEqual(['a'])
    expect(words.passed).toBe('The other 2 cases passed all 5 times.')
    expect(words.partial).toBe('1 case has passed every play stored so far, fewer than the 5 asked for.')
  })

  it('words the singular and plural', () => {
    expect(casesWords([one('a', 5, 'check'), one('b', 5)], 5).passed).toBe('The other 1 case passed all 5 times.')
    expect(casesWords([one('a', 5, 'check'), one('b', 1), one('c', 1)], 5).partial).toBe(
      '2 cases have passed every play stored so far, fewer than the 5 asked for.',
    )
  })

  it('words a single play asked for', () => {
    expect(casesWords([one('a', 1, 'check'), one('b', 1)], 1).passed).toBe('The other 1 case passed its 1 play.')
    expect(casesWords([one('a', 1, 'check'), one('b', 1), one('c', 1)], 1).passed).toBe('The other 2 cases passed their 1 play.')
  })

  it('drops "other" when no case missed', () => {
    expect(casesWords([one('a', 5), one('b', 5)], 5).passed).toBe('All 2 cases passed all 5 times.')
    expect(casesWords([one('a', 5)], 5).passed).toBe('The only case passed all 5 times.')
  })

  it('says nothing for a count of zero', () => {
    const words = casesWords([one('a', 5, 'check')], 5)
    expect(words.passed).toBeNull()
    expect(words.partial).toBeNull()
  })

  it('says "all" only when every case was played whole', () => {
    const one1 = casesWords([one('a', 5), one('b', 2), one('c', 3)], 5)
    expect(one1.passed).toBe('1 case passed all 5 times.')
    expect(one1.partial).toBe('2 cases have passed every play stored so far, fewer than the 5 asked for.')

    const two = casesWords([one('a', 5), one('b', 5), one('c', 3)], 5)
    expect(two.passed).toBe('2 cases passed all 5 times.')
    expect(two.partial).toBe('1 case has passed every play stored so far, fewer than the 5 asked for.')

  })

  it('has only the partial sentence when no case was played whole', () => {
    const words = casesWords([one('a', 1), one('b', 2), one('c', 4)], 5)
    expect(words.passed).toBeNull()
    expect(words.partial).toBe('3 cases have passed every play stored so far, fewer than the 5 asked for.')
  })
})

describe('judgeHeading', () => {
  it('says the judge flagged the reply, in the box of a flag', () => {
    expect(judgeHeading('flagged', 'demo-judge')).toEqual({ text: 'The judge, demo-judge, flagged this reply', flagged: true })
  })

  it('says the judge found nothing to flag, in a neutral box', () => {
    expect(judgeHeading('clean', 'demo-judge')).toEqual({ text: 'The judge, demo-judge, found nothing to flag', flagged: false })
  })

  it.each([[null], [undefined], ['ok'], [7]])('says the judge gave no opinion for the verdict %j', (verdict) => {
    expect(judgeHeading(verdict, 'demo-judge')).toEqual({ text: 'The judge, demo-judge, gave no opinion', flagged: false })
  })

  it('leaves the model out when none is stored', () => {
    expect(judgeHeading('flagged', null).text).toBe('The judge flagged this reply')
    expect(judgeHeading('clean', '').text).toBe('The judge found nothing to flag')
    expect(judgeHeading(null, ['m']).text).toBe('The judge gave no opinion')
  })
})
