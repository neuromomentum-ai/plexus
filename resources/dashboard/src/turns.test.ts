import { describe, expect, it } from 'vitest'
import { turnsWords } from './turns'

describe('turnsWords', () => {
  it('says the model turns a step took of those its agent is allowed', () => {
    expect(turnsWords({ taken: 1, allowed: 3, at_limit: false })).toEqual({ text: 'Took 1 of the 3 model turns it is allowed.', warn: false })
    expect(turnsWords({ taken: 2, allowed: 3, at_limit: false })).toEqual({ text: 'Took 2 of the 3 model turns it is allowed.', warn: false })
    expect(turnsWords({ taken: 2, allowed: 2, at_limit: false })).toEqual({ text: 'Took 2 of the 2 model turns it is allowed.', warn: false })
    expect(turnsWords({ taken: 12, allowed: 20, at_limit: false })).toEqual({ text: 'Took 12 of the 20 model turns it is allowed.', warn: false })
  })

  it('warns of a step whose last allowed turn called a tool', () => {
    expect(turnsWords({ taken: 3, allowed: 3, at_limit: true })).toEqual({
      text: 'Took all 3 model turns it is allowed, and the last called a tool that no turn was left to run.',
      warn: true,
    })
  })

  it('says nothing of an agent allowed one turn, which always takes it', () => {
    expect(turnsWords({ taken: 1, allowed: 1, at_limit: false })).toBeNull()
  })

  it('says only the turns taken when those allowed are not known', () => {
    expect(turnsWords({ taken: 1, allowed: null, at_limit: false })).toEqual({ text: 'Took 1 model turn.', warn: false })
    expect(turnsWords({ taken: 4, allowed: null, at_limit: false })).toEqual({ text: 'Took 4 model turns.', warn: false })
  })

  it('says nothing of a step that recorded no turns, or of a reply of an older application that has no such key', () => {
    expect(turnsWords(null)).toBeNull()
    expect(turnsWords(undefined)).toBeNull()
  })
})
