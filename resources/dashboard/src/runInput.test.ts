import { describe, expect, it } from 'vitest'
import { inputOf, modeOf, RUN_INPUT } from './runInput'

describe('modeOf', () => {
  it('reads no key as an empty text', () => {
    expect(modeOf({})).toEqual({ mode: 'text', text: '' })
  })

  it('reads a text alone as a text', () => {
    expect(modeOf({ text: 'Hello' })).toEqual({ mode: 'text', text: 'Hello' })
  })

  it('reads an empty text, another key, or a text that is no string as JSON', () => {
    expect(modeOf({ text: '' })).toEqual({ mode: 'json', text: '{\n  "text": ""\n}' })
    expect(modeOf({ text: 'a', b: 1 })).toEqual({ mode: 'json', text: '{\n  "text": "a",\n  "b": 1\n}' })
    expect(modeOf({ text: 7 })).toEqual({ mode: 'json', text: '{\n  "text": 7\n}' })
  })

  it('reads what is no object as JSON with nothing typed', () => {
    expect(modeOf([])).toEqual({ mode: 'json', text: '' })
    expect(modeOf(null)).toEqual({ mode: 'json', text: '' })
  })
})

describe('inputOf', () => {
  it('sends an empty text as an empty object and a text as typed', () => {
    expect(inputOf('text', '')).toEqual({ input: {} })
    expect(inputOf('text', '  Hello\n')).toEqual({ input: { text: '  Hello\n' } })
  })

  it('sends a JSON object as it stands', () => {
    expect(inputOf('json', '{"a":1}')).toEqual({ input: { a: 1 } })
  })

  it('refuses what is no JSON object', () => {
    const problem = { problem: 'This is not a JSON object.' }

    for (const text of ['[1]', '"x"', '{', '', 'null']) {
      expect(inputOf('json', text)).toEqual(problem)
    }
  })

  it('round-trips every input modeOf reads', () => {
    for (const input of [{}, { text: 'Hello' }, { text: '' }, { text: 'a', b: 1 }, { text: 7 }, { order: 1042 }]) {
      const read = modeOf(input)

      expect(inputOf(read.mode, read.text)).toEqual({ input })
    }
  })
})

describe('RUN_INPUT', () => {
  it('has the words', () => {
    expect(RUN_INPUT.label).toBe('What the run is given')
    expect(RUN_INPUT.asText).toBe("Sent as the run's text.")
    expect(RUN_INPUT.toJson).toBe('Give a JSON object instead')
    expect(RUN_INPUT.asJson).toBe("Sent as the run's input, as it stands.")
    expect(RUN_INPUT.toText).toBe('Give a text instead')
  })
})
