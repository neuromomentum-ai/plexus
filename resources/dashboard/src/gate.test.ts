import { describe, expect, it } from 'vitest'
import { gateSentence } from './gate'
import type { Gate, GateGroup } from './types'

const group = (name: string, ok: boolean, rate: number): GateGroup => ({ name, kind: 'quality', passed: 0, total: 10, rate, threshold: 0.9, ok })
const gate = (over: Partial<Gate> = {}): Gate => ({ passed: false, errors: 0, failed: 0, groups: [], ...over })

describe('gateSentence', () => {
  it('is empty without a gate, and while the evaluation runs', () => {
    expect(gateSentence(null, 'failed')).toBe('')
    expect(gateSentence(gate({ errors: 2 }), 'running')).toBe('')
  })

  it('says every group is at or above its threshold when the gate passed', () => {
    expect(gateSentence(gate({ passed: true }), 'passed')).toBe('Every group is at or above its threshold.')
  })

  it('puts a passed gate before everything else', () => {
    expect(gateSentence(gate({ passed: true, errors: 1 }), 'passed')).toBe('Every group is at or above its threshold.')
  })

  it('says plays that ended in an error, singular and plural, before failures and groups', () => {
    const g = { failed: 2, groups: [group('a', false, 0.5)] }
    expect(gateSentence(gate({ ...g, errors: 1 }), 'error')).toBe('1 play ended in an error, so this evaluation says nothing about the version.')
    expect(gateSentence(gate({ ...g, errors: 4 }), 'error')).toBe('4 plays ended in an error, so this evaluation says nothing about the version.')
  })

  it('says outright failures, singular and plural, before groups', () => {
    const groups = [group('a', false, 0.5)]
    expect(gateSentence(gate({ failed: 1, groups }), 'failed')).toBe('1 play failed outright: one such play fails an evaluation, whatever the rates.')
    expect(gateSentence(gate({ failed: 3, groups }), 'failed')).toBe('3 plays failed outright: one such play fails an evaluation, whatever the rates.')
  })

  it('names the groups under their threshold, in the gate order, rounded down', () => {
    const g = gate({ groups: [group('contact', false, 0.84), group('in_book', false, 0.899), group('other', true, 0.95)] })
    expect(gateSentence(g, 'failed')).toBe('2 of 3 groups are under their threshold: contact 84%, in_book 89%.')
  })

  it('words a single group in the singular', () => {
    expect(gateSentence(gate({ groups: [group('in_book', false, 0.88), group('b', true, 1)] }), 'failed')).toBe(
      '1 of 2 groups is under its threshold: in_book 88%.',
    )
  })

  it('is empty when the gate did not pass but has nothing to say', () => {
    expect(gateSentence(gate(), 'failed')).toBe('')
    expect(gateSentence(gate({ groups: [group('a', true, 1)] }), 'failed')).toBe('')
  })

  describe('for an evaluation closed as an error', () => {
    const closed = 'It was closed as an error before its gate was settled, so this evaluation says nothing about the version.'

    it('says the plays that ended in an error when the gate counts them', () => {
      expect(gateSentence(gate({ errors: 2 }), 'error')).toBe('2 plays ended in an error, so this evaluation says nothing about the version.')
    })

    it('never says a gate that counts errors passed', () => {
      expect(gateSentence(gate({ passed: true, errors: 2 }), 'error')).toBe('2 plays ended in an error, so this evaluation says nothing about the version.')
    })

    it.each([
      ['a passed gate', gate({ passed: true })],
      ['groups under their threshold', gate({ groups: [group('a', false, 0.5)] })],
      ['outright failures', gate({ failed: 2 })],
      ['no gate', null],
    ])('says it was closed before its gate was settled, with %s', (_name, g) => {
      expect(gateSentence(g, 'error')).toBe(closed)
    })
  })
})
