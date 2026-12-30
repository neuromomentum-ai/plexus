import { describe, expect, it } from 'vitest'
import { bracketedCode, failedNodes, failureReason, failureWords, reasonWords, shortReason, wentOnFrom } from './failures'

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
    ['ended', 'a step of the flow ended it'],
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

describe('a run a step ended', () => {
  // Fails without: words for the code ended, which the band would show as stored with no code in brackets.
  it('brackets the code beside its words', () => {
    expect(bracketedCode('ended')).toBe('ended')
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

describe('failureReason', () => {
  // Fails without: failureReason(), which takes the class name off the stored error.
  it.each([
    ['RuntimeException: no', 'no'],
    ['A\\B\\AgentFailed: The provider answered 529.', 'The provider answered 529.'],
    ['The run did not end in time.', 'The run did not end in time.'],
    [null, ''],
  ])('reads %s as the reason', (error, reason) => {
    expect(failureReason(error)).toBe(reason)
  })
})

describe('shortReason', () => {
  const words = 'x'.repeat(100)

  // Fails without: shortReason(), which cuts a reason longer than 120 characters at a space, else at 120.
  it.each([
    ['120 characters', 'x'.repeat(120), 'x'.repeat(120)],
    ['121 with a space', `${words} ${'y'.repeat(20)}`, `${words}…`],
    ['121 with no space', 'x'.repeat(121), `${'x'.repeat(120)}…`],
    ['a surrogate pair at the cut', `${'x'.repeat(119)}😀y`, `${'x'.repeat(119)}…`],
  ])('reads %s', (_, reason, short) => {
    expect(shortReason(reason)).toBe(short)
  })
})

describe('failedNodes', () => {
  const step = (node_id: string, port: string | null, failure: string | null) => ({ node_id, port, failure })

  // Fails without: the steps the run went on from, and where a failed run failed, told apart from a try that passed later.
  it('marks a step gone on from and the step a run failed at, and no other', () => {
    const steps = [step('flaky', null, 'provider'), step('flaky', 'out', null), step('summarize', 'error', 'provider'), step('notify', null, 'node')]

    expect([...failedNodes('failed', steps)]).toEqual(['summarize', 'notify'])
    expect([...failedNodes('running', steps)]).toEqual(['summarize'])
    expect([...failedNodes('failed', [steps[2]!, step('give_up', '', null)])]).toEqual(['summarize'])
  })

  // Fails without: a step its loop skipped kept on the map, though the sentence of the port `error` is not said of it.
  it('marks a step that its loop skipped, which went on by no port', () => {
    const steps = [{ ...step('summarize', 'error', 'provider'), skipped: true as const }, step('fetch', 'error', 'provider')]

    expect([...failedNodes('done', steps)]).toEqual(['fetch', 'summarize'])
    expect(wentOnFrom('done', steps)).toEqual(['fetch'])
  })

  // Fails without: the step of a stopped run left unmarked, the steps gone on from before it still marked.
  it('marks no step a person stopped at', () => {
    expect([...failedNodes('failed', [step('summarize', 'error', 'provider'), step('review', null, 'stopped')])]).toEqual(['summarize'])
  })
})
