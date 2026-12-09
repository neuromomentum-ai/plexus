import { describe, expect, it } from 'vitest'
import { entriesOf, fieldsOf, foldLines, holds, laidOut, placeInThread, playTurns, progress, replyHeading, replyOf, runsBeyond, turnsWithRuns } from './output'

describe('fieldsOf', () => {
  it('gives the keys other than the text and the engine\'s own, in stored order', () => {
    const output = { lang: 'en', text: 'Hello.', fixed: false, kind: 'answer', ended_at: 'answered', route: ['a'], subject: 'Hi' }

    expect(fieldsOf(output)).toEqual([
      { key: 'lang', value: 'en' },
      { key: 'kind', value: 'answer' },
      { key: 'subject', value: 'Hi' },
    ])
  })

  it('keeps a long or nested value as it is', () => {
    const nested = { to: ['a@example.com'], meta: { deep: [1, { two: 2 }] } }

    expect(fieldsOf({ text: 'x', draft: nested, body: 'y'.repeat(500) })).toEqual([
      { key: 'draft', value: nested },
      { key: 'body', value: 'y'.repeat(500) },
    ])
  })

  it('gives nothing for an output with no other field', () => {
    expect(fieldsOf({ text: 'Hello.', fixed: true, ended_at: 'reply', route: [] })).toEqual([])
  })

  it.each([[null], [undefined], ['Hello.'], [3], [true], [[]], [['text', 'kind']]])('gives nothing for %j, which is not an object', (output) => {
    expect(fieldsOf(output)).toEqual([])
  })
})

describe('replyHeading', () => {
  it('says the flow wrote all of a fixed reply', () => {
    expect(replyHeading(true, true)).toBe("All of this is the flow's own words.")
    expect(replyHeading(true, false)).toBe("All of this is the flow's own words.")
    expect(replyHeading(true, null)).toBe("All of this is the flow's own words.")
  })

  it("calls some of it the model's words only when the run called a model", () => {
    expect(replyHeading(false, true)).toBe("Some of this is the model's own words.")
  })

  it('says only that some of it was filled in when no model was called, or it is not known', () => {
    expect(replyHeading(false, false)).toBe("Some of this was filled in during the run: it is not all the flow's own words.")
    expect(replyHeading(false, null)).toBe("Some of this was filled in during the run: it is not all the flow's own words.")
  })

  it('says nothing when whose words they are is not known', () => {
    expect(replyHeading(null, true)).toBeNull()
    expect(replyHeading(null, null)).toBeNull()
  })
})

describe('replyOf', () => {
  it('gives the text and the other fields', () => {
    expect(replyOf({ text: 'Hello.', kind: 'answer', fixed: false })).toEqual({
      text: 'Hello.',
      fields: [{ key: 'kind', value: 'answer' }],
      whole: null,
      said: null,
    })
  })

  it('says the output holds no text when only other fields are there', () => {
    expect(replyOf({ kind: 'decline', ended_at: 'x' })).toEqual({
      text: null,
      fields: [{ key: 'kind', value: 'decline' }],
      whole: null,
      said: 'The output holds no text.',
    })
    expect(replyOf({ text: '', kind: 'decline' }).said).toBe('The output holds no text.')
  })

  it('says no reply was recorded for an empty or missing output', () => {
    for (const output of [null, undefined, [], {}, { text: '' }, { fixed: true, ended_at: 'reply', route: [] }]) {
      expect(replyOf(output)).toEqual({ text: null, fields: [], whole: null, said: 'No reply was recorded.' })
    }
  })

  it('shows a text that is not a string among the fields, so nothing stored is hidden', () => {
    expect(replyOf({ text: { parts: ['a'] }, kind: 'answer' })).toEqual({
      text: null,
      fields: [
        { key: 'text', value: { parts: ['a'] } },
        { key: 'kind', value: 'answer' },
      ],
      whole: null,
      said: 'The output holds no text.',
    })
  })

  it('gives an output that is not an object whole', () => {
    expect(replyOf('Hello.')).toEqual({ text: 'Hello.', fields: [], whole: null, said: null })
    expect(replyOf([1, 2])).toEqual({ text: null, fields: [], whole: [1, 2], said: null })
    expect(replyOf(7)).toEqual({ text: null, fields: [], whole: 7, said: null })
  })
})

describe('holds', () => {
  it('is true when a reply has a text, a field or a whole value to read', () => {
    expect(holds(replyOf({ text: 'Hi' }))).toBe(true)
    expect(holds(replyOf({ kind: 'decline' }))).toBe(true)
    expect(holds(replyOf([1]))).toBe(true)
  })

  it('is false when no reply was recorded', () => {
    expect(holds(replyOf(null))).toBe(false)
    expect(holds(replyOf({ fixed: false, ended_at: 'x' }))).toBe(false)
  })
})

describe('entriesOf', () => {
  it('gives an object\'s keys in stored order', () => {
    expect(entriesOf({ channel: 'web', page: { path: '/' } })).toEqual({
      fields: [
        { key: 'channel', value: 'web' },
        { key: 'page', value: { path: '/' } },
      ],
      whole: null,
    })
  })

  it.each([[null], [undefined], [[]], [{}]])('gives nothing for %j', (value) => {
    expect(entriesOf(value)).toEqual({ fields: [], whole: null })
  })

  it('gives anything else whole', () => {
    expect(entriesOf(['a'])).toEqual({ fields: [], whole: ['a'] })
    expect(entriesOf('a')).toEqual({ fields: [], whole: 'a' })
  })

  it('leaves out the keys it is told to', () => {
    expect(entriesOf({ text: 'Hi', channel: 'web' }, ['text'])).toEqual({ fields: [{ key: 'channel', value: 'web' }], whole: null })
  })
})

const run = (id: number, ended_at: string | null = 'answered') => ({ id, status: 'done', ended_at })

const failed = (id: number) => ({ id, status: 'failed', ended_at: null })

describe('turnsWithRuns', () => {
  it('pairs each turn with the run of the same position when every run is kept, whatever the result', () => {
    for (const result of ['pass', 'fail', 'error']) {
      expect(turnsWithRuns(['a', 'b', 'c'], [run(4), run(5), failed(6)], result)).toEqual([
        { turn: 'a', run: run(4) },
        { turn: 'b', run: run(5) },
        { turn: 'c', run: failed(6) },
      ])
    }
  })

  it('pairs the turns it has by order when there are more runs', () => {
    expect(turnsWithRuns(['a'], [run(4), run(5)], 'pass')).toEqual([{ turn: 'a', run: run(4) }])
    expect(turnsWithRuns(['a'], [run(4), failed(5)], 'error')).toEqual([{ turn: 'a', run: run(4) }])
  })

  it('gives the kept runs to the last turns of a play that did not end in an error: the oldest runs are pruned first', () => {
    for (const result of ['pass', 'fail', 'warn']) {
      expect(turnsWithRuns(['a', 'b', 'c'], [run(5), run(6)], result)).toEqual([
        { turn: 'a', run: null },
        { turn: 'b', run: run(5) },
        { turn: 'c', run: run(6) },
      ])
    }
  })

  it('gives them to the last turns of an errored play whose last kept run is done: every turn ran, the error came after', () => {
    expect(turnsWithRuns(['a', 'b', 'c'], [run(5), run(6)], 'error')).toEqual([
      { turn: 'a', run: null },
      { turn: 'b', run: run(5) },
      { turn: 'c', run: run(6) },
    ])
  })

  it('gives them to the first turns of an errored play whose last kept run is not done: it stopped at that run', () => {
    expect(turnsWithRuns(['a', 'b', 'c'], [run(4), failed(5)], 'error')).toEqual([
      { turn: 'a', run: run(4) },
      { turn: 'b', run: failed(5) },
      { turn: 'c', run: null },
    ])
    const running = { id: 4, status: 'running', ended_at: null }
    expect(turnsWithRuns(['a', 'b'], [running], 'error')).toEqual([
      { turn: 'a', run: running },
      { turn: 'b', run: null },
    ])
  })

  it('gives every turn none when no run is kept', () => {
    expect(turnsWithRuns(['a'], [], 'pass')).toEqual([{ turn: 'a', run: null }])
    expect(turnsWithRuns(['a'], [], 'error')).toEqual([{ turn: 'a', run: null }])
  })
})

describe('playTurns', () => {
  const lone = { id: 9, status: null, ended_at: null }
  const kept = 'No run is kept for this turn.'
  const unlinked = "No run is linked to this turn: the play's run is on no thread."

  it("pairs the thread's runs when they are known, lists the runs no turn takes, and says a turn without one has none kept", () => {
    expect(playTurns(['a', 'b'], [run(4), run(5), run(6)], 6, 'pass')).toEqual({
      pairs: [
        { turn: 'a', run: run(4) },
        { turn: 'b', run: run(5) },
      ],
      beyond: [run(6)],
      none: kept,
    })
    expect(playTurns(['a', 'b'], [run(5)], 5, 'error')).toEqual({
      pairs: [
        { turn: 'a', run: null },
        { turn: 'b', run: run(5) },
      ],
      beyond: [],
      none: kept,
    })
  })

  it("puts a play's own run on no thread under its last turn, and says the others are not linked", () => {
    expect(playTurns(['a', 'b', 'c'], [], 9, 'pass')).toEqual({
      pairs: [
        { turn: 'a', run: null },
        { turn: 'b', run: null },
        { turn: 'c', run: lone },
      ],
      beyond: [],
      none: unlinked,
    })
  })

  it('lists it under no turn for a play that ended in an error, saying no turn is linked', () => {
    expect(playTurns(['a', 'b'], [], 9, 'error')).toEqual({
      pairs: [
        { turn: 'a', run: null },
        { turn: 'b', run: null },
      ],
      beyond: [lone],
      none: unlinked,
    })
  })

  it('lists it when there is no turn to give it to', () => {
    expect(playTurns(null, [], 9, 'pass')).toEqual({ pairs: [], beyond: [lone], none: unlinked })
    expect(playTurns([], [], 9, 'error')).toEqual({ pairs: [], beyond: [lone], none: unlinked })
  })

  it('says no run is kept for any turn when there is neither a run nor a run id', () => {
    for (const result of ['pass', 'error']) {
      expect(playTurns(['a', 'b'], [], null, result)).toEqual({
        pairs: [
          { turn: 'a', run: null },
          { turn: 'b', run: null },
        ],
        beyond: [],
        none: kept,
      })
    }
  })
})

describe('runsBeyond', () => {
  it('gives the runs after the last turn', () => {
    expect(runsBeyond(['a'], [run(4), run(5), run(6)])).toEqual([run(5), run(6)])
  })

  it('gives every run when the turns cannot be read', () => {
    expect(runsBeyond(null, [run(4)])).toEqual([run(4)])
  })

  it('gives none when every run has its turn', () => {
    expect(runsBeyond(['a', 'b'], [run(4)])).toEqual([])
    expect(runsBeyond(['a'], [run(4)])).toEqual([])
  })
})

describe('placeInThread', () => {
  const thread = { id: 'abc', runs: [run(4), run(9), run(12)] }

  it('gives the turn, the count and the runs either side', () => {
    expect(placeInThread(thread, 9)).toEqual({ turn: 2, of: 3, before: 4, after: 12 })
    expect(placeInThread(thread, 4)).toEqual({ turn: 1, of: 3, before: null, after: 9 })
    expect(placeInThread(thread, 12)).toEqual({ turn: 3, of: 3, before: 9, after: null })
  })

  it('gives nothing for a thread of one run, a run on no thread, or a run the thread does not hold', () => {
    expect(placeInThread({ id: 'abc', runs: [run(4)] }, 4)).toBeNull()
    expect(placeInThread(null, 4)).toBeNull()
    expect(placeInThread(thread, 5)).toBeNull()
  })
})

describe('progress', () => {
  it('says how many of the plays due are in', () => {
    expect(progress(21, 375)).toBe('21 of 375 plays')
    expect(progress(0, 12)).toBe('0 of 12 plays')
    expect(progress(1234, 5000)).toBe('1,234 of 5,000 plays')
    expect(progress(1, 1)).toBe('1 of 1 play')
  })

  it('says how many are in so far when the plays due are not known', () => {
    expect(progress(21, null)).toBe('21 plays so far')
    expect(progress(1, null)).toBe('1 play so far')
    expect(progress(0, null)).toBe('0 plays so far')
  })
})

describe('laidOut', () => {
  it('lays an object out two spaces to a level', () => {
    expect(laidOut('{"a":1,"b":[1,2]}')).toBe('{\n  "a": 1,\n  "b": [\n    1,\n    2\n  ]\n}')
  })

  it('lays a list of objects out', () => {
    expect(laidOut('[{"a":1},{"b":{"c":2}}]')).toBe('[\n  {\n    "a": 1\n  },\n  {\n    "b": {\n      "c": 2\n    }\n  }\n]')
  })

  it('leaves a string whole that holds braces, commas, brackets, colons and escaped quotes', () => {
    const text = '{"a":"x, {y} ]: \\"z\\" \\\\","b":2}'

    expect(laidOut(text)).toBe('{\n  "a": "x, {y} ]: \\"z\\" \\\\",\n  "b": 2\n}')
  })

  it('keeps every literal as stored', () => {
    expect(laidOut('{"a":1.0,"b":12345678901234567890,"a":2}')).toBe('{\n  "a": 1.0,\n  "b": 12345678901234567890,\n  "a": 2\n}')
  })

  it('takes the white space around the text and in it', () => {
    expect(laidOut('  \n{ "a" : 1 ,\n "b":[ ] }\n ')).toBe('{\n  "a": 1,\n  "b": []\n}')
  })

  it('keeps an empty object or list inside a non-empty value', () => {
    expect(laidOut('{"a":{},"b":[ ],"c":[{}]}')).toBe('{\n  "a": {},\n  "b": [],\n  "c": [\n    {}\n  ]\n}')
  })

  it('keeps -0, 1e5 and 1E+5 as stored', () => {
    expect(laidOut('[-0,1e5,1E+5]')).toBe('[\n  -0,\n  1e5,\n  1E+5\n]')
  })

  it('leaves non-ASCII text and an escape whole', () => {
    expect(laidOut('{"é":"café \\u00e9 日本"}')).toBe('{\n  "é": "café \\u00e9 日本"\n}')
  })

  it('gives an already laid out text the layout its compact form has, with no doubled newlines', () => {
    const compact = '{"a":[1,{"b":"x, y"}],"c":{}}'
    const pretty = JSON.stringify(JSON.parse(compact), null, 2)

    expect(laidOut(pretty)).toBe(laidOut(compact))
    expect(laidOut(pretty)).not.toContain('\n\n')
  })

  it('gives null for what is not a non-empty object or list', () => {
    for (const text of ['"text"', '42', 'true', 'null', '{}', '[]', ' [ ] ', '{"a":', 'not json', '', '{a:1}']) {
      expect(laidOut(text), text).toBeNull()
    }
  })

  it('gives null for a text over 100,000 characters', () => {
    const big = `["${'x'.repeat(100_000)}"]`

    expect(laidOut(big)).toBeNull()
    expect(laidOut(`["${'x'.repeat(99_000)}"]`)).not.toBeNull()
  })
})

describe('foldLines', () => {
  it('shows the first lines and says how many there are', () => {
    const text = Array.from({ length: 30 }, (_, i) => `l${i + 1}`).join('\n')

    expect(foldLines(text, 20)).toEqual({ shown: Array.from({ length: 20 }, (_, i) => `l${i + 1}`).join('\n'), total: 30, folded: true })
  })

  it('folds nothing that fits', () => {
    expect(foldLines('a\nb', 20)).toEqual({ shown: 'a\nb', total: 2, folded: false })
    expect(foldLines('a\nb\nc', 3)).toEqual({ shown: 'a\nb\nc', total: 3, folded: false })
  })
})
