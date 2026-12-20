import { describe, expect, it } from 'vitest'
import { inputOf, notInBox, RUN_INPUT, textOf } from './runInput'

describe('textOf', () => {
  it('reads the text of a stored input, and nothing where it holds none that is a string', () => {
    expect(textOf({ text: 'Hello', locale: 'lt' })).toBe('Hello')
    expect(textOf({})).toBe('')
    expect(textOf({ text: 7 })).toBe('')
    expect(textOf(null)).toBe('')
  })
})

describe('notInBox', () => {
  // Fails without: the keys beside the text named, so a person changes a time whose other keys they cannot see.
  it('names every stored key but a text that is a string', () => {
    expect(notInBox({ text: 'Hi', items: [1], ready: true })).toEqual(['items', 'ready'])
    expect(notInBox({ text: 'Plain' })).toEqual([])
    expect(notInBox({ text: 7, order: 1 })).toEqual(['text', 'order'])
    expect(notInBox(null)).toEqual([])
  })
})

describe('inputOf', () => {
  it('sends an empty text as an empty object and a text as typed', () => {
    expect(inputOf('')).toEqual({})
    expect(inputOf('  Hello\n')).toEqual({ text: '  Hello\n' })
  })

  // Fails without: the stored keys the box does not show written back, so a save would drop them.
  it('keeps every stored key the box does not show, where it stood', () => {
    expect(inputOf('Hi', { locale: 'lt', text: 'Old' })).toEqual({ locale: 'lt', text: 'Hi' })
    expect(Object.keys(inputOf('Hi', { locale: 'lt', text: 'Old' }))).toEqual(['locale', 'text'])
    expect(inputOf('', { text: 'Old', locale: 'lt' })).toEqual({ locale: 'lt' })
    expect(inputOf('', { text: 7, order: 1 })).toEqual({ text: 7, order: 1 })
    expect(inputOf('Now', { text: 7 })).toEqual({ text: 'Now' })
  })

  it('round-trips every stored input', () => {
    for (const input of [{}, { text: 'Hello' }, { text: '' }, { text: 'a', b: 1 }, { text: 7 }, { order: 1042 }]) {
      expect(inputOf(textOf(input), input)).toEqual(input)
    }
  })
})

describe('RUN_INPUT', () => {
  // Fails without: the JSON words taken out with the switch they named.
  it('has the words of a text alone', () => {
    expect(RUN_INPUT).toEqual({ label: 'What the run is given', asText: "Sent as the run's text." })
  })
})
