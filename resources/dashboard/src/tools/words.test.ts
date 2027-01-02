import { describe, expect, it } from 'vitest'
import { callArguments, callAside, callNote, limitsLine, NO_LIMIT, takesWords, toolOptionLines } from './words'
import type { StepToolCall, ToolArgument, ToolLimitValues } from './types'

const limits = (set: Partial<ToolLimitValues>): ToolLimitValues => ({ most_calls: null, call_usd: null, evaluated: true, instead: null, ...set })
const takes = (...names: string[]): ToolArgument[] => names.map((name) => ({ name, description: null, type: 'string', required: false }))

describe('the words of a tool', () => {
  // Fails without: each limit as its own part, in one order, a price as it was typed
  it.each([
    [limits({ most_calls: 1 }), 'At most 1 call a run'],
    [limits({ most_calls: 1500 }), 'At most 1,500 calls a run'],
    [limits({ call_usd: 0 }), 'counted as 0 USD a call'],
    [limits({ call_usd: 0.002 }), 'counted as 0.002 USD a call'],
    [limits({ call_usd: 0.000001 }), 'counted as 0.000001 USD a call'],
    [limits({ most_calls: 5, call_usd: 1.5, evaluated: false, instead: 'Sent.' }), 'At most 5 calls a run · counted as 1.5 USD a call · not called in evaluations'],
    [null, null],
  ])('says %o as %s', (of, line) => {
    expect(limitsLine(of)).toBe(line)
  })

  it('has a sentence for a tool with no limit', () => {
    expect(NO_LIMIT).toBe('No limit of its own.')
  })

  // Fails without: a tool that takes nothing told from one whose arguments cannot be read
  it.each([
    [takes('topic', 'language'), 'Takes topic and language. Gives a text.'],
    [[], 'Takes nothing. Gives a text.'],
    [null, 'What it takes cannot be read here. Gives a text.'],
  ])('says what it takes', (named, words) => {
    expect(takesWords(named)).toBe(words)
  })
})

describe('what the form of an agent says under a tool', () => {
  const SET = { most_calls: 2, call_usd: null, evaluated: false, instead: 'x', set_at: null }

  // Fails without: the tool's description kept to three lines, then its limits whole, each only where there is one.
  it.each([
    ['both', { description: 'Looks a topic up.', limits: SET }, [['Looks a topic up.', true], ['At most 2 calls a run · not called in evaluations', false]]],
    ['a tool with no limit', { description: 'Looks a topic up.', limits: null }, [['Looks a topic up.', true]]],
    ['a tool that says nothing of itself', { description: null, limits: SET }, [['At most 2 calls a run · not called in evaluations', false]]],
    ['neither', { description: null, limits: null }, []],
    ['a tool the application no longer has', null, []],
  ])('says %s', (_, detail, said) => {
    expect(toolOptionLines(detail).map((line) => [line.parts.join(''), line.clamp])).toEqual(said)
  })
})

describe('what a run says of a call', () => {
  const call = (more: Partial<StepToolCall> = {}): StepToolCall => ({ name: 'look_up', arguments: { topic: 'a' }, result: 'Found.', failed: false, refused: null, cost_usd: null, duration_ms: 1310, most_calls: null, ...more })

  // Fails without: the time and the price of a call that was made, and the words of one that was not.
  it.each([
    ['a call', {}, '1.31 s', null],
    ['a priced one', { cost_usd: '0.002000' }, '1.31 s · counted as 0.002 USD', null],
    ['one of an older run', { duration_ms: null }, '', null],
    ['one with no result that nothing else is known of', { result: null, duration_ms: null }, '', 'It gave no result: the tool was not run, or it failed.'],
    ['one that gave nothing', { result: null }, '1.31 s', null],
    ['a failed one', { failed: true }, '1.31 s', 'The tool failed. The model was told so and went on.'],
    ['one past a limit of one', { refused: 'limit', most_calls: 1, duration_ms: null }, 'not called', 'Not called: this tool may be called at most once in a run. The model was told so and went on.'],
    ['one past a limit of two', { refused: 'limit', most_calls: 2 }, 'not called', 'Not called: this tool may be called at most 2 times in a run. The model was told so and went on.'],
    ['one an evaluation answered', { refused: 'evaluation' }, 'not called', 'Not called in this evaluation. The step was given this text instead:'],
    // Fails without: the sentence of a call not made because the limits could not be read; it would stand with no reason.
    ['one whose limits could not be read', { refused: 'unread' }, 'not called', 'Not called: the limits of this tool could not be read. The model was told so and went on.'],
  ] as const)('says %s', (_, more, aside, note) => {
    expect([callAside(call(more)), callNote(call(more))]).toEqual([aside, note])
  })

  // Fails without: the arguments on one line, a list and a group by their parts.
  it('says the arguments on one line', () => {
    expect(callArguments({ topic: 'a', gift: true, tags: ['x', 'y'], placed: { from: 'b' } })).toBe('topic: a · gift: Yes · tags: x, y · placed: from b')
    expect(callArguments({})).toBeNull()
    expect(callArguments(null)).toBeNull()
  })
})
