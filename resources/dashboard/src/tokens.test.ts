import { describe, expect, it } from 'vitest'
import { deleteOutcome, madeOutcome, TOKEN } from './tokens'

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
      expect(madeOutcome(201, { made, token })).toEqual({ token: null, made: null, fields: { name: [] }, alert: 'The token could not be made.' })
    }

    expect(madeOutcome(201, null).alert).toBe('The token could not be made.')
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
  })

  it('does not say a lost answer was a token not made: it may have been', () => {
    const lost = { token: null, made: null, fields: { name: [] }, alert: 'No answer came: the token may have been made. Look at the list before making it again.' }

    expect(TOKEN.noAnswer).toBe(lost.alert)
    expect(madeOutcome(0, null)).toEqual(lost)
    expect(madeOutcome(500, null)).toEqual(lost)
    expect(madeOutcome(502, '<html>Bad gateway</html>')).toEqual(lost)
    expect(madeOutcome(504, null)).toEqual(lost)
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
    expect(deleteOutcome(500, null)).toEqual({ deleted: false, alert: 'It could not be deleted.' })
    expect(deleteOutcome(0, null).deleted).toBe(false)
  })
})
