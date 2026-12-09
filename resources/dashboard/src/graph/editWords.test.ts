import { describe, expect, it } from 'vitest'
import type { ClipSource } from './clipboard'
import {
  CONNECTING,
  EMPTY_PANEL,
  NOTHING_COPIED,
  REFUSED,
  RENAME_ONE,
  alreadyOver,
  alreadyWords,
  barName,
  choiceWords,
  connectOver,
  connectedWords,
  copiedWords,
  copyTip,
  deleteTip,
  deletedManyWords,
  deletedWords,
  disconnectedManyWords,
  disconnectedWords,
  doneWords,
  duplicateTip,
  duplicatedWords,
  keyWords,
  label,
  nothingCopiedKey,
  pasteName,
  pastedWords,
  refusedTarget,
  sourceWords,
  spareWords,
  tipWords,
  triggerWords,
} from './editWords'

describe('label', () => {
  it('names each kind of edit', () => {
    // Fails without: each line of `label`.
    expect(label.add('agent-2')).toBe('add node agent-2')
    expect(label.rename('decide', 'classify')).toBe('rename decide to classify')
    expect(label.connect('refused', 'declined')).toBe('connect refused to declined')
    expect(label.disconnect('refused')).toBe('disconnect refused')
    expect(label.settings('decide')).toBe('change the settings of decide')
    expect(label.tidy).toBe('tidy up')
  })

  it('names a delete and a move by the node, or by their number', () => {
    // Fails without: the branch for one node (or for several) in delete() and move().
    expect(label.delete(['check'])).toBe('delete node check')
    expect(label.delete(['a', 'b', 'c'])).toBe('delete 3 nodes')
    expect(label.move(['decide'])).toBe('move decide')
    expect(label.move(['a', 'b', 'c'])).toBe('move 3 nodes')
  })

  it('names a duplicate by the node or by their number, and a Disconnect all by the node', () => {
    // Fails without: label.duplicate and label.disconnectAll.
    expect(label.duplicate(['decide'])).toBe('duplicate decide')
    expect(label.duplicate(['a', 'b', 'c'])).toBe('duplicate 3 nodes')
    expect(label.disconnectAll(['decide'])).toBe('disconnect all of decide')
    expect(label.disconnectAll(['a', 'b', 'c'])).toBe('disconnect all of 3 nodes')
  })

  it('names a paste by the id it has, or by the number of nodes (6.11)', () => {
    // Fails without: label.paste.
    expect(label.paste(['lang-2'])).toBe('paste lang-2')
    expect(label.paste(['a', 'b'])).toBe('paste 2 nodes')
  })
})

describe('the words of Duplicate and Disconnect all', () => {
  it('says what was duplicated as what', () => {
    // Fails without: duplicatedWords().
    expect(duplicatedWords([['decide', 'decide-2']])).toBe('Duplicated decide as decide-2.')
    expect(duplicatedWords([['a', 'a-2'], ['b', 'b-2']])).toBe('Duplicated 2 nodes as a-2 and b-2.')
  })

  it('says several as their number and the new ids joined by commas and a final "and" (6.11)', () => {
    // Fails without: the several branch of duplicatedWords().
    expect(duplicatedWords([['check', 'check-2'], ['decide', 'decide-2'], ['route', 'route-2']])).toBe('Duplicated 3 nodes as check-2, decide-2 and route-2.')
  })

  it('names at most three new ids of a duplicate, then counts the rest', () => {
    // Fails without: the cap of the id list in duplicatedWords().
    expect(duplicatedWords([['a', 'a-2'], ['b', 'b-2'], ['c', 'c-2'], ['d', 'd-2']])).toBe('Duplicated 4 nodes as a-2, b-2, c-2 and 1 more.')
    expect(duplicatedWords([['a', 'a-2'], ['b', 'b-2'], ['c', 'c-2'], ['d', 'd-2'], ['e', 'e-2']])).toBe('Duplicated 5 nodes as a-2, b-2, c-2 and 2 more.')
    // A pin: three are named as they always were.
    expect(duplicatedWords([['a', 'a-2'], ['b', 'b-2'], ['c', 'c-2']])).toBe('Duplicated 3 nodes as a-2, b-2 and c-2.')
  })

  it('says a trigger left out after the copies, and alone when nothing was copied', () => {
    // Fails without: the triggerWords() join of duplicatedWords().
    expect(duplicatedWords([['a', 'a-2'], ['b', 'b-2']], ['start'])).toBe('Duplicated 2 nodes as a-2 and b-2. start was not duplicated: a graph has one trigger.')
    expect(duplicatedWords([['a', 'a-2']], ['start'])).toBe('Duplicated a as a-2. start was not duplicated: a graph has one trigger.')
    expect(duplicatedWords([], ['start'])).toBe('start was not duplicated: a graph has one trigger.')
  })

  it('says several disconnected, one connection, and none', () => {
    // Fails without: each branch of disconnectedManyWords().
    expect(disconnectedManyWords(3, 5)).toBe('Disconnected 3 nodes: 5 connections.')
    expect(disconnectedManyWords(3, 1)).toBe('Disconnected 3 nodes: 1 connection.')
    expect(disconnectedManyWords(3, 0)).toBe('The 3 nodes have no connections.')
  })

  it('says how many connections went, and that a node had none', () => {
    // Fails without: each branch of disconnectedWords().
    expect(disconnectedWords('decide', 3)).toBe('Disconnected decide: 3 connections.')
    expect(disconnectedWords('decide', 1)).toBe('Disconnected decide: 1 connection.')
    expect(disconnectedWords('decide', 0)).toBe('decide has no connections.')
  })

  it('says a trigger is not duplicated', () => {
    // Fails without: triggerWords().
    expect(triggerWords('start')).toBe('start was not duplicated: a graph has one trigger.')
  })

  it('tips Duplicate with the node, a request to choose one, or why a trigger is refused', () => {
    // Fails without: each branch of duplicateTip().
    expect(duplicateTip('decide', false)).toBe('Duplicate decide')
    expect(duplicateTip(null, false)).toBe('Choose a node first.')
    expect(duplicateTip('start', true)).toBe('start was not duplicated: a graph has one trigger.')
  })
})

describe('keyWords', () => {
  it('draws and says the keys', () => {
    // Fails without: the keys of either platform.
    expect(keyWords(false)).toMatchObject({ undo: 'Ctrl+Z', redo: 'Ctrl+Shift+Z', delete: 'Delete' })
    expect(keyWords(false).said).toEqual({ undo: 'Control+Z', redo: 'Control+Shift+Z Control+Y', delete: 'Delete', duplicate: 'Control+D', rename: 'F2', copy: 'Control+C', paste: 'Control+V' })
    expect(keyWords(true)).toMatchObject({ undo: '⌘Z', redo: '⇧⌘Z', delete: 'Delete' })
    // A Mac's delete key sends Backspace: the button names both keys to assistive technology.
    expect(keyWords(true).said).toEqual({ undo: 'Meta+Z', redo: 'Meta+Shift+Z', delete: 'Delete Backspace', duplicate: 'Meta+D', rename: 'F2', copy: 'Meta+C', paste: 'Meta+V' })
  })

  it('draws and says the keys of Copy and Paste', () => {
    // Fails without: the copy and paste keys of either platform.
    expect(keyWords(false).copy).toBe('Ctrl+C')
    expect(keyWords(false).paste).toBe('Ctrl+V')
    expect(keyWords(true).copy).toBe('⌘C')
    expect(keyWords(true).paste).toBe('⌘V')
    expect(keyWords(false).said.copy).toBe('Control+C')
    expect(keyWords(false).said.paste).toBe('Control+V')
    expect(keyWords(true).said.copy).toBe('Meta+C')
    expect(keyWords(true).said.paste).toBe('Meta+V')
  })

  it('draws and says the keys of Duplicate and Rename', () => {
    // Fails without: the duplicate and rename keys of either platform.
    expect(keyWords(true).duplicate).toBe('⌘D')
    expect(keyWords(false).duplicate).toBe('Ctrl+D')
    expect(keyWords(true).said.duplicate).toBe('Meta+D')
    expect(keyWords(false).said.duplicate).toBe('Control+D')
    expect(keyWords(true).rename).toBe('F2')
    expect(keyWords(false).rename).toBe('F2')
    expect(keyWords(true).said.rename).toBe('F2')
    expect(keyWords(false).said.rename).toBe('F2')
  })
})

describe('tipWords', () => {
  it('says what Undo and Redo do, and how far Undo reaches', () => {
    // Fails without: the sentences of the edit reader.
    expect(tipWords('undo', 'delete node check', 5, 'edit', false)).toEqual({ what: 'Undo: delete node check', reach: '5 edits can be undone, back to the last save.' })
    expect(tipWords('undo', 'delete node check', 1, 'edit', false)).toEqual({ what: 'Undo: delete node check', reach: '1 edit can be undone, back to the last save.' })
    expect(tipWords('redo', 'delete node check', 2, 'edit', false)).toEqual({ what: 'Redo: delete node check', reach: '2 edits can be redone.' })
    expect(tipWords('redo', 'delete node check', 1, 'edit', false).reach).toBe('1 edit can be redone.')
    // Fails without: `way === 'redo'` ahead of the `dropped` branch (Redo would say older ones are not kept).
    expect(tipWords('redo', 'delete node check', 2, 'edit', true).reach).toBe('2 edits can be redone.')
  })

  it('counts a move for one who may only arrange', () => {
    // Fails without: the sentences of the arrange reader.
    expect(tipWords('undo', 'move decide', 3, 'arrange', false).reach).toBe('3 moves can be undone.')
    expect(tipWords('undo', 'move decide', 1, 'arrange', false).reach).toBe('1 move can be undone.')
    expect(tipWords('redo', 'move decide', 1, 'arrange', false).reach).toBe('1 move can be redone.')
    expect(tipWords('redo', 'move decide', 4, 'arrange', false).reach).toBe('4 moves can be redone.')
  })

  it('says older ones are not kept once the bound has dropped one', () => {
    // Fails without: the `dropped` branch.
    expect(tipWords('undo', 'add node a', 100, 'edit', true).reach).toBe('100 edits can be undone; older ones are not kept.')
    expect(tipWords('undo', 'move a', 100, 'arrange', true).reach).toBe('100 moves can be undone; older ones are not kept.')
  })

  it('says there is nothing to do with no label', () => {
    // Fails without: the null label branch.
    expect(tipWords('undo', null, 0, 'edit', false)).toEqual({ what: 'Nothing to undo.', reach: null })
    expect(tipWords('redo', null, 0, 'edit', true)).toEqual({ what: 'Nothing to redo.', reach: null })
  })
})

describe('doneWords', () => {
  it('says what was undone and redone', () => {
    // Fails without: either sentence.
    expect(doneWords('undo', 'delete node check')).toBe('Undone: delete node check.')
    expect(doneWords('redo', 'delete node check')).toBe('Redone: delete node check.')
  })
})

describe('choiceWords', () => {
  it('says who is chosen', () => {
    // Fails without: each branch.
    expect(choiceWords(['decide'])).toBe('decide chosen')
    expect(choiceWords(['a', 'b', 'c'])).toBe('3 nodes chosen')
    expect(choiceWords([])).toBe('Nothing chosen.')
  })
})

describe('deletedWords', () => {
  it('says only the node and the choice when nothing went with it', () => {
    // Fails without: the plain branch.
    expect(deletedWords('check', 0, [], 'Ctrl+Z')).toBe('Deleted check. Nothing chosen.')
  })

  it('says one connection, and the key that brings it back', () => {
    // Fails without: the singular "its connection".
    expect(deletedWords('state', 1, [], 'Ctrl+Z')).toBe('Deleted state and its connection. Ctrl+Z brings it back.')
  })

  it('says several connections and one reader', () => {
    // Fails without: the plural, and the readers' sentence.
    expect(deletedWords('state', 2, ['ask'], 'Ctrl+Z')).toBe('Deleted state and its 2 connections. The node ask reads it. Ctrl+Z brings it back.')
  })

  it('says nine readers as three and the rest', () => {
    const readers = ['ask', 'blank', 'route', 'd', 'e', 'f', 'g', 'h', 'i']

    // Fails without: the readers by `readersWords()`.
    expect(deletedWords('state', 2, readers, 'Ctrl+Z')).toBe('Deleted state and its 2 connections. 9 nodes read it: ask, blank, route and 6 more. Ctrl+Z brings it back.')
  })

  it('says readers alone, and names the key of a Mac', () => {
    // Fails without: the join of the parts, and the key given.
    expect(deletedWords('state', 0, ['ask'], '⌘Z')).toBe('Deleted state. The node ask reads it. ⌘Z brings it back.')
  })
})

describe('deletedManyWords', () => {
  it('says the nodes and their connections, and the key that brings them back (6.11)', () => {
    // Fails without: the plural sentence of deletedManyWords().
    expect(deletedManyWords(3, 5, [], 'Ctrl+Z')).toBe('Deleted 3 nodes and their 5 connections. Ctrl+Z brings them back.')
    expect(deletedManyWords(3, 1, [], '⌘Z')).toBe('Deleted 3 nodes and their connection. ⌘Z brings them back.')
  })

  it('says only that nothing is chosen when nothing went with them', () => {
    // Fails without: the plain branch of deletedManyWords().
    expect(deletedManyWords(3, 0, [], 'Ctrl+Z')).toBe('Deleted 3 nodes. Nothing chosen.')
  })

  it('names who reads them outside the group, as for one node but in the plural', () => {
    // Fails without: the readers' sentences of deletedManyWords().
    expect(deletedManyWords(3, 5, ['route'], 'Ctrl+Z')).toBe('Deleted 3 nodes and their 5 connections. The node route reads them. Ctrl+Z brings them back.')
    expect(deletedManyWords(3, 5, ['a', 'b'], 'Ctrl+Z')).toBe('Deleted 3 nodes and their 5 connections. The nodes a and b read them. Ctrl+Z brings them back.')
    expect(deletedManyWords(3, 5, ['a', 'b', 'c'], 'Ctrl+Z')).toBe('Deleted 3 nodes and their 5 connections. The nodes a, b and c read them. Ctrl+Z brings them back.')
    expect(deletedManyWords(3, 5, ['a', 'b', 'c', 'd', 'e'], 'Ctrl+Z')).toBe('Deleted 3 nodes and their 5 connections. 5 nodes read them: a, b, c and 2 more. Ctrl+Z brings them back.')
    expect(deletedManyWords(3, 0, ['a'], 'Ctrl+Z')).toBe('Deleted 3 nodes. The node a reads them. Ctrl+Z brings them back.')
  })
})

describe('the words of several chosen', () => {
  it('says to rename one node at a time (6.11)', () => {
    // Fails without: the constant's text.
    expect(RENAME_ONE).toBe('Rename one node at a time.')
  })

  it('names Delete and Duplicate on the bar by the word, or with the number', () => {
    // Fails without: each branch of barName().
    expect(barName('Delete', 1)).toBe('Delete')
    expect(barName('Duplicate', 1)).toBe('Duplicate')
    expect(barName('Delete', 3)).toBe('Delete 3 nodes')
    expect(barName('Duplicate', 12)).toBe('Duplicate 12 nodes')
  })

  it('names Copy on the bar the same way', () => {
    // A pin: barName() takes any word, so this holds once the type admits 'Copy'; the type is checked by vue-tsc.
    expect(barName('Copy', 1)).toBe('Copy')
    expect(barName('Copy', 3)).toBe('Copy 3 nodes')
  })

  it('says the hint of the drag, the number a word from two to ten and digits above (E4)', () => {
    // Fails without: the spelled numbers of spareWords().
    expect(spareWords(3)).toBe('Drag any of the three to move them together.')
    expect(spareWords(2)).toBe('Drag any of the two to move them together.')
    expect(spareWords(10)).toBe('Drag any of the ten to move them together.')
    // Fails without: the digits branch of spareWords().
    expect(spareWords(11)).toBe('Drag any of the 11 to move them together.')
    expect(spareWords(12)).toBe('Drag any of the 12 to move them together.')
  })
})

describe('deleteTip', () => {
  it('names the node to delete, or asks for a choice', () => {
    // Fails without: either branch.
    expect(deleteTip('decide')).toBe('Delete decide')
    expect(deleteTip(null)).toBe('Choose a node first.')
  })
})

const here = { slug: 'support', version: 7 }
const sameVersion: ClipSource = { flow: { slug: 'support', name: 'Support' }, version: { id: 7, number: 3 } }
const otherVersion: ClipSource = { flow: { slug: 'support', name: 'Support' }, version: { id: 5, number: 1 } }
const otherFlow: ClipSource = { flow: { slug: 'sketch', name: 'Sketch' }, version: { id: 9, number: 1 } }

describe('the words of Copy', () => {
  it('says what Copy takes, or that a node is to be chosen', () => {
    // Fails without: both branches of copyTip().
    expect(copyTip(null)).toBe('Choose a node first.')
    expect(copyTip('decide')).toBe('Copy decide')
  })

  it('says where a clip comes from: nothing for the same version, its number for another, the flow with it for another flow', () => {
    // Fails without: each branch of sourceWords().
    expect(sourceWords(sameVersion, here)).toBeNull()
    expect(sourceWords(otherVersion, here)).toBe('version 1')
    expect(sourceWords(otherFlow, here)).toBe('Sketch, version 1')
  })

  it('says a copy: the node, or their number and the version they come from (6.11)', () => {
    // Fails without: each branch of copiedWords().
    expect(copiedWords(['decide'], sameVersion)).toBe('decide copied.')
    expect(copiedWords(['a', 'b'], otherVersion)).toBe('2 nodes copied from version 1.')
    expect(copiedWords(['a', 'b', 'c'], sameVersion)).toBe('3 nodes copied from version 3.')
  })
})

describe('the words of Paste', () => {
  const made = (pairs: [string, string][], triggers: string[] = [], stale: { node: string; reads: string; now: string }[] = []) => ({ pairs, triggers, stale })

  it('names the item and the tooltip: the ids, up to three, then their number; and where the nodes come from', () => {
    // Fails without: each branch of pasteName().
    expect(pasteName(['lang'], null)).toBe('Paste lang')
    expect(pasteName(['lang', 'other_language'], null)).toBe('Paste 2 nodes lang and other_language')
    expect(pasteName(['a', 'b', 'c'], null)).toBe('Paste 3 nodes a, b and c')
    expect(pasteName(['a', 'b', 'c', 'd', 'e'], null)).toBe('Paste 5 nodes a, b, c and 2 more')
    expect(pasteName(['a', 'b', 'c', 'd'], null)).toBe('Paste 4 nodes a, b, c and 1 more')
    expect(pasteName(['lang', 'other_language'], 'version 1')).toBe('Paste 2 nodes lang and other_language, from version 1')
    expect(pasteName(['lang'], 'Sketch, version 1')).toBe('Paste lang, from Sketch, version 1')
  })

  it('says one node pasted, with where it comes from and the id it was given (6.11)', () => {
    // Fails without: the one-node head of pastedWords().
    expect(pastedWords(made([['lang', 'lang']]), null)).toBe('Pasted lang.')
    expect(pastedWords(made([['lang', 'lang-2']]), null)).toBe('Pasted lang as lang-2.')
    expect(pastedWords(made([['lang', 'lang']]), 'version 1')).toBe('Pasted lang from version 1.')
    expect(pastedWords(made([['lang', 'lang-2']]), 'version 1')).toBe('Pasted lang from version 1 as lang-2.')
  })

  it('says several nodes pasted: all renamed, some renamed, none renamed', () => {
    const all: [string, string][] = [['lang', 'lang-2'], ['other_language', 'other_language-2']]

    // Fails without: the list of new ids when every node was renamed.
    expect(pastedWords(made(all), null)).toBe('Pasted 2 nodes as lang-2 and other_language-2.')
    expect(pastedWords(made(all), 'version 1')).toBe('Pasted 2 nodes from version 1 as lang-2 and other_language-2.')
    // Fails without: the pairs of the renamed alone when only some were.
    expect(pastedWords(made([['lang', 'lang-2'], ['y', 'y'], ['z', 'z']]), null)).toBe('Pasted 3 nodes, lang as lang-2.')
    expect(pastedWords(made([['lang', 'lang-2'], ['x', 'x-2'], ['z', 'z']]), 'version 1')).toBe('Pasted 3 nodes from version 1, lang as lang-2 and x as x-2.')
    // Fails without: the head with no ids when none was renamed.
    expect(pastedWords(made([['a', 'a'], ['b', 'b']]), null)).toBe('Pasted 2 nodes.')
    expect(pastedWords(made([['a', 'a'], ['b', 'b']]), 'Sketch, version 1')).toBe('Pasted 2 nodes from Sketch, version 1.')
  })

  it('names at most three new ids of a paste, in either form, then counts the rest', () => {
    const renamed = (count: number): [string, string][] => Array.from({ length: count }, (_, at) => [`n${at}`, `n${at}-2`])
    const some = (count: number): [string, string][] => [...renamed(count), ['z', 'z']]

    // Fails without: the cap of the new ids when every node was renamed.
    expect(pastedWords(made(renamed(4)), null)).toBe('Pasted 4 nodes as n0-2, n1-2, n2-2 and 1 more.')
    expect(pastedWords(made(renamed(5)), 'version 1')).toBe('Pasted 5 nodes from version 1 as n0-2, n1-2, n2-2 and 2 more.')
    // Fails without: the cap of the pairs when only some were renamed.
    expect(pastedWords(made(some(4)), null)).toBe('Pasted 5 nodes, n0 as n0-2, n1 as n1-2, n2 as n2-2 and 1 more.')
    expect(pastedWords(made(some(5)), 'version 1')).toBe('Pasted 6 nodes from version 1, n0 as n0-2, n1 as n1-2, n2 as n2-2 and 2 more.')
    // A pin: three are named as they always were, in each form.
    expect(pastedWords(made(renamed(3)), null)).toBe('Pasted 3 nodes as n0-2, n1-2 and n2-2.')
    expect(pastedWords(made(some(3)), null)).toBe('Pasted 4 nodes, n0 as n0-2, n1 as n1-2 and n2 as n2-2.')
  })

  it('says each stale reading, up to three, then how many more still name the copied ids', () => {
    const stale = (count: number) => Array.from({ length: count }, (_, at) => ({ node: `n${at}-2`, reads: `n${at}`, now: `n${at}-2` }))
    const pairs: [string, string][] = [['lang', 'lang-2']]

    // Fails without: the sentence of a stale reading.
    expect(pastedWords(made([['lang', 'lang-2'], ['other_language', 'other_language-2']], [], [{ node: 'other_language-2', reads: 'lang', now: 'lang-2' }]), 'version 1')).toBe(
      'Pasted 2 nodes from version 1 as lang-2 and other_language-2. other_language-2 still reads lang, not lang-2.',
    )
    // Fails without: the cut at three readings.
    expect(pastedWords(made(pairs, [], stale(3)), null)).toBe('Pasted lang as lang-2. n0-2 still reads n0, not n0-2. n1-2 still reads n1, not n1-2. n2-2 still reads n2, not n2-2.')
    expect(pastedWords(made(pairs, [], stale(4)), null)).toBe(
      'Pasted lang as lang-2. n0-2 still reads n0, not n0-2. n1-2 still reads n1, not n1-2. n2-2 still reads n2, not n2-2. 1 more reading still names a copied id.',
    )
    expect(pastedWords(made(pairs, [], stale(5)), null)).toMatch(/ 2 more readings still name the copied ids\.$/)
  })

  it('says each trigger left out, after the rest, and alone when nothing was pasted (6.11)', () => {
    // Fails without: the trigger sentences of pastedWords().
    expect(pastedWords(made([['a', 'a']], ['start']), null)).toBe('Pasted a. start was not pasted: a graph has one trigger.')
    expect(pastedWords(made([], ['start']), 'version 1')).toBe('start was not pasted: a graph has one trigger.')
    expect(pastedWords(made([], ['start', 'begin']), null)).toBe('start was not pasted: a graph has one trigger. begin was not pasted: a graph has one trigger.')
  })

  it('says that nothing is copied yet, and with which key to copy, for a Mac and not (6.11)', () => {
    // Fails without: NOTHING_COPIED and the key in nothingCopiedKey().
    expect(NOTHING_COPIED).toBe('Nothing is copied yet.')
    expect(nothingCopiedKey(keyWords(false))).toBe('Nothing is copied yet: copy nodes with Ctrl+C or Copy first.')
    expect(nothingCopiedKey(keyWords(true))).toBe('Nothing is copied yet: copy nodes with ⌘C or Copy first.')
  })
})

describe('the words of connecting by dragging', () => {
  it('holds the sentences of the drag as designed', () => {
    // Fails without: each text of CONNECTING.
    expect(CONNECTING).toEqual({
      hint: 'Drop on an input port to connect. Escape stops.',
      none: 'Nothing was connected.',
      choosing: 'Choosing here connects a port without dragging.',
    })
  })

  it('says what the line says over a card that takes the connection', () => {
    // Fails without: connectOver().
    expect(connectOver('else', 'declined')).toBe('Connect else to declined')
  })

  it('says why a trigger and the port\'s own card take nothing', () => {
    // Fails without: each branch of refusedTarget().
    expect(refusedTarget('trigger', 'start')).toBe('start is a trigger and takes no input. Letting go here connects nothing.')
    expect(refusedTarget('own', 'route')).toBe("route is this port's own node. Letting go here connects nothing.")
  })

  it('says a port now leads to a card, and where it led elsewhere not to that one', () => {
    // Fails without: the plain sentence of connectedWords().
    expect(connectedWords('else', 'declined', '')).toBe('else now leads to declined.')
    // Fails without: the ", not ..." tail of connectedWords().
    expect(connectedWords('else', 'declined', 'answered')).toBe('else now leads to declined, not answered.')
  })

  it('says a port already leads to the card it was let go on', () => {
    // Fails without: alreadyWords().
    expect(alreadyWords('else', 'answered')).toBe('else already leads to answered.')
  })

  it('says at the line\'s end that a port already leads to the card it is held over', () => {
    // Fails without: alreadyOver().
    expect(alreadyOver('else', 'answered')).toBe('else already leads to answered')
  })
})

describe('REFUSED and EMPTY_PANEL', () => {
  it('holds the sentences as designed', () => {
    // Fails without: each constant's text.
    expect(REFUSED).toEqual({
      view: 'You may not edit this version.',
      unreadable: 'This version cannot be edited here: this application cannot run it.',
      reading: 'The node types are still being read: try again in a moment.',
      unread: 'The node types could not be read, so nothing can be edited here.',
    })
    expect(EMPTY_PANEL).toEqual({
      heading: 'Nothing chosen',
      choose: 'Choose a node to see its id, its ports and its settings.',
      add: 'To add a node, drag it in from Add a node, or right-click the canvas where it should go.',
      edit: 'Undo and Redo reach every edit since the last save: adding, deleting, renaming, connecting, settings and moves. Saving starts the list again.',
      arrange: 'Undo and Redo reach the moves and tidying since this version was opened.',
    })
  })
})
