import { describe, expect, it } from 'vitest'
import { NO_ANSWERS } from '../testing'
import { MAKING, outcomeOf, slugOf, statusLine } from './newFlow'

/** The server's rule for a slug (src/Dashboard/NewFlow.php), written out here on purpose. */
const rule = (slug: string) => slug.length <= 64 && /^[a-z0-9]+(?:-[a-z0-9]+)*$/.test(slug)

describe('slugOf', () => {
  it.each([
    ['Customer care', 'customer-care'],
    ['  Customer   care!! ', 'customer-care'],
    ['Klientų aptarnavimas', 'klientu-aptarnavimas'],
    ['Crème brûlée', 'creme-brulee'],
    ['v2.1 (beta)', 'v2-1-beta'],
    ['---a---', 'a'],
    ['A_B', 'a-b'],
  ])('turns %j into %j', (name, slug) => {
    expect(slugOf(name)).toBe(slug)
  })

  it.each([
    ['Łódź', 'lodz'],
    ['Straße', 'strasse'],
    ['Đorđe', 'dorde'],
    ['Ðiðrik', 'didrik'],
    ['Ørsted', 'orsted'],
    ['Æsir', 'aesir'],
    ['Œuvre', 'oeuvre'],
    ['Þórr', 'thorr'],
    ['Iğdır', 'igdir'],
    ['GROẞ', 'gross'],
  ])('turns the letter NFD leaves whole in %j into %j', (name, slug) => {
    // Fails without: the map of ł, ß, đ, ð, ø, æ, œ, þ and ı in slugOf() (each became a hyphen).
    expect(slugOf(name)).toBe(slug)
  })

  it('cuts at 64 characters after ß is written as ss', () => {
    // Fails without: the map applied before `.slice(0, 64)` in slugOf().
    expect(slugOf(`${'a'.repeat(63)}ß`)).toBe(`${'a'.repeat(63)}s`)
  })

  it('gives an empty slug for a name with no usable character', () => {
    expect(slugOf('')).toBe('')
    expect(slugOf('  ')).toBe('')
    expect(slugOf('日本語 !!!')).toBe('')
  })

  it('cuts at 64 characters and leaves no hyphen at the end', () => {
    const long = slugOf(`${'a'.repeat(63)} bcd`)

    expect(long).toBe('a'.repeat(63))
    expect(slugOf('a'.repeat(100))).toBe('a'.repeat(64))
    expect(slugOf('a'.repeat(64) + ' b')).toBe('a'.repeat(64))
  })

  it('never answers what the server would refuse, unless it answers nothing', () => {
    for (const name of ['Customer care', 'Klientų aptarnavimas', '!!a!!', 'x'.repeat(200), `${'ab '.repeat(40)}`, 'Ǆ ǅ ǆ', 'á́ b', '٣٤ ١', 'Łódź Straße', 'Þæ ø œ']) {
      const slug = slugOf(name)

      expect(slug === '' || rule(slug), `${name} gave ${slug}`).toBe(true)
    }
  })
})

describe('outcomeOf', () => {
  const none = { slug: null, name: null }

  it('goes to the new flow on a 201', () => {
    expect(outcomeOf(201, { flow: { slug: 'demo', name: 'Demo' }, version: { id: 3, number: 1, state: 'draft' } })).toEqual({
      go: { slug: 'demo', number: 1 },
      fields: none,
      status: '',
    })
  })

  // Fails without: a press that got no answer, or a 201 that names no version, said as a flow that may have been made.
  it('says of a flow with no answer, whatever a proxy says, that it may have been made', () => {
    for (const [status, body] of [...NO_ANSWERS, [201, {}]] as const) {
      expect(outcomeOf(status, body), `${status}`).toEqual({
        go: null,
        fields: none,
        status: 'No answer came: the flow may have been made. Look at the flows before making it again.',
      })
    }
  })

  it('says each field under its field on a 422 with fields, and nothing in the status', () => {
    expect(outcomeOf(422, { message: 'x', fields: { slug: 'slug is wrong.', name: null } })).toEqual({
      go: null,
      fields: { slug: 'slug is wrong.', name: null },
      status: '',
    })
    expect(outcomeOf(422, { message: 'x', fields: { slug: 'a.', name: 'b.' } }).fields).toEqual({ slug: 'a.', name: 'b.' })
  })

  it('says the server\'s message in the status on a 422 without fields', () => {
    expect(outcomeOf(422, { message: 'The body must be an object with a name and a slug.' })).toEqual({
      go: null,
      fields: none,
      status: 'The body must be an object with a name and a slug.',
    })
  })

  it('says a 422 whose fields are all empty as its message, so the refusal is never silent', () => {
    expect(outcomeOf(422, { message: 'Nope.', fields: { slug: null, name: null } }).status).toBe('Nope.')
  })

  it('says 403 and a ended session in its own words', () => {
    expect(outcomeOf(403, { message: 'Forbidden' }).status).toBe('You may not make a flow.')
    expect(outcomeOf(401, null).status).toBe('Your session has ended: reload the page to make a flow.')
    expect(outcomeOf(419, { message: 'CSRF token mismatch.' }).status).toBe('Your session has ended: reload the page to make a flow.')
  })

  it('says the server\'s sentence for any other answer, else its own', () => {
    expect(outcomeOf(409, { message: 'Another flow was made at the same moment: try again.' }).status).toBe('Another flow was made at the same moment: try again.')
    expect(outcomeOf(415, { message: 'The body must be JSON.' }).status).toBe('The body must be JSON.')
    expect(outcomeOf(409, { message: 5 }).status).toBe('The flow could not be made.')
    expect(outcomeOf(404, null).status).toBe('The flow could not be made.')

    for (const status of [404, 413, 429]) {
      expect(outcomeOf(status, { message: 'Said by the server.' }), String(status)).toEqual({ go: null, fields: none, status: 'Said by the server.' })
    }
  })
})

describe('statusLine', () => {
  it('says the flow is being made, in a muted tone, while the request is in flight', () => {
    // Fails without: statusLine() in newFlow.ts.
    expect(statusLine(true, '')).toEqual({ text: 'Making the flow…', tone: 'muted' })
    expect(statusLine(true, 'The flow could not be made.')).toEqual({ text: MAKING, tone: 'muted' })
  })

  it('says an answer\'s sentence in the failing tone, and nothing when there is none', () => {
    // Fails without: the `tone: 'failing'` arm of statusLine() (the line was the failing ink whenever it held text).
    expect(statusLine(false, 'The flow could not be made.')).toEqual({ text: 'The flow could not be made.', tone: 'failing' })
    expect(statusLine(false, '')).toEqual({ text: '', tone: 'none' })
  })
})
