import { describe, expect, it } from 'vitest'
import { deleteOutcome, madeOutcome, TOKEN, tokensFoot } from './tokens'
import { DELETE_UNANSWERED, NO_ANSWERS } from './testing'

const TOKEN_TEXT = `plx_${'a1B2'.repeat(10)}`
const made = { id: 3, name: 'crm', last_four: 'a1B2', author: 'ada@example.com', created_at: '2026-12-05T10:00:00+00:00', last_used_at: null }

describe('the words of tokens', () => {
  it("are the plan's, exactly", () => {
    expect(TOKEN.make).toBe('Make a token')
    expect(TOKEN.nameHeading('decide')).toBe('Make a token for decide')
    expect(TOKEN.name).toBe('Name')
    expect(TOKEN.nameHelp).toBe('Letters, digits, - and _. The runs it starts are counted under this name.')
    expect(TOKEN.makeButton).toBe('Make the token')
    expect(TOKEN.making).toBe('Making…')
    expect(TOKEN.madeHeading('crm')).toBe('The token crm is made')
    expect(TOKEN.madeText('decide')).toBe(
      'This is the only time it is shown. Copy it now and give it to the service that will call decide. Plexus keeps no copy it could show you again: a lost token is deleted and a new one made.',
    )
    expect(TOKEN.copy).toBe('Copy the token')
    expect(TOKEN.copied).toBe('Copied.')
    expect(TOKEN.notCopied).toBe('It could not be copied here: select it and copy it.')
    expect(TOKEN.close).toBe('I have it, close')
    expect(TOKEN.onlyNow).toBe('This is the only time the token is shown: copy it, then press "I have it, close".')
    expect(TOKEN.leave('crm')).toBe('Leave? The token crm is not shown again.')
    expect(TOKEN.copyAddress).toBe('Copy the address')
    expect(TOKEN.deleteWords('crm')).toEqual({
      heading: 'Delete the token crm?',
      text: 'Whoever sends with it is refused from now on. This cannot be undone.',
      button: 'Delete the token',
      keep: 'Keep it',
    })
    expect(TOKEN.deleted('crm')).toBe('crm is deleted.')
    expect(TOKEN.notAllowed).toBe("You may not make or delete this flow's tokens.")
  })
})

describe('madeOutcome', () => {
  it('holds the token and its row of a 201 whose token has the shape', () => {
    expect(madeOutcome(201, { made, token: TOKEN_TEXT })).toEqual({ token: TOKEN_TEXT, made, fields: { name: [] }, alert: null })
  })

  it('refuses a 201 whose token is not of the shape', () => {
    for (const token of [null, 'plx_short', `${TOKEN_TEXT}x`, 7, `plx_${'!'.repeat(40)}`]) {
      expect(madeOutcome(201, { made, token })).toEqual({ token: null, made: null, fields: { name: [] }, alert: TOKEN.noAnswer })
    }

    expect(madeOutcome(201, null)).toEqual({ token: null, made: null, fields: { name: [] }, alert: TOKEN.noAnswer })
  })

  it("says a 422's sentence under the name, else its message", () => {
    const sentence = "A token's name must be 1 to 64 letters, digits, - or _."

    expect(madeOutcome(422, { message: sentence, problems: { name: [sentence] } })).toEqual({ token: null, made: null, fields: { name: [sentence] }, alert: null })
    expect(madeOutcome(422, { message: 'No.' }).alert).toBe('No.')
    expect(madeOutcome(422, null).alert).toBe('The token could not be made.')
  })

  it('says the refusals and the failures', () => {
    expect(madeOutcome(403, null).alert).toBe("You may not make or delete this flow's tokens.")
    expect(madeOutcome(401, null).alert).toBe('Your session has ended: reload the page to make it.')
    expect(madeOutcome(419, null).alert).toBe('Your session has ended: reload the page to make it.')
    expect(madeOutcome(404, null).alert).toBe('The flow is no longer here.')

    for (const status of [409, 413, 429]) {
      expect(madeOutcome(status, { message: 'Not for the reader.' }), String(status)).toEqual({ token: null, made: null, fields: { name: [] }, alert: 'The token could not be made.' })
    }
  })

  it('does not say a lost answer was a token not made: it may have been', () => {
    const lost = { token: null, made: null, fields: { name: [] }, alert: 'No answer came: the token may have been made. Look at the list before making it again.' }

    expect(TOKEN.noAnswer).toBe(lost.alert)
    expect(madeOutcome(0, null)).toEqual(lost)
    expect(madeOutcome(500, null)).toEqual(lost)
    expect(madeOutcome(502, '<html>Bad gateway</html>')).toEqual(lost)
    expect(madeOutcome(504, null)).toEqual(lost)
    expect(madeOutcome(503, { message: 'Service Unavailable' })).toEqual(lost)
  })
})

describe('deleteOutcome', () => {
  it('is deleted on a 200 that says so, and on a 404 (another deleted it)', () => {
    expect(deleteOutcome(200, { deleted: true })).toEqual({ deleted: true, alert: null })
    expect(deleteOutcome(404, { message: 'Not found.' })).toEqual({ deleted: true, alert: null })
    expect(deleteOutcome(200, {}).deleted).toBe(false)
  })

  it('says the refusals and the failures', () => {
    expect(deleteOutcome(403, null).alert).toBe("You may not make or delete this flow's tokens.")
    expect(deleteOutcome(401, null).alert).toBe('Your session has ended: reload the page to delete it.')
    expect(deleteOutcome(419, null).alert).toBe('Your session has ended: reload the page to delete it.')
    expect(deleteOutcome(415, { message: 'The body must be JSON.' }).alert).toBe('The body must be JSON.')
    expect(deleteOutcome(422, { message: 'No.' }).alert).toBe('No.')
    expect(deleteOutcome(422, null).alert).toBe('It could not be deleted.')

    for (const status of [409, 413, 429]) {
      expect(deleteOutcome(status, { message: 'Not for the reader.' }).alert, String(status)).toBe('It could not be deleted.')
    }
  })

  // Fails without: a delete that got no answer, or a 200 that does not say deleted, said as one that may have been made.
  it('says of a delete with no answer that it may have been made', () => {
    for (const [status, body] of [...NO_ANSWERS, [200, {}]] as const) {
      expect(deleteOutcome(status, body), `${status}`).toEqual({ deleted: false, alert: DELETE_UNANSWERED })
    }
  })
})

describe('a token of another kind', () => {
  const words = { forbidden: 'You may not make or delete the tokens of outside agents.' }

  // Fails without: the gate's sentence of the token's own kind, and no flow named as gone where the token has none.
  it('is refused in its own words', () => {
    expect(madeOutcome(403, null, words).alert).toBe(words.forbidden)
    expect(madeOutcome(404, null, words).alert).toBe('The token could not be made.')
    expect(deleteOutcome(403, null, words.forbidden).alert).toBe(words.forbidden)
  })

  // Fails without: the sentences of the flows chosen for it kept apart from the name's, with no alert beside them.
  it('says what is wrong with the flows chosen for it', () => {
    const body = { message: 'Choose at least one flow.', problems: { flows: ['Choose at least one flow.'] } }

    expect(madeOutcome(422, body, words)).toEqual({ token: null, made: null, fields: { name: [], flows: ['Choose at least one flow.'] }, alert: null })
  })
})

// Fails without: the line under a list of tokens in one place, for one who may delete them and for one who may not.
it('says under a list of tokens how they are shown and deleted', () => {
  expect(tokensFoot(true, 'Ask Ona.')).toBe('A token is shown once, when it is made. Deleting one shuts out whoever holds it, at once.')
  expect(tokensFoot(false, 'Ask Ona.')).toBe('A token is shown once, when it is made. Ask Ona.')
})
