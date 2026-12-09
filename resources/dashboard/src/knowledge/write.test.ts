import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { effectScope, ref, type Ref, watch } from 'vue'
import { ApiError, UnreadAnswer } from '../api'
import { FILE_REFUSALS } from './files'
import {
  addedSentence,
  addFailure,
  addOutcome,
  baseBody,
  brokenFields,
  brokenFile,
  brokenText,
  deleteBody,
  deletedSentence,
  deleteFailure,
  deleteOutcome,
  deletePath,
  RENAME,
  renameBody,
  renameFailure,
  renameOutcome,
  deleteQuestion,
  deleteStamp,
  descriptionCount,
  DOCUMENT,
  documentBody,
  fillOfFile,
  formPlace,
  goneOf,
  hasPage,
  isEdited,
  leaveQuestion,
  moved,
  movedSentence,
  named,
  nameRefusal,
  NOT_HERE,
  orderBody,
  orderFailure,
  orderOutcome,
  overName,
  refusalOfSentence,
  REFUSED,
  savedSentence,
  saveFailure,
  saveOutcome,
  sentPreview,
  textCount,
  UNREAD,
  UPLOAD,
  uploadWords,
  useSay,
  ORDER,
  whoseName,
  WRITE,
} from './write'

const STALE_BASE = 'This knowledge base has been changed since you opened it: read it again before you save.'
const STALE_DOCUMENT = 'This document has been saved since you opened it: your text is kept here; read the document again before you save.'
const STALE_BASE_DELETE = 'This knowledge base has been changed since you opened it: read it again before you delete it.'
const STALE_DOCUMENT_DELETE = 'This document has been saved since you opened it: read it again before you delete it.'
const BASE_TAKEN = 'A knowledge base of that name is in the library already.'
const NO_TABLES = "The library's tables are not there yet: run the migrations."
const DOCUMENT_GONE = 'This document is no longer in the library: your text is kept here; copy it, and add it again as a new document.'
const NONE = { name: [], description: [], text: [] }

describe('the words of writing the library of knowledge', () => {
  it("are the plan's, exactly", () => {
    expect(WRITE.newBase).toBe('New knowledge base')
    expect(WRITE.editHeading).toBe('Edit the description')
    expect(WRITE.edit).toBe('Edit the description')
    expect(WRITE.delete).toBe('Delete')
    expect(WRITE.nameLabel).toBe('Name')
    expect(WRITE.nameHelp).toBe(
      'Lower-case letters, digits and single hyphens, at most 64 characters, not digits only. A name is fixed once the base is made: versions hold their copies under it.',
    )
    expect(WRITE.nameFixed).toBe('A name is fixed once the base is made: versions hold their copies under it.')
    expect(WRITE.descriptionLabel).toBe('Description')
    expect(WRITE.descriptionHelp).toBe('One line for people who read the library. It is never sent to a model.')
    expect(WRITE.newNote).toBe('A node is offered the base once it holds a document. No version holds it until a node is given it and a version is saved.')
    expect(WRITE.editNote).toBe('Saving changes no version: a description is for people, and no copy holds it.')
    expect(WRITE.save).toBe('Save the knowledge base')
    expect(WRITE.saving).toBe('Saving…')
    expect(WRITE.cancel).toBe('Cancel')
    expect(WRITE.nameIsAddress).toBe('"new" is the address of this form: choose another name.')
    expect(WRITE.readNow).toBe('Read it as it is now')
    expect(WRITE.newTab).toBe('(opens in a new tab)')
    expect(WRITE.saveOver).toBe('Save my description over it')
    expect(WRITE.notAllowed).toBe('You may not write the library of knowledge.')
    expect(WRITE.backToLibrary).toBe('Back to the knowledge bases')
    expect(WRITE.deleteBase).toBe('Delete the knowledge base')
    expect(WRITE.deleteDocument).toBe('Delete the document')
    expect(WRITE.deleting).toBe('Deleting…')
    expect(WRITE.readAgain).toBe('Read it again')
    expect(WRITE.deletedMeanwhile).toBe('This knowledge base has been deleted since you opened it: your text is kept here; copy it.')
  })

  it("keeps the server's sentences it tells apart", () => {
    expect(REFUSED.staleBase).toBe(STALE_BASE)
    expect(REFUSED.staleDocument).toBe(STALE_DOCUMENT)
    expect(REFUSED.staleBaseDelete).toBe(STALE_BASE_DELETE)
    expect(REFUSED.staleDocumentDelete).toBe(STALE_DOCUMENT_DELETE)
  })

  it('says why a base named new has no page, of its own', () => {
    expect(NOT_HERE.newName).toBe('"new" is the address of the form for a new knowledge base: a base of that name is not written here.')
  })

  it('says who a save is credited to, and when nobody can be read', () => {
    expect(whoseName('ada@example.com')).toBe('It is saved under your name, ada@example.com.')
    for (const none of [null, undefined, '']) {
      expect(whoseName(none)).toBe('Your name could not be read: it is saved without one.')
    }
  })

  it('says what a save and a delete announce', () => {
    expect(savedSentence('harbour-office')).toBe('harbour-office is saved.')
    expect(deletedSentence('harbour-office')).toBe('harbour-office is deleted.')
  })
})

describe('the name new', () => {
  it('is refused by the form, being its address; any other name is the server\'s to judge', () => {
    expect(nameRefusal('new')).toBe('"new" is the address of this form: choose another name.')

    for (const name of ['', 'New', 'new-base', ' new', 'harbour-office', 'Not a name']) {
      expect(nameRefusal(name), name).toBeNull()
    }
  })

  it('has no page', () => {
    expect(hasPage('new')).toBe(false)
    expect(hasPage('harbour-office')).toBe(true)
    expect(hasPage('New')).toBe(true)
  })
})

describe('baseBody', () => {
  it("is a new base's name and description, as typed", () => {
    expect(baseBody({ name: ' e2e-new ', description: '  A line.  ' }, null)).toEqual({ name: ' e2e-new ', description: '  A line.  ' })
  })

  it("is an edit's description and the stamp the page read, never its name", () => {
    expect(baseBody({ name: 'harbour-office', description: 'A line.' }, { stamp: 1764763200 })).toEqual({ description: 'A line.', stamp: 1764763200 })
  })

  it('sends a stamp the page could not read as null', () => {
    expect(baseBody({ name: 'x', description: '' }, { stamp: null })).toEqual({ description: '', stamp: null })
  })
})

describe('descriptionCount', () => {
  it('follows the text, by character, as the server counts', () => {
    expect(descriptionCount('')).toEqual({ text: '0 of 255 characters.', over: false })
    expect(descriptionCount('x'.repeat(118))).toEqual({ text: '118 of 255 characters.', over: false })
    expect(descriptionCount('😀ą')).toEqual({ text: '2 of 255 characters.', over: false })
  })

  it('turns past 255, not at it', () => {
    expect(descriptionCount('x'.repeat(255)).over).toBe(false)
    expect(descriptionCount('x'.repeat(256))).toEqual({ text: '256 of 255 characters.', over: true })
  })
})

describe('isEdited', () => {
  it('is any field that is not what the form opened with', () => {
    const opened = { name: 'a', description: 'b' }

    expect(isEdited(opened, { ...opened })).toBe(false)
    expect(isEdited(opened, { ...opened, description: 'c' })).toBe(true)
    expect(isEdited(opened, { ...opened, name: 'x' })).toBe(true)
  })
})

describe('leaveQuestion', () => {
  it('is asked of a base or a document with edits not stored, in its own words', () => {
    expect(leaveQuestion('base', { edited: true, own: false })).toBe('Leave without saving? Your edits to this knowledge base are not stored.')
    expect(leaveQuestion('document', { edited: true, own: false })).toBe('Leave without saving? Your edits to this document are not stored.')
  })

  it('is not asked without edits, or when the form goes on after a save', () => {
    expect(leaveQuestion('base', { edited: false, own: false })).toBeNull()
    expect(leaveQuestion('base', { edited: true, own: true })).toBeNull()
    expect(leaveQuestion('document', { edited: false, own: true })).toBeNull()
  })
})

describe('saveOutcome', () => {
  it('says a 200 and a 201 saved', () => {
    for (const status of [200, 201]) {
      for (const what of ['base', 'description', 'document', 'new-document'] as const) {
        expect(saveOutcome(status, { base: { name: 'x' } }, what), `${status} ${what}`).toEqual({ saved: true, fields: NONE, alert: null, stale: false })
      }
    }
  })

  it("says a 422's problems under their fields", () => {
    const body = { message: 'Invalid.', problems: { name: ['name must be one thing'], description: ['description must be one line of at most 255 characters'] } }

    expect(saveOutcome(422, body, 'base')).toEqual({
      saved: false,
      fields: { name: ['name must be one thing'], description: ['description must be one line of at most 255 characters'], text: [] },
      alert: null,
      stale: false,
    })
  })

  it("says a description's own problem of the name in the alert, the name being text there", () => {
    const outcome = saveOutcome(422, { message: 'Invalid.', problems: { name: ['name must be one thing'], description: ['description must be one line of at most 255 characters'] } }, 'description')

    expect(outcome.fields).toEqual({ name: [], description: ['description must be one line of at most 255 characters'], text: [] })
    expect(outcome.alert).toBe('name must be one thing')
  })

  it('says a 422 of the stamp alone in the alert, with no field', () => {
    const outcome = saveOutcome(422, { message: 'Invalid.', problems: { stamp: ['stamp must be the stamp the page read'] } }, 'description')

    expect(outcome).toEqual({ saved: false, fields: NONE, alert: 'stamp must be the stamp the page read', stale: false })
  })

  it('says the stamp beside a field, in the alert, and the field under it', () => {
    const outcome = saveOutcome(422, { message: 'Invalid.', problems: { description: ['d'], stamp: ['s'] } }, 'description')

    expect(outcome.fields.description).toEqual(['d'])
    expect(outcome.alert).toBe('s')
  })

  it("says the server's message of a 422 that names no problem, else its own", () => {
    expect(saveOutcome(422, { message: 'The body is wrong.' }, 'base').alert).toBe('The body is wrong.')
    expect(saveOutcome(422, null, 'base').alert).toBe('The knowledge base could not be saved.')
    expect(saveOutcome(422, { message: 'x', problems: [] }, 'document').alert).toBe('x')
  })

  it("reads a new document's problems at place 0, an object by place", () => {
    const outcome = saveOutcome(422, { message: 'Invalid.', problems: { 0: { name: ['name must be at most 255 bytes'], text: ['text must not be blank'] } } }, 'new-document')

    expect(outcome.fields).toEqual({ name: ['name must be at most 255 bytes'], description: [], text: ['text must not be blank'] })
    expect(outcome.alert).toBeNull()
  })

  it("says a document list's own problem in the alert", () => {
    const outcome = saveOutcome(422, { message: 'Invalid.', problems: { documents: ['documents must be a list of at least one document'] } }, 'new-document')

    expect(outcome.alert).toBe('documents must be a list of at least one document')
  })

  it("says a taken name of a base in the alert, in the server's sentence", () => {
    expect(saveOutcome(409, { message: BASE_TAKEN }, 'base')).toEqual({ saved: false, fields: NONE, alert: BASE_TAKEN, stale: false })
  })

  it('says a stale save of a description, and for no other 409', () => {
    expect(saveOutcome(409, { message: STALE_BASE }, 'description')).toEqual({ saved: false, fields: NONE, alert: STALE_BASE, stale: true })
    expect(saveOutcome(409, { message: STALE_DOCUMENT }, 'document').stale).toBe(true)

    expect(saveOutcome(409, { message: STALE_DOCUMENT }, 'description').stale).toBe(false)
    expect(saveOutcome(409, { message: STALE_BASE }, 'document').stale).toBe(false)
    expect(saveOutcome(409, { message: STALE_BASE }, 'base').stale).toBe(false)
    expect(saveOutcome(409, { message: STALE_BASE }, 'new-document').stale).toBe(false)
    expect(saveOutcome(409, { message: BASE_TAKEN }, 'description').stale).toBe(false)
    expect(saveOutcome(409, { message: NO_TABLES }, 'description').stale).toBe(false)
    expect(saveOutcome(409, { message: 'Something else.' }, 'description').stale).toBe(false)
  })

  it("says a 409 for want of the tables in the server's sentence", () => {
    expect(saveOutcome(409, { message: NO_TABLES }, 'base')).toEqual({ saved: false, fields: NONE, alert: NO_TABLES, stale: false })
  })

  it('says a 409 with no sentence in the page\'s own', () => {
    expect(saveOutcome(409, null, 'base').alert).toBe('The knowledge base could not be saved.')
    expect(saveOutcome(409, { message: '' }, 'document').alert).toBe('The document could not be saved.')
  })

  it("says a description's save answered 404 is of a base deleted since", () => {
    expect(saveOutcome(404, { message: 'Not found.' }, 'description').alert).toBe(
      'This knowledge base has been deleted since you opened it: your text is kept here; copy it.',
    )
  })

  it("says a document's save answered 404 is of a document gone", () => {
    expect(saveOutcome(404, { message: 'Not found.' }, 'document').alert).toBe(
      'This document is no longer in the library: your text is kept here; copy it, and add it again as a new document.',
    )
  })

  it('says a new document saved to a base deleted meanwhile is of a base gone, whatever the server says', () => {
    const gone = 'This knowledge base has been deleted since you opened it: your text is kept here; copy it.'
    expect(saveOutcome(404, { message: 'Not found.' }, 'new-document').alert).toBe(gone)
    expect(saveOutcome(404, null, 'new-document').alert).toBe(gone)
  })

  it("says the server's sentence of a 404 where the page has none of its own", () => {
    expect(saveOutcome(404, null, 'base').alert).toBe('The knowledge base could not be saved.')
  })

  it('says a 403 and a session ended', () => {
    expect(saveOutcome(403, { message: 'Forbidden.' }, 'base').alert).toBe('You may not write the library of knowledge.')

    for (const status of [401, 419]) {
      expect(saveOutcome(status, { message: 'CSRF token mismatch.' }, 'base').alert, String(status)).toBe('Your session has ended: reload the page to save.')
    }
  })

  it("says what could not be saved of a 500 and of no answer, never in the server's words", () => {
    expect(saveOutcome(500, { message: 'Server Error' }, 'base').alert).toBe('The knowledge base could not be saved.')
    expect(saveOutcome(0, null, 'description').alert).toBe('The knowledge base could not be saved.')
    expect(saveOutcome(500, { message: 'Server Error' }, 'document').alert).toBe('The document could not be saved.')
    expect(saveOutcome(0, null, 'new-document').alert).toBe('The document could not be saved.')
    expect(saveOutcome(415, { message: 'The body must be JSON.' }, 'base').alert).toBe('The knowledge base could not be saved.')
  })
})

describe('deleteQuestion of a base', () => {
  it('counts its documents and the versions that hold it', () => {
    expect(deleteQuestion({ kind: 'base', name: 'harbour-office', documents: 3, versions: 3 })).toEqual({
      heading: 'Delete harbour-office?',
      text: 'Its 3 documents are deleted with it. 3 versions hold it and keep their copies. This cannot be undone.',
      button: 'Delete the knowledge base',
    })
  })

  it('says one document, one version', () => {
    expect(deleteQuestion({ kind: 'base', name: 'a', documents: 1, versions: 1 }).text).toBe(
      'Its document is deleted with it. 1 version holds it and keeps its copy. This cannot be undone.',
    )
  })

  it('says none', () => {
    expect(deleteQuestion({ kind: 'base', name: 'a', documents: 0, versions: 0 }).text).toBe('It holds no document. No version holds it. This cannot be undone.')
  })

  it('counts a thousand with its separator', () => {
    expect(deleteQuestion({ kind: 'base', name: 'a', documents: 1200, versions: 2 }).text).toBe(
      'Its 1,200 documents are deleted with it. 2 versions hold it and keep their copies. This cannot be undone.',
    )
  })
})

describe('deleteQuestion of a document', () => {
  it('says where it is taken from, and that a version keeps its documents', () => {
    expect(deleteQuestion({ kind: 'document', name: 'Opening hours.md', base: 'harbour-office' })).toEqual({
      heading: 'Delete Opening hours.md?',
      text: 'It is taken out of harbour-office. A version that holds the base keeps the documents it was made with. This cannot be undone.',
      button: 'Delete the document',
    })
  })

  it('says a name as it is, never as markup', () => {
    expect(deleteQuestion({ kind: 'document', name: '<img src=x>', base: 'b' }).heading).toBe('Delete <img src=x>?')
  })
})

describe('deleteOutcome', () => {
  it("says a base's delete done", () => {
    expect(deleteOutcome(200, { deleted: true })).toEqual({ deleted: true, alert: null, stale: false })
  })

  it("says a document's delete done, which answers the base", () => {
    expect(deleteOutcome(200, { base: { name: 'x' }, can: { edit: true }, actor: null })).toEqual({ deleted: true, alert: null, stale: false })
  })

  it('counts a 404 as deleted: what was asked is so', () => {
    expect(deleteOutcome(404, { message: 'Not found.' })).toEqual({ deleted: true, alert: null, stale: false })
  })

  it('reads the refusal of a delete by id of a base another renamed meanwhile as a stale base, to be read again', () => {
    // Fails without: the RENAME.fixed branch of deleteOutcome()
    expect(deleteOutcome(409, { message: RENAME.fixed })).toEqual({ deleted: false, alert: REFUSED.staleBaseDelete, stale: true })
  })

  it('does not count a 200 that says nothing of a delete', () => {
    expect(deleteOutcome(200, { deleted: false })).toEqual({ deleted: false, alert: 'It could not be deleted.', stale: false })
    expect(deleteOutcome(200, null)).toEqual({ deleted: false, alert: 'It could not be deleted.', stale: false })
  })

  it('says a 403 and a session ended', () => {
    expect(deleteOutcome(403, { message: 'x' })).toEqual({ deleted: false, alert: 'You may not write the library of knowledge.', stale: false })

    for (const status of [401, 419]) {
      expect(deleteOutcome(status, null), String(status)).toEqual({ deleted: false, alert: 'Your session has ended: reload the page to delete.', stale: false })
    }
  })

  it("says a 409 and a 422 in the server's sentence", () => {
    expect(deleteOutcome(409, { message: NO_TABLES })).toEqual({ deleted: false, alert: NO_TABLES, stale: false })
    expect(deleteOutcome(422, { message: 'Invalid.' })).toEqual({ deleted: false, alert: 'Invalid.', stale: false })
  })

  it("says a delete refused as stale in the server's sentence, and that it is stale, which offers to read again", () => {
    expect(deleteOutcome(409, { message: STALE_BASE_DELETE })).toEqual({ deleted: false, alert: STALE_BASE_DELETE, stale: true })
    expect(deleteOutcome(409, { message: STALE_DOCUMENT_DELETE })).toEqual({ deleted: false, alert: STALE_DOCUMENT_DELETE, stale: true })
    // A save's stale sentence, or a stale sentence with another status, is not a delete's.
    expect(deleteOutcome(409, { message: STALE_BASE }).stale).toBe(false)
    expect(deleteOutcome(422, { message: STALE_BASE_DELETE }).stale).toBe(false)
  })

  it("says a 500 and no answer in the page's own words, never in the server's", () => {
    expect(deleteOutcome(500, { message: 'Server Error' })).toEqual({ deleted: false, alert: 'It could not be deleted.', stale: false })
    expect(deleteOutcome(0, null)).toEqual({ deleted: false, alert: 'It could not be deleted.', stale: false })
    expect(deleteOutcome(409, null)).toEqual({ deleted: false, alert: 'It could not be deleted.', stale: false })
  })
})

describe('deleteStamp', () => {
  const document = (stamp: number | null) => ({ id: 1, name: 'a.txt', bytes: 1, text: 'x', stamp })

  it("is the latest of the base's stamp and its documents', which a base's delete sends", () => {
    expect(deleteStamp({ stamp: 100, contents: [document(90), document(105), document(101)] })).toBe(105)
    expect(deleteStamp({ stamp: 110, contents: [document(90)] })).toBe(110)
    expect(deleteStamp({ stamp: 100, contents: [] })).toBe(100)
  })

  it('passes over a stamp that could not be read, and is null when none could', () => {
    expect(deleteStamp({ stamp: null, contents: [document(90), document(null)] })).toBe(90)
    expect(deleteStamp({ stamp: null, contents: [document(null)] })).toBeNull()
    expect(deleteStamp({ stamp: null, contents: [] })).toBeNull()
  })
})

describe('the id of the base the page read', () => {
  it('is sent by an edit, an order and a delete of a base, and left out when there is none', () => {
    expect(baseBody({ name: 'x', description: 'A.' }, { stamp: 5, id: 7 })).toEqual({ description: 'A.', stamp: 5, id: 7 })
    expect(baseBody({ name: 'x', description: 'A.' }, { stamp: 5, id: null })).not.toHaveProperty('id')
    expect(baseBody({ name: 'x', description: 'A.' }, { stamp: 5 })).not.toHaveProperty('id')
    expect(baseBody({ name: 'x', description: 'A.' }, null)).not.toHaveProperty('id')
    expect(orderBody([2, 1], 5, 7)).toEqual({ order: [2, 1], stamp: 5, id: 7 })
    expect(orderBody([2, 1], 5)).toEqual({ order: [2, 1], stamp: 5 })
    expect(deleteBody({ kind: 'base', name: 'faq', documents: 2, versions: 0, stamp: 105, baseId: 7 })).toEqual({ stamp: 105, id: 7 })
    expect(deleteBody({ kind: 'base', name: 'faq', documents: 2, versions: 0, stamp: 105, baseId: null })).toEqual({ stamp: 105 })
    expect(deleteBody({ kind: 'document', name: 'a.txt', base: 'faq', id: 7, stamp: 3 })).toEqual({ stamp: 3 })
  })

  it('refused as stale on a delete is the delete sentence, and on an order the order sentence, never the edit one', () => {
    expect(deleteOutcome(409, { message: STALE_BASE_DELETE })).toEqual({ deleted: false, alert: STALE_BASE_DELETE, stale: true })
    expect(orderOutcome(409, { message: STALE_BASE })).toMatchObject({ reread: true })
  })
})

describe('deleteBody', () => {
  it('sends the stamp the page read of what it deletes', () => {
    expect(deleteBody({ kind: 'base', name: 'faq', documents: 2, versions: 0, stamp: 105 })).toEqual({ stamp: 105 })
    expect(deleteBody({ kind: 'document', name: 'a.txt', base: 'faq', id: 7, stamp: null })).toEqual({ stamp: null })
  })
})

describe('formPlace', () => {
  const ok = { canEdit: true, refusal: null }

  it('is loading while any read is', () => {
    expect(formPlace({ reads: ['ready', 'loading'], ...ok })).toEqual({ state: 'loading', sentence: null })
  })

  it('is failed or forbidden by what a read is, before anything of the page', () => {
    expect(formPlace({ reads: ['failed', 'ready'], ...ok })).toEqual({ state: 'failed', sentence: null })
    expect(formPlace({ reads: ['forbidden'], ...ok })).toEqual({ state: 'forbidden', sentence: null })
  })

  it('says a base the library lacks in the base\'s own sentence', () => {
    expect(formPlace({ reads: ['missing'], ...ok })).toEqual({ state: 'missing', sentence: 'There is no knowledge base of that name in the library.' })
  })

  it('refuses one who may not edit, with the sentence', () => {
    expect(formPlace({ reads: ['ready'], canEdit: false, refusal: null })).toEqual({ state: 'forbidden', sentence: 'You may not write the library of knowledge.' })
  })

  it("refuses with the page's own reason", () => {
    expect(formPlace({ reads: ['ready'], canEdit: true, refusal: NOT_HERE.newName })).toEqual({ state: 'forbidden', sentence: NOT_HERE.newName })
  })

  it('is ready when all is read and allowed', () => {
    expect(formPlace({ reads: ['ready', 'ready'], ...ok })).toEqual({ state: 'ready', sentence: null })
  })
})

describe("the words of a document's form", () => {
  it("are the plan's, exactly", () => {
    expect(DOCUMENT).toMatchObject({
      newHeading: 'New document',
      editHeading: 'Edit a document',
      nameLabel: 'Name',
      nameHelp: 'The model sees it above the text, as a heading. One line, and no other document of this base may bear it.',
      textLabel: 'Text',
      fill: 'Fill from a file',
      openWide: 'Open wide',
      textHelp:
        'Sent to the model as it stands here: Markdown is kept as text. "Fill from a file" reads a .txt or .md file from your computer into this box, in place of what it holds; nothing is saved until you save.',
      save: 'Save the document',
      saveOver: 'Save my text over it',
      noteHeading: 'What a node is sent',
      noteLead: 'After its instructions, each document of the base in order, under a line of its name:',
      noSuchDocument: 'There is no such document in this knowledge base.',
    })
    expect(DOCUMENT.lead('harbour-office')).toBe(
      'Saving changes the library and nothing else. A version that holds harbour-office keeps the documents it was made with until a draft is made with these.',
    )
    expect(DOCUMENT.read('Parking.md')).toBe('Parking.md is read into the text.')
  })
})

describe('documentBody', () => {
  it('is a list of the one document for a new one, as typed', () => {
    expect(documentBody({ name: ' Hours.md ', text: 'a\r\nb ' }, null)).toEqual({ documents: [{ name: ' Hours.md ', text: 'a\r\nb ' }] })
  })

  it('names the stamp the page read for an edit, a null as a null', () => {
    expect(documentBody({ name: 'Hours.md', text: 'x' }, { stamp: 1764720000 })).toEqual({ name: 'Hours.md', text: 'x', stamp: 1764720000 })
    expect(documentBody({ name: 'Hours.md', text: 'x' }, { stamp: null })).toEqual({ name: 'Hours.md', text: 'x', stamp: null })
  })
})

describe('overName', () => {
  it("follows a rename made meanwhile when the form's name was not touched, and says so", () => {
    // Fails without: the `typed === opened` branch of overName() in write.ts.
    expect(overName('Contact.txt', 'Contact.txt', 'Phone.txt')).toEqual({ name: 'Phone.txt', said: 'Phone.txt is saved: your text, under the name it was given meanwhile.' })
  })

  it('does not count surrounding blanks as a name typed: the name is as it was opened and follows the rename', () => {
    // Fails without: phpTrim() of the typed name in overName() in write.ts.
    expect(overName('Contact.txt', 'Contact.txt ', 'Phone.txt')).toEqual({ name: 'Phone.txt', said: 'Phone.txt is saved: your text, under the name it was given meanwhile.' })
    expect(overName('Contact.txt', '  Contact.txt', 'Contact.txt')).toEqual({ name: 'Contact.txt', said: null })
  })

  it('sends the name as it was when neither changed, and says nothing more', () => {
    // A pin: the plain case, nothing renamed and nothing typed, says nothing. Tried by hand: with `said` of the opened-name branch always the sentence (no `renamed ?`), this goes red.
    expect(overName('a.txt', 'a.txt', 'a.txt')).toEqual({ name: 'a.txt', said: null })
  })

  it("sends the typed name when only the form's changed", () => {
    // A pin: a name typed over a document nobody renamed is sent as typed and says nothing. Tried by hand: with `renamed &&` taken out of the typed branch's `said`, this goes red.
    expect(overName('a.txt', 'b.txt', 'a.txt')).toEqual({ name: 'b.txt', said: null })
  })

  it('keeps the typed name when both changed, and says another had renamed it, naming the name the server stores', () => {
    // Fails without: the "another had renamed it" sentence of overName() in write.ts.
    expect(overName('a.txt', 'b.txt', 'c.txt')).toEqual({ name: 'b.txt', said: 'b.txt is saved under the name you typed; another had renamed it c.txt.' })
    expect(overName('a.txt', '  b.txt ', 'c.txt')).toEqual({ name: '  b.txt ', said: 'b.txt is saved under the name you typed; another had renamed it c.txt.' })
  })

  it('says nothing more when both were renamed to one name', () => {
    // Fails without: the `phpTrim(typed) !== stored` condition of overName() in write.ts.
    expect(overName('a.txt', ' c.txt', 'c.txt')).toEqual({ name: ' c.txt', said: null })
  })
})

describe('textCount', () => {
  it('says nothing is 0 of 256 KiB, and a byte is 1', () => {
    expect(textCount('')).toEqual({ text: '0 of 256 KiB', over: false })
    expect(textCount('a')).toEqual({ text: '1 of 256 KiB', over: false })
  })

  it('rounds the KiB up: 1024 bytes are 1, 1025 are 2', () => {
    expect(textCount('a'.repeat(1024)).text).toBe('1 of 256 KiB')
    expect(textCount('a'.repeat(1025)).text).toBe('2 of 256 KiB')
  })

  it('is over only past 256 KiB, as the server stores the text', () => {
    expect(textCount('a'.repeat(256 * 1024))).toEqual({ text: '256 of 256 KiB', over: false })
    expect(textCount('a'.repeat(256 * 1024 + 1))).toEqual({ text: '257 of 256 KiB', over: true })
  })

  it('counts UTF-8 bytes, a mark and Windows line endings as the server stores them', () => {
    expect(textCount('😀'.repeat(256 * 1024 / 4))).toEqual({ text: '256 of 256 KiB', over: false })
    expect(textCount('\uFEFF' + 'a'.repeat(256 * 1024))).toEqual({ text: '256 of 256 KiB', over: false })
    expect(textCount('a'.repeat(256 * 1024 - 1) + '\r\n').over).toBe(false)
  })
})

describe('sentPreview', () => {
  it('is none until the form holds a name and a text', () => {
    expect(sentPreview('', 'text')).toBeNull()
    expect(sentPreview('Hours.md', '')).toBeNull()
    expect(sentPreview(' \t', 'text')).toBeNull()
    expect(sentPreview('Hours.md', ' \n\r')).toBeNull()
  })

  it('is the line of the name over the text', () => {
    expect(sentPreview('Hours.md', 'Mon 9-17')).toBe('=== Hours.md ===\nMon 9-17')
    expect(sentPreview('Hours.md', 'Mon\nTue')).toBe('=== Hours.md ===\nMon\nTue')
    expect(sentPreview('Hours.md', 'a\nb\nc')).toBe('=== Hours.md ===\na\nb\nc')
  })

  it('keeps the first three lines, and says there are more with an ellipsis', () => {
    expect(sentPreview('Hours.md', '1\n2\n3\n4\n5')).toBe('=== Hours.md ===\n1\n2\n3\n…')
    expect(sentPreview('Hours.md', '1\n2\n3\n')).toBe('=== Hours.md ===\n1\n2\n3')
  })

  it('reads the text as it is stored, and the name as the server trims it', () => {
    expect(sentPreview('  Hours.md\t', '\uFEFFa\r\nb\rc\rd')).toBe('=== Hours.md ===\na\nb\nc\n…')
  })
})

describe('the answers of a proxy that is not JSON', () => {
  const html = '<html><body><h1>413 Request Entity Too Large</h1></body></html>'

  it('are said in the page\'s own sentence for their status, never the proxy\'s words', () => {
    for (const what of ['base', 'description', 'document', 'new-document'] as const) {
      for (const body of [html, 'Bad gateway', null, undefined, 42, []]) {
        for (const status of [413, 502, 500, 0]) {
          const outcome = saveOutcome(status, body, what)
          expect(outcome.saved, `${what} ${status}`).toBe(false)
          expect(outcome.alert, `${what} ${status}`).toBe(what === 'base' || what === 'description' ? 'The knowledge base could not be saved.' : 'The document could not be saved.')
          expect(outcome.stale).toBe(false)
        }
      }
    }
  })

  it('give a 404, a 409 and a 422 their own sentence when the body carries no message', () => {
    expect(saveOutcome(404, html, 'document').alert).toBe(DOCUMENT_GONE)
    expect(saveOutcome(404, html, 'new-document').alert).toBe(WRITE.deletedMeanwhile)
    expect(saveOutcome(409, html, 'document')).toMatchObject({ alert: 'The document could not be saved.', stale: false })
    expect(saveOutcome(422, html, 'new-document').alert).toBe('The document could not be saved.')
    expect(saveOutcome(422, html, 'document').fields).toEqual(NONE)
  })

  it('take a delete without throwing', () => {
    for (const body of [html, 'x', null, undefined, 7]) {
      expect(deleteOutcome(502, body)).toEqual({ deleted: false, alert: 'It could not be deleted.', stale: false })
      expect(deleteOutcome(413, body)).toEqual({ deleted: false, alert: 'It could not be deleted.', stale: false })
      expect(deleteOutcome(409, body)).toEqual({ deleted: false, alert: 'It could not be deleted.', stale: false })
      expect(deleteOutcome(404, body)).toEqual({ deleted: true, alert: null, stale: false })
      expect(deleteOutcome(200, body)).toEqual({ deleted: false, alert: 'It could not be deleted.', stale: false })
    }
  })
})

describe('the words of the upload and of the order', () => {
  it("are K4's and K2's, each document named after the visible words", () => {
    expect(UPLOAD.open).toBe('Upload files')
    expect(UPLOAD.heading('harbour-office')).toBe('Upload files to harbour-office')
    expect(UPLOAD.lead).toBe('Each .txt or .md file becomes a document named as the file, added after the documents the base holds. All are added, or none.')
    expect(UPLOAD.choose).toBe('Choose files')
    expect(UPLOAD.chooseAgain).toBe('Choose files again')
    expect(UPLOAD.adding).toBe('Adding…')
    expect(named(UPLOAD.takeOut, 'Contact.txt')).toBe('Take out Contact.txt')
    expect(ORDER.up).toBe('Move up')
    expect(ORDER.down).toBe('Move down')
    expect(named(ORDER.up, 'Opening hours.md')).toBe('Move up Opening hours.md')
    expect(named(ORDER.down, 'Opening hours.md')).toBe('Move down Opening hours.md')
    expect(named(WRITE.delete, 'Opening hours.md')).toBe('Delete Opening hours.md')
    expect(named(DOCUMENT.edit, 'Opening hours.md')).toBe('Edit Opening hours.md')
  })
})

describe('the sentence of the files listed', () => {
  it('counts them, in the singular for one', () => {
    expect(UPLOAD.listedSentence(1)).toBe('1 file is listed.')
    expect(UPLOAD.listedSentence(3)).toBe('3 files are listed.')
    expect(UPLOAD.listedSentence(1200)).toBe('1,200 files are listed.')
  })
})

describe('fillOfFile', () => {
  const read = (name: string, refusal: 'name' | 'empty' | null = null) => ({ name, text: refusal === null ? 'text' : null, refusal })

  it('names a blank name field by the file, one space for each run of line breaks', () => {
    expect(fillOfFile(read('Parking.md'), '')).toEqual({ refusal: null, name: 'Parking.md' })
    // The field is one line, so what is seen is what is sent: each run of line breaks is one space.
    expect(fillOfFile(read('Day\nplan.txt'), '  ')).toEqual({ refusal: null, name: 'Day plan.txt' })
    expect(fillOfFile(read('Day\r\n\nplan.txt'), '')).toEqual({ refusal: null, name: 'Day plan.txt' })
  })

  it('leaves a name that is typed as it is', () => {
    expect(fillOfFile(read('Other.md'), 'Typed.md')).toEqual({ refusal: null, name: 'Typed.md' })
  })

  it('does not refuse a file for a name of its own that is over 255 bytes when the name is typed, since that name is not used', () => {
    expect(fillOfFile(read('n'.repeat(300) + '.txt', 'name'), 'Typed.md')).toEqual({ refusal: null, name: 'Typed.md' })
  })

  it('refuses it when the name field is blank, as it would be named by it', () => {
    expect(fillOfFile(read('n'.repeat(300) + '.txt', 'name'), '')).toMatchObject({ refusal: 'name' })
  })

  it('keeps every other refusal, typed name or none', () => {
    expect(fillOfFile(read('Empty.txt', 'empty'), 'Typed.md')).toMatchObject({ refusal: 'empty' })
    expect(fillOfFile(read('Empty.txt', 'empty'), '')).toMatchObject({ refusal: 'empty' })
  })
})

describe('uploadWords', () => {
  it('says nothing before a file is chosen: there is no button to add none', () => {
    expect(uploadWords(0, 0)).toEqual({ alert: null, add: '' })
  })

  it('counts the files listed on the button, and says nothing of sound ones', () => {
    expect(uploadWords(4, 0)).toEqual({ alert: null, add: 'Add 4 documents' })
    expect(uploadWords(1, 0)).toEqual({ alert: null, add: 'Add 1 document' })
  })

  it("says K4's alert for two of four and the plan's for one of four and for one file", () => {
    expect(uploadWords(4, 2)).toEqual({
      alert: 'Nothing is added: 2 of the 4 files cannot be read as documents. Take them out, or choose again.',
      add: 'Add 4 documents',
    })
    expect(uploadWords(4, 1).alert).toBe('Nothing is added: 1 of the 4 files cannot be read as a document. Take it out, or choose again.')
    expect(uploadWords(1, 1)).toEqual({ alert: 'Nothing is added: this file cannot be read as a document. Choose again.', add: 'Add 1 document' })
  })
})

describe('refusalOfSentence', () => {
  it('reads each sentence of the server about a name or a text as the reason the page gives', () => {
    expect(refusalOfSentence('name is taken by another document of this knowledge base')).toBe('held')
    expect(refusalOfSentence('name must be at most 255 bytes')).toBe('name')
    expect(refusalOfSentence('text must not be blank')).toBe('empty')
    expect(refusalOfSentence('text must be valid UTF-8')).toBe('encoding')
    expect(refusalOfSentence('text must be at most 256 KiB')).toBe('large')
  })

  it('knows no other sentence', () => {
    expect(refusalOfSentence('name must be one line that is not blank')).toBeNull()
    expect(refusalOfSentence('')).toBeNull()
    expect(refusalOfSentence('Something new.')).toBeNull()
  })
})

describe('addOutcome', () => {
  const html = '<html><body><h1>413 Request Entity Too Large</h1></body></html>'
  const base = { name: 'harbour-office', contents: [] }
  const TAKEN = 'name is taken by another document of this knowledge base'

  it('says a 201 added, whatever base it answers', () => {
    expect(addOutcome(201, { base, can: { edit: true }, actor: 'ada' })).toEqual({ places: {}, alert: null })
  })

  it('reads a 201 with no base as added, for the page to read again', () => {
    expect(addOutcome(201, null)).toEqual({ places: {}, alert: null })
    expect(addOutcome(200, 'x')).toEqual({ places: {}, alert: null })
  })

  it('names each place under the reason the page says for its sentence, from an object of places', () => {
    const outcome = addOutcome(422, {
      message: 'The knowledge has problems.',
      problems: { 1: { name: [TAKEN] }, 2: { text: ['text must not be blank'], name: ['name must be at most 255 bytes'] } },
    })

    expect(outcome.alert).toBeNull()
    expect(outcome.places).toEqual({
      1: 'The base already has a document of this name. Edit that one, or rename the file.',
      2: "This file holds no text. This file's name is longer than 255 bytes: rename the file.",
    })
  })

  it('reads places that come as a list the same', () => {
    expect(addOutcome(422, { message: 'x', problems: [{ name: [TAKEN] }] }).places).toEqual({ 0: FILE_REFUSALS.held })
  })

  it('says a sentence it does not know as it is', () => {
    expect(addOutcome(422, { message: 'x', problems: { 0: { name: ['name must be one line that is not blank'] } } }).places).toEqual({
      0: 'name must be one line that is not blank',
    })
  })

  it("says a problem of no place in the alert, and a 422 with none in the server's sentence", () => {
    expect(addOutcome(422, { message: 'x', problems: { documents: ['documents must be a list of at least one document'] } })).toEqual({
      places: {},
      alert: 'documents must be a list of at least one document',
    })
    expect(addOutcome(422, { message: 'The knowledge has problems.' }).alert).toBe('The knowledge has problems.')
    expect(addOutcome(422, html).alert).toBe('The documents could not be added.')
  })

  it('says the sentences of the 404, the 413, the 403 and a session ended', () => {
    expect(addOutcome(404, { message: 'Not found.' }).alert).toBe('This knowledge base has been deleted since you opened it: nothing is added.')
    expect(addOutcome(413, html).alert).toBe('The files are too large together for one request: nothing is added. Choose fewer at a time.')
    expect(addOutcome(403, { message: 'No.' }).alert).toBe('You may not write the library of knowledge.')
    expect(addOutcome(401, null).alert).toBe('Your session has ended: reload the page to save.')
    expect(addOutcome(419, null).alert).toBe('Your session has ended: reload the page to save.')
  })

  it("says a 409 in the server's sentence, and anything else the page's own", () => {
    expect(addOutcome(409, { message: "The library's tables are not there yet: run the migrations." }).alert).toBe("The library's tables are not there yet: run the migrations.")
    expect(addOutcome(500, { message: 'SQLSTATE[HY000]: secret.' }).alert).toBe('The documents could not be added.')
    expect(addOutcome(0, null).alert).toBe('The documents could not be added.')
  })

  it('takes a body that is HTML, a string, null or nothing at every status without throwing', () => {
    for (const body of [html, 'Bad gateway', null, undefined, 42, []]) {
      for (const status of [0, 200, 201, 401, 403, 404, 409, 413, 419, 422, 500, 502]) {
        expect(() => addOutcome(status, body), `${status}`).not.toThrow()
      }
      expect(addOutcome(413, body).alert).toBe('The files are too large together for one request: nothing is added. Choose fewer at a time.')
      expect(addOutcome(502, body).alert).toBe('The documents could not be added.')
      expect(addOutcome(409, body).alert).toBe('The documents could not be added.')
      expect(addOutcome(422, body).alert).toBe('The documents could not be added.')
    }
  })
})

describe('moved', () => {
  it('moves an id one place, up and down', () => {
    expect(moved([1, 2, 3], 2, -1)).toEqual([2, 1, 3])
    expect(moved([1, 2, 3], 2, 1)).toEqual([1, 3, 2])
    expect(moved([1, 2, 3], 3, -1)).toEqual([1, 3, 2])
  })

  it('is null at either end and for an id the list lacks', () => {
    expect(moved([1, 2, 3], 1, -1)).toBeNull()
    expect(moved([1, 2, 3], 3, 1)).toBeNull()
    expect(moved([1], 1, 1)).toBeNull()
    expect(moved([1, 2], 9, 1)).toBeNull()
  })

  it('leaves the list it was given as it was', () => {
    const ids = [1, 2, 3]
    moved(ids, 2, 1)
    expect(ids).toEqual([1, 2, 3])
  })
})

describe('orderBody', () => {
  it('names every id in the order, and the stamp the page read', () => {
    expect(orderBody([3, 1, 2], 1700000000)).toEqual({ order: [3, 1, 2], stamp: 1700000000 })
    expect(orderBody([1], null)).toEqual({ order: [1], stamp: null })
  })
})

describe('orderOutcome', () => {
  const html = '<html><body>Bad gateway</body></html>'
  const base = { name: 'harbour-office', contents: [] }
  const STALE = 'The documents of this base have changed since you opened it. They are read again as they are now: nothing was moved.'

  it('says a 200 moved and reads the base again, whatever base it answers', () => {
    expect(orderOutcome(200, { base })).toEqual({ moved: true, reread: true, alert: null })
  })

  it('says a 200 with no body moved too', () => {
    expect(orderOutcome(200, null)).toEqual({ moved: true, reread: true, alert: null })
  })

  it("says a stale order in the plan's sentence and reads again", () => {
    expect(orderOutcome(409, { message: STALE_BASE })).toEqual({ moved: false, reread: true, alert: STALE })
  })

  it('reads again for a base that is gone, and says nothing of its own: the page says it has none', () => {
    expect(orderOutcome(404, { message: 'Not found.' })).toEqual({ moved: false, reread: true, alert: null })
  })

  it("says another 409 and a 422 in the server's sentence, without reading again", () => {
    expect(orderOutcome(409, { message: NO_TABLES })).toEqual({ moved: false, reread: false, alert: NO_TABLES })
    expect(orderOutcome(422, { message: 'The knowledge has problems.' })).toMatchObject({ reread: false, alert: 'The knowledge has problems.' })
  })

  it('says a 422 in the first sentence of its problems when it has any, else its message', () => {
    expect(orderOutcome(422, { message: 'The knowledge has problems.', problems: { order: ['order must list each document of the knowledge base once'] } })).toEqual({
      moved: false,
      reread: false,
      alert: 'order must list each document of the knowledge base once',
    })
    expect(orderOutcome(422, { message: 'The knowledge has problems.', problems: { stamp: ['stamp must be the stamp the page read'], order: ['x'] } }).alert).toBe(
      'stamp must be the stamp the page read',
    )
    expect(orderOutcome(422, { message: 'The knowledge has problems.', problems: { order: [] } }).alert).toBe('The knowledge has problems.')
    expect(orderOutcome(422, { message: 'The knowledge has problems.', problems: [] }).alert).toBe('The knowledge has problems.')
    expect(orderOutcome(422, { problems: { order: [3] } }).alert).toBe('The order could not be saved.')
  })

  it('says a 403 and a session ended, and any other failure as it is said of a move', () => {
    expect(orderOutcome(403, null).alert).toBe('You may not write the library of knowledge.')
    expect(orderOutcome(401, null).alert).toBe('Your session has ended: reload the page to save.')
    expect(orderOutcome(500, { message: 'SQLSTATE secret' })).toEqual({ moved: false, reread: false, alert: 'The order could not be saved.' })
    expect(orderOutcome(0, null).alert).toBe('The order could not be saved.')
  })

  it('takes a body that is HTML, a string, null or nothing without throwing', () => {
    for (const body of [html, 'x', null, undefined, 7]) {
      for (const status of [0, 200, 401, 403, 404, 409, 413, 419, 422, 500, 502]) {
        expect(() => orderOutcome(status, body), `${status}`).not.toThrow()
      }
      expect(orderOutcome(413, body).alert).toBe('The order could not be saved.')
      expect(orderOutcome(409, body)).toEqual({ moved: false, reread: false, alert: 'The order could not be saved.' })
    }
  })
})

describe('useSay', () => {
  beforeEach(() => vi.useFakeTimers())
  afterEach(() => vi.useRealTimers())

  const seen = (status: Ref<string | null>) => {
    const values: (string | null)[] = []
    watch(status, (value) => values.push(value), { flush: 'sync' })

    return values
  }

  /** The function as a page holds it: made inside the scope of a component, which a page being left stops. */
  const made = (status: Ref<string | null>) => {
    const scope = effectScope()
    const say = scope.run(() => useSay(status))!

    return { say, leave: () => scope.stop() }
  }

  it('sets a sentence the status does not hold at once', () => {
    const status = ref<string | null>(null)
    const values = seen(status)
    const { say } = made(status)

    say('1 document is added.')
    say('2 documents are added.')
    expect(values).toEqual(['1 document is added.', '2 documents are added.'])
  })

  it('empties a status that holds the sentence already and sets it after 100 ms, so that it is said again', () => {
    const status = ref<string | null>('1 document is added.')
    const values = seen(status)
    const { say } = made(status)

    say('1 document is added.')
    expect(values).toEqual([null])
    vi.advanceTimersByTime(99)
    expect(status.value).toBeNull()
    vi.advanceTimersByTime(1)
    expect(values).toEqual([null, '1 document is added.'])
  })

  it('lets the latest sentence win: a call within the 100 ms cancels the pending one, and the line is not left empty', () => {
    const status = ref<string | null>('same')
    const { say } = made(status)

    say('same')
    expect(status.value).toBeNull()
    vi.advanceTimersByTime(50)
    say('other')
    expect(status.value).toBe('other')
    vi.advanceTimersByTime(500)
    expect(status.value).toBe('other')

  })

  it('keeps a sentence whose second saying is pending when it is said again, and restarts its timer: the silence is never shorter than 100 ms', () => {
    const status = ref<string | null>('same')
    const values = seen(status)
    const { say } = made(status)

    say('same')
    expect(values).toEqual([null])
    vi.advanceTimersByTime(30)
    say('same')
    expect(values).toEqual([null])
    vi.advanceTimersByTime(99)
    expect(status.value).toBeNull()
    vi.advanceTimersByTime(1)
    expect(values).toEqual([null, 'same'])
    vi.advanceTimersByTime(500)
    expect(values).toEqual([null, 'same'])
  })

  it('empties the line for null, cancelling what is pending', () => {
    const status = ref<string | null>('same')
    const { say } = made(status)

    say('same')
    say(null)
    vi.advanceTimersByTime(500)
    expect(status.value).toBeNull()
  })

  it('sets nothing once the page is left: the pending sentence is cancelled and a later call does nothing', () => {
    const status = ref<string | null>('same')
    const { say, leave } = made(status)

    say('same')
    leave()
    vi.advanceTimersByTime(500)
    expect(status.value).toBeNull()
    say('later')
    vi.advanceTimersByTime(500)
    expect(status.value).toBeNull()
  })
})

describe('what is said of the documents added and moved', () => {
  it('counts what was added', () => {
    expect(addedSentence(1)).toBe('1 document is added.')
    expect(addedSentence(2)).toBe('2 documents are added.')
    expect(addedSentence(12)).toBe('12 documents are added.')
  })

  it("says the moved document's new place", () => {
    expect(movedSentence('Services.md', 1, 3)).toBe('Services.md is now 1 of 3.')
  })
})

const HALF = String.fromCharCode(0xd800)
const LOW = String.fromCharCode(0xdc00)

describe('brokenText', () => {
  it.each([
    [`Hours${HALF}`, true],
    [`${LOW}Hours`, true],
    [`${LOW}${HALF}`, true],
    ['😀 a whole pair', false],
    ['plain', false],
    ['', false],
  ])('says whether %j holds half of a character: %s', (text, broken) => {
    // Fails without: the surrogate regex of brokenText() in write.ts.
    expect(brokenText(text)).toBe(broken)
  })
})

describe('brokenFields', () => {
  it("says the server's own sentence under each field that holds half of a character, and nothing under the others", () => {
    // Fails without: the `${field} must be valid UTF-8` sentences of brokenFields() in write.ts.
    expect(brokenFields({ name: `a${HALF}.txt`, text: 'sound' })).toEqual({ name: ['name must be valid UTF-8'], description: [], text: [] })
    expect(brokenFields({ description: LOW })).toEqual({ name: [], description: ['description must be valid UTF-8'], text: [] })
    expect(brokenFields({ name: 'a.txt', text: `x${HALF}` })).toEqual({ name: [], description: [], text: ['text must be valid UTF-8'] })
    expect(brokenFields({ name: 'a', description: 'b', text: 'c' })).toEqual(NONE)
  })
})

describe('brokenFile', () => {
  it('names a file whose name or text holds half of a character as the server would, and passes a sound one', () => {
    // Fails without: brokenFile() in write.ts.
    expect(brokenFile({ name: `Notes${HALF}.md`, text: 'Sound.' })).toBe('name must be valid UTF-8')
    expect(brokenFile({ name: 'Notes.md', text: `Half ${HALF}` })).toBe(FILE_REFUSALS.encoding)
    expect(brokenFile({ name: `Notes${HALF}.md`, text: `Half ${HALF}` })).toBe(`name must be valid UTF-8 ${FILE_REFUSALS.encoding}`)
    expect(brokenFile({ name: 'Notes.md', text: null })).toBeNull()
    expect(brokenFile({ name: 'Notes.md', text: 'Sound.' })).toBeNull()
  })

  it('names only the file that holds it, among several', () => {
    // Fails without: brokenFile() in write.ts.
    const reasons = [{ name: 'One.md', text: 'a' }, { name: `Two${LOW}.md`, text: 'b' }, { name: 'Three.md', text: 'c' }].map(brokenFile)
    expect(reasons).toEqual([null, 'name must be valid UTF-8', null])
  })
})

describe('the failures of a write whose answer could not be read', () => {
  it("are the plan's sentences, exactly", () => {
    // Fails without: UNREAD in write.ts.
    expect(UNREAD).toEqual({
      document: 'The answer to the save could not be read: the document may be saved. Read the knowledge base again before you save again.',
      base: 'The answer to the save could not be read: the knowledge base may be saved. Read the knowledge base again before you save again.',
      add: 'The answer could not be read: the documents may be added. Read the knowledge base again before you add them again.',
      delete: 'The answer could not be read: it may be deleted.',
      order: 'The answer could not be read: the order may be saved. It is read again as it is now.',
    })
  })

  it('say that a save may be made, of a document and of a base, and nothing under the fields', () => {
    // Fails without: the UnreadAnswer branch of saveFailure() in write.ts.
    expect(saveFailure(new UnreadAnswer(200), 'document')).toEqual({ saved: false, fields: NONE, alert: UNREAD.document, stale: false })
    expect(saveFailure(new UnreadAnswer(201), 'new-document').alert).toBe(UNREAD.document)
    expect(saveFailure(new UnreadAnswer(201), 'base').alert).toBe(UNREAD.base)
    expect(saveFailure(new UnreadAnswer(200), 'description').alert).toBe(UNREAD.base)
  })

  it('leave a refusal and no answer as saveOutcome says them', () => {
    // Fails without: the ApiError branch (the 409 half) and the final `return saveOutcome(0, null, what)` (the failed-fetch half) in saveFailure() of write.ts.
    const refusal = new ApiError(409, null, { message: STALE_DOCUMENT })
    expect(saveFailure(refusal, 'document')).toEqual(saveOutcome(409, { message: STALE_DOCUMENT }, 'document'))
    expect(saveFailure(new TypeError('Failed to fetch'), 'base')).toEqual(saveOutcome(0, null, 'base'))
  })

  it('say that documents may be added, that it may be deleted with "Read it again", and that the order is read again', () => {
    // Fails without: the UnreadAnswer branches of addFailure(), deleteFailure() and orderFailure() in write.ts.
    expect(addFailure(new UnreadAnswer(201))).toMatchObject({ places: {}, alert: UNREAD.add })
    expect(deleteFailure(new UnreadAnswer(200))).toEqual({ deleted: false, alert: UNREAD.delete, stale: true })
    expect(orderFailure(new UnreadAnswer(200))).toMatchObject({ reread: true, alert: UNREAD.order })
    expect(addFailure(new TypeError('x'))).toEqual(addOutcome(0, null))
    expect(deleteFailure(new ApiError(404, null, null))).toEqual(deleteOutcome(404, null))
    expect(orderFailure(new TypeError('x'))).toEqual(orderOutcome(0, null))
  })
})

const BASE_GONE = 'This knowledge base has been deleted since you opened it, with its documents: your text is kept here; copy it.'

describe('goneOf', () => {
  it('reads what a 404 says is gone, and nothing of any other body', () => {
    // Fails without: goneOf() in write.ts.
    expect(goneOf({ message: 'Not found.', gone: 'base' })).toBe('base')
    expect(goneOf({ message: 'Not found.', gone: 'document' })).toBe('document')
    for (const body of [{ message: 'Not found.' }, { gone: 'other' }, null, '<html>', 42, []]) {
      expect(goneOf(body)).toBeNull()
    }
  })
})

describe('saveOutcome of a document whose base is gone', () => {
  it('says the base was deleted with its documents, and a document gone from a base that stands as before', () => {
    // Fails without: the `goneOf(body) === 'base'` branch of saveOutcome() in write.ts.
    expect(WRITE.baseGoneWithDocument).toBe(BASE_GONE)
    expect(saveOutcome(404, { message: 'Not found.', gone: 'base' }, 'document')).toEqual({ saved: false, fields: NONE, alert: BASE_GONE, stale: false })
    expect(saveOutcome(404, { message: 'Not found.', gone: 'document' }, 'document').alert).toBe(DOCUMENT_GONE)
    expect(saveOutcome(404, { message: 'Not found.', gone: 'base' }, 'new-document').alert).toBe(WRITE.deletedMeanwhile)
  })
})

describe('formPlace of a document that is gone', () => {
  it('says there is no such document, before whether the reader may write', () => {
    // Fails without: the `gone === 'document'` branch of formPlace() in write.ts.
    expect(formPlace({ reads: ['missing'], canEdit: false, refusal: null, gone: 'document' })).toEqual({ state: 'forbidden', sentence: DOCUMENT.noSuchDocument })
    expect(formPlace({ reads: ['missing'], canEdit: false, refusal: null, gone: 'base' }).state).toBe('missing')
    expect(formPlace({ reads: ['loading'], canEdit: false, refusal: null, gone: 'document' }).state).toBe('loading')
  })
})

describe('the answers of writes that carry written', () => {
  const written = { id: 7, name: 'faq', stamp: 100, latest: 101 }

  it('are done without a base: an upload and an order', () => {
    // Fails without: addOutcome() and orderOutcome() reading a 2xx without `base` as done.
    expect(addOutcome(201, { written, documents: [{ id: 1, name: 'a.txt', bytes: 1, stamp: 100 }] })).toEqual({ places: {}, alert: null })
    expect(orderOutcome(200, { written })).toEqual({ moved: true, reread: true, alert: null })
  })

  it("are a delete's done with a written alone", () => {
    // Fails without: `isObject(body.written)` in the answered line of deleteOutcome() in write.ts.
    expect(deleteOutcome(200, { written })).toEqual({ deleted: true, alert: null, stale: false })
  })

  it("are a delete's done with a written and a deleted", () => {
    // A pin: `deleted: true` made a delete done before this task, and `written` now does as well; tried by taking both `body.deleted === true ||` and `isObject(body.written) ||` out of the answered line.
    expect(deleteOutcome(200, { written, deleted: true })).toEqual({ deleted: true, alert: null, stale: false })
  })

  it('still take a 2xx of a server older than the page', () => {
    // Fails without: addOutcome() and orderOutcome() reading a 2xx whose base is no part of the answer.
    expect(addOutcome(201, { base: {} })).toEqual({ places: {}, alert: null })
    expect(orderOutcome(200, { base: {} }).moved).toBe(true)
  })

  it("still take an older server's delete, which answers the base", () => {
    // A pin: a delete's 200 carrying a base was done before this task; tried by taking `isObject(body.base)` out of the answered line.
    expect(deleteOutcome(200, { base: {} }).deleted).toBe(true)
  })
})

describe('the words of a rename', () => {
  it("are the plan's, exactly", () => {
    // Fails without: RENAME in write.ts.
    expect(RENAME.heading('Pricing & FAQ')).toBe('Rename Pricing & FAQ')
    expect(RENAME.lead).toBe('This name breaks the rule, so the base has no page. Give it one that keeps the rule. Versions that hold it keep their copies under the old name, and say it is no longer in the library.')
    expect(RENAME.nameHelp).toBe('Lower-case letters, digits and single hyphens, at most 64 characters, not digits only. The new name is fixed once it is given: versions made after it hold their copies under it.')
    expect([RENAME.rename, RENAME.nameLabel, RENAME.button, RENAME.busy]).toEqual(['Rename', 'Name', 'Rename the knowledge base', 'Renaming…'])
    expect(RENAME.broken).toBe('This name breaks the rule, so the base has no page.')
    expect(RENAME.renamed('Pricing & FAQ', 'pricing-faq')).toBe('Pricing & FAQ is renamed pricing-faq.')
    expect(RENAME.fixed).toBe('A name that keeps the rule is fixed once the base is made: versions hold their copies under it.')
  })
})

describe('renameBody', () => {
  it("sends the name and the base's own stamp", () => {
    // Fails without: renameBody() in write.ts.
    expect(renameBody('pricing-faq', 5)).toEqual({ name: 'pricing-faq', stamp: 5 })
    expect(renameBody('pricing-faq', null)).toEqual({ name: 'pricing-faq', stamp: null })
  })
})

describe('renameOutcome', () => {
  it('is renamed with the name the answer wrote', () => {
    // Fails without: renameOutcome() in write.ts.
    expect(renameOutcome(200, { written: { id: 7, name: 'pricing-faq', stamp: 1, latest: 2 } })).toEqual({ renamed: true, name: 'pricing-faq', problems: [], alert: null, reread: false })
    expect(renameOutcome(200, {}).name).toBeNull()
  })

  it('says a problem of the name under it, a name held in the alert, and offers to read again after a stale or fixed refusal or a 404', () => {
    // Fails without: the 422, 409 and 404 branches of renameOutcome() and the UnreadAnswer branch of renameFailure() in write.ts.
    expect(renameOutcome(422, { message: 'The knowledge has problems.', problems: { name: ['name must be …'] } })).toMatchObject({ renamed: false, problems: ['name must be …'], alert: null, reread: false })
    expect(renameOutcome(422, { message: 'The knowledge has problems.', problems: { stamp: ['stamp must be an integer'] } })).toMatchObject({ problems: [], alert: 'stamp must be an integer' })
    expect(renameOutcome(422, { message: 'The knowledge has problems.' })).toMatchObject({ problems: [], alert: 'The knowledge has problems.' })
    expect(renameOutcome(409, { message: BASE_TAKEN })).toMatchObject({ alert: BASE_TAKEN, reread: false })
    expect(renameOutcome(409, { message: STALE_BASE })).toMatchObject({ alert: STALE_BASE, reread: true })
    expect(renameOutcome(409, { message: RENAME.fixed })).toMatchObject({ alert: RENAME.fixed, reread: true })
    expect(renameOutcome(404, { message: 'Not found.', gone: 'base' })).toMatchObject({ alert: RENAME.gone, reread: true })
    expect(renameOutcome(403, null).alert).toBe(WRITE.notAllowed)
    expect(renameOutcome(500, { message: 'SQLSTATE secret' }).alert).toBe('It could not be renamed.')
    expect(renameFailure(new UnreadAnswer(200))).toEqual({ renamed: false, name: null, problems: [], alert: 'The answer could not be read: it may be renamed.', reread: true })
    expect(renameFailure(new ApiError(409, null, { message: RENAME.fixed }))).toMatchObject({ alert: RENAME.fixed, reread: true })
    expect(renameFailure(new Error('offline')).alert).toBe('It could not be renamed.')
  })

  it('says a base deleted since it was opened in its own words, whatever the server said, and offers to read again', () => {
    // Fails without: the RENAME.gone sentence of the 404 branch of renameOutcome() in write.ts.
    expect(RENAME.gone).toBe('This knowledge base has been deleted since you opened it: nothing is renamed.')
    expect(renameOutcome(404, { message: 'Not found.' })).toMatchObject({ alert: RENAME.gone, reread: true })
    expect(renameOutcome(404, null)).toMatchObject({ alert: RENAME.gone, reread: true })
  })

  it('says an ended session in the words of a rename', () => {
    // Fails without: the RENAME.sessionEnded sentence of the 401 and 419 branch of renameOutcome() in write.ts.
    expect(RENAME.sessionEnded).toBe('Your session has ended: reload the page to rename.')
    expect(renameOutcome(401, null).alert).toBe(RENAME.sessionEnded)
    expect(renameOutcome(419, null).alert).toBe(RENAME.sessionEnded)
  })
})

describe('deletePath and deleteBody of a base by its id', () => {
  it('address the row by its id and send the latest stamp alone', () => {
    // Fails without: the `byId` branches of deletePath() and deleteBody() in write.ts.
    const target = { kind: 'base', name: 'Pricing & FAQ', documents: 2, versions: 1, stamp: 9, baseId: 7, byId: true } as const
    expect(deletePath(target)).toBe('knowledge-rows/7')
    expect(deleteBody(target)).toEqual({ stamp: 9 })
    expect(deletePath({ ...target, byId: false })).toBe('knowledge/Pricing%20%26%20FAQ')
    expect(deletePath({ kind: 'document', name: 'a.txt', base: 'a b', id: 3, stamp: 1 })).toBe('knowledge/a%20b/documents/3')
  })
})
