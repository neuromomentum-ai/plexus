import { describe, expect, it } from 'vitest'
import { brokenFields, brokenText, characters, deletedSentence, hasPage, nameRefusal, placeProblems, problemsAlert, savedSentence, whoseName } from './writing'

const HALF = String.fromCharCode(0xd800)
const LOW = String.fromCharCode(0xdc00)

describe('the name new', () => {
  // Fails without: only the exact name new refused by the form and left without a page, so a name that starts with it would be refused too.
  it('is refused by the form, being its address, and is no thing\'s page', () => {
    expect(nameRefusal('new')).toBe('"new" is the address of this form: choose another name.')
    expect(nameRefusal('news')).toBeNull()
    expect(nameRefusal('New')).toBeNull()
    expect(nameRefusal('')).toBeNull()

    for (const name of ['new-base', ' new', 'harbour-office', 'Not a name']) {
      expect(nameRefusal(name), name).toBeNull()
    }

    expect(hasPage('new')).toBe(false)
    expect(hasPage('draft-message')).toBe(true)
    expect(hasPage('New')).toBe(true)
    expect(hasPage('harbour-office')).toBe(true)
  })
})

describe('after a save and a delete', () => {
  // Fails without: the sentence after a save and the sentence after a delete each naming the thing and what was done to it.
  it('the page says so', () => {
    expect(savedSentence('draft-message')).toBe('draft-message is saved.')
    expect(deletedSentence('draft-message')).toBe('draft-message is deleted.')
  })
})

describe('placeProblems', () => {
  // Fails without: a problem of a field is given to its field, and every other key's sentences are returned in key order.
  it('gives the problems of fields to put and returns the others', () => {
    const put: Record<string, string[]> = {}
    const others = placeProblems({ name: ['a', ''], saved_at: ['b'], tools: ['c'], extra: 'x' }, (key) => key === 'name' || key === 'tools', (key, lines) => {
      put[key] = lines
    })

    expect(put).toEqual({ name: ['a'], tools: ['c'] })
    expect(others).toEqual(['b'])
  })
})

describe('problemsAlert', () => {
  // Fails without: problemsAlert(), or one of its steps: a refusal said twice, or not at all.
  it('says the problems of no field, else nothing beside a named field, else the message, else the failure', () => {
    const body = { message: 'It has problems.' }

    expect(problemsAlert(['a', 'b'], true, body, 'Failed.')).toBe('a b')
    expect(problemsAlert(['a'], false, body, 'Failed.')).toBe('a')
    expect(problemsAlert([], true, body, 'Failed.')).toBeNull()
    expect(problemsAlert([], false, body, 'Failed.')).toBe('It has problems.')
    expect(problemsAlert([], false, null, 'Failed.')).toBe('Failed.')
  })
})

describe('whoseName', () => {
  // Fails without: the actor's name in the sentence, and the word the caller gives for what is saved without one.
  it('names who acts, or says what is saved without a name', () => {
    expect(whoseName('ada@example.com', 'it')).toBe('It is saved under your name, ada@example.com.')
    expect(whoseName(null, 'the skill')).toBe('Your name could not be read: the skill is saved without one.')
    expect(whoseName(undefined, 'it')).toBe('Your name could not be read: it is saved without one.')
    expect(whoseName('', 'it')).toBe('Your name could not be read: it is saved without one.')
  })
})

describe('characters', () => {
  // Fails without: an emoji counted as its two UTF-16 units, so a text the server accepts is shown as over its limit.
  it('counts a character outside the basic plane once', () => {
    expect(characters('😀'.repeat(1024))).toBe(1024)
  })
})

describe('brokenText', () => {
  it.each([
    [`Hours${HALF}`, true],
    [`${LOW}Hours`, true],
    [`${LOW}${HALF}`, true],
    ['😀 a whole pair', false],
    ['plain', false],
    ['', false],
  ])('says whether %j holds half of a character: %s', (text, broken) => {
    // Fails without: the surrogate regex of brokenText() in writing.ts.
    expect(brokenText(text)).toBe(broken)
  })
})

describe('brokenFields', () => {
  // Fails without: the `${field} must be valid UTF-8` sentences of brokenFields() in writing.ts, for whatever fields it is given.
  it('says that each field that holds half of a character must be valid UTF-8, and nothing under the others', () => {
    expect(brokenFields({ name: `a${HALF}.txt`, text: 'sound' })).toEqual({ name: ['name must be valid UTF-8'], text: [] })
    expect(brokenFields({ description: LOW, instructions: `x${HALF}` })).toEqual({ description: ['description must be valid UTF-8'], instructions: ['instructions must be valid UTF-8'] })
    expect(brokenFields({ name: 'a', description: '', text: '😀' })).toEqual({ name: [], description: [], text: [] })
  })
})
