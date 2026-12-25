import { describe, expect, it } from 'vitest'
import { bracketedCode, failureWords, reasonWords } from './failures'

describe('failureWords', () => {
  it.each([
    ['provider', "the model's provider"],
    ['structure', 'an answer not in the shape asked for'],
    ['size', 'too much to send to the model'],
    ['node', 'an error in a node'],
    ['limit', 'a limit of steps or time'],
    ['queue', 'the queue did not take it'],
    ['expired', 'it waited too long on the queue'],
    ['rate', 'a limit of runs'],
    ['budget', 'its budget was spent'],
    ['resting', "the provider's rest"],
    ['unpriced', 'a model with no price'],
    ['overlap', 'the run before it had not ended'],
    ['chain', 'the chain of runs reached its depth'],
    ['chain_budget', "the chain's budget was spent"],
    ['input', 'its input did not fit'],
  ])('says %s in words', (code, words) => {
    expect(failureWords(code)).toBe(words)
  })

  it('returns a code it does not know as stored', () => {
    expect(failureWords('gone_wrong')).toBe('gone_wrong')
    expect(failureWords('constructor')).toBe('constructor')
  })

  it('says nothing for null, undefined and an empty code', () => {
    expect(failureWords(null)).toBe('')
    expect(failureWords(undefined)).toBe('')
    expect(failureWords('')).toBe('')
  })
})

describe('a stopped run', () => {
  // Fails without: bracketedCode is not there.
  it('says stopped, and brackets a code only when its words are another', () => {
    expect(failureWords('stopped')).toBe('stopped')
    expect(bracketedCode('stopped')).toBeNull()
    expect(bracketedCode('budget')).toBe('budget')
    expect(bracketedCode(null)).toBeNull()
  })
})

describe('reasonWords', () => {
  // Fails without: a reason beside a failure and a refusal alone, and none beside a run that expired.
  it('gives the reason of a run that failed or was refused', () => {
    expect(reasonWords('failed', 'provider')).toBe("the model's provider")
    expect(reasonWords('refused', 'chain_budget', false)).toBe("the chain's budget was spent")
    expect(reasonWords('failed', 'expired', true)).toBe('')
    expect(reasonWords('done', 'provider')).toBe('')
    expect(reasonWords('failed', null)).toBe('')
  })
})
