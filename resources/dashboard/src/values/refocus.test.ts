import { afterEach, describe, expect, it, vi } from 'vitest'
import { askedFrom, changedAt, takenBack } from './refocus'

describe('changedAt', () => {
  // Fails without: changedAt() giving the end of the part that differs, in the text after the step.
  it('is where the text after the step ends its change', () => {
    expect(changedAt('Hello {{ a }} there', 'Hello  there')).toBe(6)
    expect(changedAt('Hello  there', 'Hello {{ a }} there')).toBe(13)
    expect(changedAt('aaa', 'aaaa')).toBe(4)
    expect(changedAt('same', 'same')).toBe(4)
  })
})

describe('takenBack', () => {
  afterEach(() => {
    vi.useRealTimers()
  })

  // Fails without: text and place kept for the asking field alone, taken once, and dropped once the form is drawn.
  it("gives the field that asked its text once, no other field, and nothing once the step's turn is over", () => {
    vi.useFakeTimers()
    askedFrom('answer', 'prompt', 'Before', 'wide')

    expect(takenBack('answer', 'instructions')).toBeNull()
    expect(takenBack('answer', 'prompt')).toEqual({ text: 'Before', place: 'wide' })
    expect(takenBack('answer', 'prompt')).toBeNull()

    askedFrom('answer', 'prompt', 'Again', 'field')
    vi.runAllTimers()
    expect(takenBack('answer', 'prompt')).toBeNull()
  })
})
