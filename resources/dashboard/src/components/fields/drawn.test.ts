import { describe, expect, it } from 'vitest'
import type { Field } from '../../types'
import { fieldOfProblem } from './drawn'

describe('fieldOfProblem', () => {
  const form: Field[] = [
    { key: 'max', label: 'Most', kind: 'number', help: 'x.' },
    { key: 'max_steps', label: 'Steps', kind: 'number', help: 'y.' },
  ]

  // Fails without: the first word read whole, so a key that begins another marks nothing.
  it('marks the field of the key and no field whose key begins alike', () => {
    expect(fieldOfProblem(form, 'max_steps must be a whole number from 1 to 20', {})?.key).toBe('max_steps')
    expect(fieldOfProblem(form, 'max must be 3', {})?.key).toBe('max')
    expect(fieldOfProblem(form, 'max.least must be 3', {})?.key).toBe('max')
    expect(fieldOfProblem(form, 'no tool is registered as "x"', {})).toBeNull()
  })

  const GONE = 'reads nodes.draft.text, and the graph has no node draft'
  const plain: Field = { key: 'plain', label: 'Plain', kind: 'long_text' }

  // Fails without: the sentence of a gone value, which names no key, found at the field that says it.
  it.each<[string, Field, unknown]>([
    ['a text with values', { key: 'prompt', label: 'Prompt', kind: 'long_text', template: true }, 'Shorten {{ nodes.draft.text }}'],
    ['its default', { key: 'prompt', label: 'Prompt', kind: 'long_text', template: true, default: '{{ nodes.draft.text }}' }, undefined],
    ['a value of the run', { key: 'list', label: 'List', kind: 'value' }, 'nodes.draft.text'],
    ['a value of a row', { key: 'arguments', label: 'Arguments', kind: 'arguments' }, { to: '{{ nodes.draft.text }}' }],
  ])('finds the field of a gone value: %s', (_name, field, value) => {
    const config = value === undefined ? {} : { [field.key]: value }

    expect(fieldOfProblem([plain, field], GONE, config)?.key).toBe(field.key)
    expect(fieldOfProblem([field], GONE.replaceAll('draft', 'other'), config)).toBeNull()
  })

  // Fails without: a text without values, and rows shown as they are stored, passed over, since neither says the sentence.
  it('finds no field that does not say the sentence', () => {
    const rows: Field = { key: 'arguments', label: 'Arguments', kind: 'arguments' }

    expect(fieldOfProblem([plain], GONE, { plain: '{{ nodes.draft.text }}' })).toBeNull()
    expect(fieldOfProblem([rows], GONE, { arguments: ['{{ nodes.draft.text }}'] })).toBeNull()
  })
})
