import { describe, expect, it } from 'vitest'
import { DELETE_UNANSWERED, NO_ANSWERS } from '../testing'
import {
  announceSkill,
  deleteOutcome,
  deleteQuestion,
  heldByRow,
  editNote,
  editRefusal,
  flattenLines,
  formPlace,
  keepsNameRule,
  hiddenDeleteLabel,
  toolsAs,
  lineBreaksNote,
  lineCount,
  REFUSED,
  refusedTools,
  saveBody,
  deleteBody,
  skillPageOf,
  saveOutcome,
  isStale,
  takeSkillAnnouncement,
  toolChoices,
  WRITE,
} from './write'

describe('the words of writing a skill', () => {
  it('are the plan\'s, exactly', () => {
    expect(WRITE.newSkill).toBe('New skill')
    expect(WRITE.edit).toBe('Edit')
    expect(WRITE.delete).toBe('Delete')
    expect(WRITE.newHeading).toBe('New skill')
    expect(WRITE.editHeading).toBe('Edit the skill')
    expect(WRITE.save).toBe('Save the skill')
    expect(WRITE.cancel).toBe('Cancel')
    expect(WRITE.nameLabel).toBe('Name')
    expect(WRITE.nameHelp).toBe(
      'Lower-case letters, digits and single hyphens, at most 64 characters, not digits only. A name is fixed once the skill is made: versions hold their copies under it.',
    )
    expect(WRITE.nameFixed).toBe('A name is fixed once the skill is made: versions hold their copies under it.')
    expect(WRITE.descriptionLabel).toBe('What it is for, and when to load it')
    expect(WRITE.descriptionHelp).toBe('The one line the model always sees, beside the name. It decides from this whether to load the skill.')
    expect(WRITE.instructionsLabel).toBe('Instructions')
    expect(WRITE.instructionsHelp).toBe("Loaded only when a task calls for it, unless an agent is given it at once. A rule that must always hold belongs in the agent's own instructions, not here.")
    expect(WRITE.toolsLegend).toBe('Tools it brings')
    expect(WRITE.toolsHelp).toBe('The tools the application registers. An agent given this skill has the ticked ones without anyone ticking them on the agent.')
    expect(WRITE.noTool).toBe('The application registers no tool.')
    expect(WRITE.newNote).toBe('No version holds a skill until an agent is given it and a version is saved.')
    expect(WRITE.filesSkill).toBe('It is read from files, and edited in the code.')
    expect(WRITE.deleteSkill).toBe('Delete the skill')
    expect(WRITE.notAllowed).toBe('You may not write a skill.')
    expect(WRITE.saving).toBe('Saving…')
  })

  it('the routes\' refusals are the server\'s sentences', () => {
    expect(REFUSED.filesSkill).toBe('This skill is read from files: it is edited in the code.')
    expect(REFUSED.hiddenRow).toBe('A file of this name is read in its place: this one can only be deleted.')
    expect(REFUSED.notFound).toBe('Not found.')
  })
})

describe('lineCount', () => {
  it('follows the text, by character, as the server counts', () => {
    expect(lineCount('')).toEqual({ text: '0 of 1024 characters.', over: false })
    expect(lineCount('x'.repeat(118))).toEqual({ text: '118 of 1024 characters.', over: false })
    expect(lineCount('😀ą')).toEqual({ text: '2 of 1024 characters.', over: false })
  })

  it('turns past 1024, not at it', () => {
    expect(lineCount('x'.repeat(1024)).over).toBe(false)
    expect(lineCount('x'.repeat(1025))).toEqual({ text: '1025 of 1024 characters.', over: true })
  })
})

describe('lineBreaksNote', () => {
  it('says, of a description read with a line break, that a save makes it one line; nothing otherwise', () => {
    expect(lineBreaksNote('One line.\nAnother.')).toBe('Its line breaks will be lost when you save: this is one line.')
    expect(lineBreaksNote('One line.\r\nAnother.')).toBe('Its line breaks will be lost when you save: this is one line.')
    expect(lineBreaksNote('One line.\rAnother.')).toBe('Its line breaks will be lost when you save: this is one line.')
    expect(lineBreaksNote('One line.')).toBeNull()
    expect(lineBreaksNote('')).toBeNull()
  })
})

describe('flattenLines', () => {
  it('makes each run of line breaks one space, so no words fuse and the count is of what is sent', () => {
    expect(flattenLines('Says when the office opens.\nAnd offers a message.')).toBe('Says when the office opens. And offers a message.')
    expect(flattenLines('One.\r\nTwo.\rThree.\n\n\nFour.')).toBe('One. Two. Three. Four.')
    expect(flattenLines('\nLeading and trailing\r\n')).toBe(' Leading and trailing ')
    expect(flattenLines('One line, kept  as it is.')).toBe('One line, kept  as it is.')
    expect(flattenLines('')).toBe('')
  })
})

describe('keepsNameRule', () => {
  // The cases of the library's rule (tests/Feature/SkillsLibraryTest.php, tests/Feature/Dashboard/SkillsWritingEndpointTest.php).
  it('takes a name the library takes', () => {
    for (const name of ['draft-message', 'a1-b2-3', 'a'.repeat(64), '1-2', '0a', 'new']) {
      expect(keepsNameRule(name), name).toBe(true)
    }
  })

  it('refuses one the library refuses', () => {
    for (const name of ['a'.repeat(65), '', 'Draft', 'Draft-message', 'draft--message', '-draft', 'draft-', 'draft_message', 'draft-message\n', 'draft/message', '0', '12', '123', 'drąft']) {
      expect(keepsNameRule(name), JSON.stringify(name)).toBe(false)
    }
  })
})

describe('skillPageOf', () => {
  it('is the way to a skill\'s page, and none for new, which is the form\'s address', () => {
    expect(skillPageOf('draft-message')).toEqual({ name: 'skill', params: { name: 'draft-message' } })
    expect(skillPageOf('new')).toBeNull()
  })
})

describe('editNote', () => {
  const version = (number: number, state: string, name = 'Support') => ({ number, state, flow: { name } })

  it('says no version holds the skill yet', () => {
    expect(editNote([])).toEqual(['Saving changes no version: no version holds this skill yet.'])
  })

  it('says how many hold it, each active one, and how a save goes live', () => {
    expect(editNote([version(2, 'draft')])).toEqual([
      'Saving changes no version. 1 version holds it as it was, and keeps it.',
      'What you save goes live only through a new version that is saved, evaluated and activated.',
    ])
    expect(editNote([version(8, 'active'), version(9, 'draft')])).toEqual([
      'Saving changes no version. 2 versions hold it as it was, and keep it.',
      'Version 8 of Support is live with it as it was.',
      'What you save goes live only through a new version that is saved, evaluated and activated.',
    ])
    expect(editNote([version(8, 'active'), version(3, 'active', 'Held skills'), version(1, 'archived')])).toEqual([
      'Saving changes no version. 3 versions hold it as it was, and keep it.',
      'Version 8 of Support is live with it as it was.',
      'Version 3 of Held skills is live with it as it was.',
      'What you save goes live only through a new version that is saved, evaluated and activated.',
    ])
  })

  it('counts thousands as the dashboard does', () => {
    expect(editNote(Array.from({ length: 1200 }, (_, at) => version(at + 1, 'draft')))[0]).toBe(
      'Saving changes no version. 1,200 versions hold it as it was, and keep it.',
    )
  })
})

describe('after a save and a delete', () => {
  it('is said once, by the page of the path it was announced for', () => {
    announceSkill('/skills/draft-message', 'draft-message is saved.')
    expect(takeSkillAnnouncement('/skills/draft-message')).toBe('draft-message is saved.')
    expect(takeSkillAnnouncement('/skills/draft-message')).toBeNull()

    announceSkill('/skills', 'office-hours is deleted.')
    expect(takeSkillAnnouncement('/skills/office-hours')).toBeNull()
    expect(takeSkillAnnouncement('/skills')).toBeNull()
  })
})

describe('deleteQuestion', () => {
  it('asks, says how many versions hold it, and what it does', () => {
    expect(deleteQuestion('draft-message', 0)).toEqual({
      heading: 'Delete draft-message?',
      held: 'No version holds it.',
      after: 'No agent can be given it afterwards. This cannot be undone.',
    })
    expect(deleteQuestion('draft-message', 1).held).toBe('1 version holds it and keeps its copy.')
    expect(deleteQuestion('draft-message', 2).held).toBe('2 versions hold it and keep their copies.')
  })

  it('counts nothing for a row a file hides, whose copies the page cannot tell from the file\'s, and says the versions keep theirs', () => {
    const held = { versions: 2, flows: 1, flow: 'Held skills', older: 1 }
    expect(heldByRow({ hidden: true, held })).toBeNull()
    expect(heldByRow({ hidden: false, held })).toBe(2)
    expect(deleteQuestion('draft-message', null)).toEqual({
      heading: 'Delete draft-message?',
      held: 'Versions that hold a skill of this name keep their copies.',
      after: 'No agent can be given it afterwards. This cannot be undone.',
    })
  })

  it('names the hidden row\'s Delete to assistive technology', () => {
    expect(hiddenDeleteLabel('draft-message')).toBe('Delete draft-message, the one written here')
  })
})

describe('toolsAs', () => {
  const draft = { name: '', description: 'A line.', instructions: 'Text.\n', tools: ['a', 'b'] }

  // Fails without: the same tools ticked in another order stand as an edit, or other tools are taken for the same.
  it('takes the order of another draft where both have the same tools, and only there', () => {
    expect(toolsAs(draft, { ...draft, tools: ['b', 'a'] }).tools).toEqual(['b', 'a'])
    expect(toolsAs(draft, { ...draft, tools: ['c', 'a'] })).toEqual(draft)
  })
})

describe('saveBody', () => {
  const draft = { name: 'draft-message', description: ' A line ', instructions: '  <b>Text</b>\n\n', tools: ['send_message'] }

  it('of a new skill names it, and sends every field as typed', () => {
    expect(saveBody(draft, null)).toEqual({ name: 'draft-message', description: ' A line ', instructions: '  <b>Text</b>\n\n', tools: ['send_message'] })
  })

  it('of an edit sends when the page read the skill, and never its name', () => {
    expect(saveBody(draft, { savedAt: '2026-12-03T09:15:42+00:00' })).toEqual({
      description: ' A line ',
      instructions: '  <b>Text</b>\n\n',
      tools: ['send_message'],
      saved_at: '2026-12-03T09:15:42+00:00',
    })
    expect(saveBody(draft, { savedAt: null })).toHaveProperty('saved_at', null)
  })

  it('of an edit sends the id of the row it read, and none for a skill that has none', () => {
    expect(saveBody(draft, { savedAt: '2026-12-03T09:15:42+00:00', id: 7 })).toEqual({
      description: ' A line ',
      instructions: '  <b>Text</b>\n\n',
      tools: ['send_message'],
      saved_at: '2026-12-03T09:15:42+00:00',
      id: 7,
    })
    expect(saveBody(draft, { savedAt: null, id: null })).not.toHaveProperty('id')
    expect(saveBody(draft, { savedAt: null })).not.toHaveProperty('id')
    expect(saveBody(draft, null)).not.toHaveProperty('id')
  })
})

describe('toolChoices', () => {
  it('offers every registered tool with its description, in the registry\'s order', () => {
    expect(
      toolChoices(
        [
          { name: 'send_message', description: 'Sends it.' },
          { name: 'lookup', description: null },
        ],
        [],
      ),
    ).toEqual([
      { name: 'send_message', text: 'Sends it.', missing: false, registered: true },
      { name: 'lookup', text: 'Its description cannot be read here.', missing: true, registered: true },
    ])
  })

  it('adds a tool the skill names that is not registered, once, said so', () => {
    expect(toolChoices([{ name: 'lookup', description: 'Looks.' }], ['gone', 'lookup', 'gone'])).toEqual([
      { name: 'lookup', text: 'Looks.', missing: false, registered: true },
      { name: 'gone', text: 'not registered here', missing: true, registered: false },
    ])
  })

  it('offers nothing when nothing is registered or named', () => {
    expect(toolChoices([], [])).toEqual([])
  })
})

describe('refusedTools', () => {
  it('names the tools a problem of the tools says are not registered, once each; none of another sentence', () => {
    expect(refusedTools(['no tool is registered as "gone"', 'no tool is registered as "away"', 'no tool is registered as "gone"'])).toEqual(['gone', 'away'])
    expect(refusedTools(['tools must be a list of tool names'])).toEqual([])
    expect(refusedTools(['no tool is registered as "with "quotes""'])).toEqual(['with "quotes"'])
    expect(refusedTools([])).toEqual([])
  })
})

const SAVE_UNANSWERED = 'No answer came: the skill may have been saved. Look at the skills before saving it again.'

describe('saveOutcome', () => {
  const none = { name: [], description: [], instructions: [], tools: [] }

  it('a 201 or a 200 goes to the skill saved', () => {
    expect(saveOutcome(201, { skill: { name: 'draft-message' } })).toEqual({ go: 'draft-message', fields: none, alert: null })
    expect(saveOutcome(200, { skill: { name: 'draft-message' } })).toEqual({ go: 'draft-message', fields: none, alert: null })
  })

  it('a 422 says each problem under its field', () => {
    expect(
      saveOutcome(422, {
        message: 'The skill has problems.',
        problems: {
          name: ['name must not be digits only'],
          description: ['description must be at most 1024 characters'],
          tools: ['no tool is registered as "gone"', 'no tool is registered as "away"'],
        },
      }),
    ).toEqual({
      go: null,
      fields: {
        name: ['name must not be digits only'],
        description: ['description must be at most 1024 characters'],
        instructions: [],
        tools: ['no tool is registered as "gone"', 'no tool is registered as "away"'],
      },
      alert: null,
    })
  })

  it("in an edit, whose name is no field, a 422 of the name is said in the alert, with the rest under their fields", () => {
    const rule = 'name must be lower-case letters and digits in words joined by single hyphens, at most 64 characters'
    expect(saveOutcome(422, { message: 'The skill has problems.', problems: { name: [rule] } }, true)).toEqual({ go: null, fields: none, alert: rule })
    expect(saveOutcome(422, { message: 'The skill has problems.', problems: { name: [rule], description: ['description must be a non-empty string'] } }, true)).toEqual({
      go: null,
      fields: { ...none, description: ['description must be a non-empty string'] },
      alert: rule,
    })
    // A new skill's name is a field: said under it.
    expect(saveOutcome(422, { problems: { name: [rule] } }, false).fields.name).toEqual([rule])
  })

  it('a 422 of no field says it in the alert, never silently', () => {
    expect(saveOutcome(422, { message: 'The skill has problems.', problems: { saved_at: ['saved_at must be the time the skill was read'] } })).toEqual({
      go: null,
      fields: none,
      alert: 'saved_at must be the time the skill was read',
    })
    expect(saveOutcome(422, { message: 'The skill has problems.' }).alert).toBe('The skill has problems.')
    expect(saveOutcome(422, null).alert).toBe('The skill could not be saved.')
  })

  // Fails without: a problem of no field said beside a field's own, and no alert for a field's alone.
  it('a 422 of a field and of no field says each in its place', () => {
    const description = ['description must be a non-empty string']
    const outcome = (problems: object) => saveOutcome(422, { message: 'The skill has problems.', problems })

    expect(outcome({ description, saved_at: ['a', 'b'] })).toEqual({ go: null, fields: { ...none, description }, alert: 'a b' })
    expect(outcome({ description }).alert).toBeNull()
  })

  it('a 409 is said in the alert, as the server says it', () => {
    for (const message of [
      'A skill of that name is in the library already.',
      'A skill of that name is read from files, and files are edited in the code.',
      'This skill has been saved since you opened it: your text is kept here; read the skill again before you save.',
      'A file of this name is read in its place: this one can only be deleted.',
    ]) {
      expect(saveOutcome(409, { message })).toEqual({ go: null, fields: none, alert: message })
    }
  })

  it("an edit's 404 is a skill deleted since the page read it; a new skill's keeps the server's sentence", () => {
    expect(saveOutcome(404, { message: 'Not found.' }, true)).toEqual({
      go: null,
      fields: none,
      alert: 'This skill has been deleted since you opened it: your text is kept here; copy it, and write the skill again as a new one.',
    })
    expect(saveOutcome(404, null, true).alert).toBe(
      'This skill has been deleted since you opened it: your text is kept here; copy it, and write the skill again as a new one.',
    )
  })

  // Fails without: a save that got no answer, or a success that names no skill, said as one that may have been made.
  it('says of a save with no answer, a new one or an edit, that it may have been made', () => {
    for (const [status, body] of [...NO_ANSWERS, [200, {}], [201, null]] as const) {
      for (const edit of [false, true]) {
        expect(saveOutcome(status, body, edit), `${status}`).toEqual({ go: null, fields: none, alert: SAVE_UNANSWERED })
      }
    }
  })

  // Fails without: `sent`; a read that failed before "Save my text over it" would say that a save may have been made.
  it('says of a failed read before the save, which sent nothing, that the skill could not be saved', () => {
    for (const [status, body] of NO_ANSWERS) {
      expect(saveOutcome(status, body, true, false), `${status}`).toEqual({ go: null, fields: none, alert: 'The skill could not be saved.' })
    }
  })

  it('a 404, a 403, an ended session and another status', () => {
    expect(saveOutcome(404, { message: 'Not found.' }).alert).toBe('Not found.')
    expect(saveOutcome(403, { message: 'This action is unauthorized.' }).alert).toBe('You may not write a skill.')
    expect(saveOutcome(419, { message: 'CSRF token mismatch.' }).alert).toBe('Your session has ended: reload the page to save the skill.')
    expect(saveOutcome(401, null).alert).toBe('Your session has ended: reload the page to save the skill.')
    // The server's own words only for a 404, a 409 or a 422: never an unknown status's.
    expect(saveOutcome(418, { message: "I'm a teapot" }).alert).toBe('The skill could not be saved.')
  })

  // Fails without: the steps of saveOutcome() for an answer whose status or message has no words of its own.
  it('says that the skill could not be saved of a 404 and a 409 without a message, and of a 413 and a 429', () => {
    const failed = { go: null, fields: none, alert: 'The skill could not be saved.' }

    expect(saveOutcome(404, null)).toEqual(failed)
    expect(saveOutcome(409, null)).toEqual(failed)
    expect(saveOutcome(409, null, true)).toEqual(failed)
    expect(saveOutcome(413, { message: 'Too large.' })).toEqual(failed)
    expect(saveOutcome(429, { message: 'Too Many Attempts.' })).toEqual(failed)
  })
})

describe('isStale', () => {
  const stale = { message: 'This skill has been saved since you opened it: your text is kept here; read the skill again before you save.' }

  it("is an edit's 409 of a save after another's, and only that", () => {
    expect(isStale(409, stale, true)).toBe(true)
    expect(REFUSED.stale).toBe(stale.message)
    expect(isStale(409, stale, false)).toBe(false)
    expect(isStale(409, { message: 'A file of this name is read in its place: this one can only be deleted.' }, true)).toBe(false)
    expect(isStale(409, null, true)).toBe(false)
    expect(isStale(422, stale, true)).toBe(false)
    expect(isStale(200, stale, true)).toBe(false)
  })
})

describe('deleteOutcome', () => {
  it('deleted, or what the dialog says', () => {
    expect(deleteOutcome(200, { deleted: true })).toEqual({ deleted: true, alert: null })
    // The library's row is gone, and a file of its name is what the server reads now: what was asked is so.
    expect(deleteOutcome(409, { message: 'This skill is read from files: it is edited in the code.' })).toEqual({ deleted: true, alert: null })
    // The stale refusal of a delete: the row was deleted and made again, so the edit's sentence does not fit.
    expect(deleteOutcome(409, { message: REFUSED.stale })).toEqual({
      deleted: false,
      alert: 'This skill was deleted and made again since you opened it, so it was not deleted: open it again to delete the new one.',
    })
    // Deleted meanwhile by another: what was asked is so, and the page goes on as after a delete.
    expect(deleteOutcome(404, { message: 'Not found.' })).toEqual({ deleted: true, alert: null })
    expect(deleteOutcome(404, null)).toEqual({ deleted: true, alert: null })
    expect(deleteOutcome(403, null).alert).toBe('You may not write a skill.')
    expect(deleteOutcome(419, null).alert).toBe('Your session has ended: reload the page to delete the skill.')
    expect(deleteOutcome(401, null).alert).toBe('Your session has ended: reload the page to delete the skill.')
    expect(deleteOutcome(418, { message: "I'm a teapot" }).alert).toBe('The skill could not be deleted.')
    expect(deleteOutcome(422, { message: 'The body must be JSON.' }).alert).toBe('The body must be JSON.')
    expect(deleteOutcome(422, null).alert).toBe('The skill could not be deleted.')
    expect(deleteOutcome(409, null)).toEqual({ deleted: false, alert: 'The skill could not be deleted.' })
    expect(deleteOutcome(413, { message: 'Too large.' }).alert).toBe('The skill could not be deleted.')
    expect(deleteOutcome(429, { message: 'Too Many Attempts.' }).alert).toBe('The skill could not be deleted.')
  })

  // Fails without: a delete that got no answer, or a 200 that does not say deleted, said as one that may have been made.
  it('says of a delete with no answer that it may have been made', () => {
    for (const [status, body] of [...NO_ANSWERS, [200, {}]] as const) {
      expect(deleteOutcome(status, body), `${status}`).toEqual({ deleted: false, alert: DELETE_UNANSWERED })
    }
  })
})

describe('editRefusal', () => {
  const file = { name: 'draft-message', origin: 'files', hidden: false }

  it('a skill written here may be edited', () => {
    expect(editRefusal({ name: 'office-hours', origin: 'database', hidden: false }, null)).toBeNull()
  })

  it('a name the library does not have, a file\'s skill and a row a file hides say the route\'s sentence', () => {
    expect(editRefusal(null, null)).toBe('Not found.')
    expect(editRefusal(file, [{ name: 'draft-message', origin: 'files' }])).toBe('This skill is read from files: it is edited in the code.')
    expect(editRefusal(file, null)).toBe('This skill is read from files: it is edited in the code.')
    expect(
      editRefusal(file, [
        { name: 'draft-message', origin: 'files' },
        { name: 'draft-message', origin: 'database' },
      ]),
    ).toBe('A file of this name is read in its place: this one can only be deleted.')
    expect(editRefusal({ name: 'draft-message', origin: 'database', hidden: true }, null)).toBe(
      'A file of this name is read in its place: this one can only be deleted.',
    )
  })

  it('a skill named new, whose edit address is under the form\'s, is neither edited nor deleted here', () => {
    const sentence = '"new" is the address of the form for a new skill: a skill of that name is not edited or deleted here.'
    expect(editRefusal({ name: 'new', origin: 'database', hidden: false }, null)).toBe(sentence)
    expect(editRefusal({ name: 'new', origin: 'files', hidden: false }, [{ name: 'new', origin: 'files' }])).toBe(sentence)
  })

  it('a row whose stored name breaks the rule can only be deleted, decided by the name, not by its problem', () => {
    const sentence = 'Its name breaks the rule for names: this skill can only be deleted.'
    for (const name of ['Draft', 'draft--message', '12', 'a'.repeat(65)]) {
      expect(editRefusal({ name, origin: 'database', hidden: false }, null), name).toBe(sentence)
    }
  })
})

describe('formPlace', () => {
  it('reads, then fails, then says a name not found, then refuses one who may not edit, then a refusal, then the form', () => {
    expect(formPlace({ reads: ['loading', 'ready'], canEdit: true, refusal: null })).toEqual({ state: 'loading', sentence: null })
    expect(formPlace({ reads: ['ready', 'failed'], canEdit: true, refusal: null })).toEqual({ state: 'failed', sentence: null })
    expect(formPlace({ reads: ['forbidden', 'ready'], canEdit: false, refusal: null })).toEqual({ state: 'forbidden', sentence: null })
    expect(formPlace({ reads: ['missing', 'ready'], canEdit: false, refusal: null })).toEqual({ state: 'missing', sentence: 'Not found.' })
    expect(formPlace({ reads: ['ready', 'ready'], canEdit: false, refusal: 'This skill is read from files: it is edited in the code.' })).toEqual({
      state: 'forbidden',
      sentence: 'You may not write a skill.',
    })
    expect(formPlace({ reads: ['ready'], canEdit: true, refusal: 'This skill is read from files: it is edited in the code.' })).toEqual({
      state: 'forbidden',
      sentence: 'This skill is read from files: it is edited in the code.',
    })
    expect(formPlace({ reads: ['ready', 'ready'], canEdit: true, refusal: null })).toEqual({ state: 'ready', sentence: null })
  })
})

describe('deleteBody', () => {
  it('sends the id of the row the page read, and no body for a skill without one', () => {
    expect(deleteBody(7)).toEqual({ id: 7 })
    expect(deleteBody(null)).toBeUndefined()
    expect(deleteBody(undefined)).toBeUndefined()
  })
})
