import { describe, expect, it } from 'vitest'
import { keyWords } from './editWords'
import { canvasMenu, firstActive, menuName, menuPlace, menuStep, nodeMenu, type MenuItem } from './menus'

const rows = (items: readonly MenuItem<string>[]) => items.map((item) => [item.words, item.key, item.reason, item.danger, item.group])
const plain = keyWords(false)
const mac = keyWords(true)

describe('nodeMenu', () => {
  it('offers the editor every item, grouped, with its keys', () => {
    // Fails without: the edit branch of nodeMenu().
    // Fails without: the editor's Copy, first in the group of Duplicate (6.5).
    // Fails without: the editor's Paste, after Copy (6.5).
    expect(rows(nodeMenu({ ids: ['decide'], triggers: 0, connections: 3 }, 'edit', true, plain))).toEqual([
      ['Open settings', null, null, false, 0],
      ['Rename', 'F2', null, false, 0],
      ['Copy', 'Ctrl+C', null, false, 1],
      ['Paste', 'Ctrl+V', null, false, 1],
      ['Duplicate', 'Ctrl+D', null, false, 1],
      ['Disconnect all', null, null, false, 2],
      ['Delete', 'Delete', null, true, 2],
    ])
  })

  it('says the actions in order and the keys said', () => {
    // Fails without: the `action` or `said` of an item.
    const items = nodeMenu({ ids: ['decide'], triggers: 0, connections: 3 }, 'edit', true, plain)

    expect(items.map((item) => item.action)).toEqual(['open', 'rename', 'copy', 'paste', 'duplicate', 'disconnect', 'delete'])
    expect(items.map((item) => item.said)).toEqual([null, 'F2', 'Control+C', 'Control+V', 'Control+D', null, 'Delete'])
  })

  it('draws the Mac its own keys', () => {
    // Fails without: the keys' `copy`, `paste`, `duplicate`, `delete` and `said` being used.
    const items = nodeMenu({ ids: ['decide'], triggers: 0, connections: 3 }, 'edit', true, mac)

    expect(items.map((item) => item.key)).toEqual([null, 'F2', '⌘C', '⌘V', '⌘D', null, 'Delete'])
    expect(items.map((item) => item.said)).toEqual([null, 'F2', 'Meta+C', 'Meta+V', 'Meta+D', null, 'Delete Backspace'])
  })

  it('makes Paste inert with nothing copied, saying why, and keeps its place and its key', () => {
    // Fails without: the `copied` reason of Paste in nodeMenu().
    const items = nodeMenu({ ids: ['decide'], triggers: 0, connections: 3 }, 'edit', false, plain)

    expect(rows(items)[3]).toEqual(['Paste', 'Ctrl+V', 'Nothing is copied yet.', false, 1])
    expect(items.map((item) => item.reason)).toEqual([null, null, null, 'Nothing is copied yet.', null, null, null])
  })

  it('makes Disconnect all inert for a node without connections, saying why', () => {
    // Fails without: the `connections === 0` reason.
    const items = nodeMenu({ ids: ['decide'], triggers: 0, connections: 0 }, 'edit', true, plain)

    expect(items[5]?.reason).toBe('decide has no connections.')
    expect(items[6]?.reason).toBeNull()
  })

  it('makes Duplicate inert for a trigger, saying why, and leaves its Copy and Paste able', () => {
    // Fails without: the `trigger` reason.
    const items = nodeMenu({ ids: ['start'], triggers: 1, connections: 1 }, 'edit', true, plain)

    expect(items[4]?.reason).toBe('start was not duplicated: a graph has one trigger.')
    expect(items[5]?.reason).toBeNull()
    // A pin: Copy has no reason, so a trigger is copied (a paste leaves it out); Paste beside a trigger pastes.
    expect(items[2]?.reason).toBeNull()
    expect(items[3]?.reason).toBeNull()
  })

  it('offers one who may only arrange or view Open settings, then Copy with its key in a group of its own, and no Paste', () => {
    // Fails without: the other readers' Copy after Open settings.
    // Fails without: the `reader !== 'edit'` answer before Paste (Paste would be offered to one who may not edit).
    for (const reader of ['arrange', 'view'] as const) {
      for (const copied of [true, false]) {
        const items = nodeMenu({ ids: ['decide'], triggers: 0, connections: 3 }, reader, copied, plain)

        expect(rows(items)).toEqual([
          ['Open settings', null, null, false, 0],
          ['Copy', 'Ctrl+C', null, false, 1],
        ])
        expect(items.map((item) => item.action)).toEqual(['open', 'copy'])
        expect(items.map((item) => item.said)).toEqual([null, 'Control+C'])
      }
    }
  })

  it('names each item without its key', () => {
    // Pin: no item's words carries a key.
    for (const item of nodeMenu({ ids: ['decide'], triggers: 0, connections: 3 }, 'edit', true, mac)) {
      expect(item.words).not.toMatch(/F2|⌘|Ctrl/)
    }
  })
})

describe('nodeMenu, several chosen', () => {
  const group = { ids: ['a', 'b', 'c'], triggers: 0, connections: 5 }

  it('offers the editor Copy, Paste, Duplicate, Disconnect all and Delete of the group, with no Open settings and no Rename (6.5)', () => {
    // Fails without: the several branch of nodeMenu(), with its Copy first.
    // Fails without: the several branch's Paste, after Copy (6.5).
    const items = nodeMenu(group, 'edit', true, plain)

    expect(rows(items)).toEqual([
      ['Copy 3 nodes', 'Ctrl+C', null, false, 1],
      ['Paste', 'Ctrl+V', null, false, 1],
      ['Duplicate 3 nodes', 'Ctrl+D', null, false, 1],
      ['Disconnect all 3 nodes', null, null, false, 2],
      ['Delete 3 nodes', 'Delete', null, true, 2],
    ])
    expect(items.map((item) => item.action)).toEqual(['copy', 'paste', 'duplicate', 'disconnect', 'delete'])
    expect(items.map((item) => item.said)).toEqual(['Control+C', 'Control+V', 'Control+D', null, 'Delete'])
  })

  it('makes the group\'s Paste inert with nothing copied, saying why', () => {
    // Fails without: the `copied` reason of the several branch's Paste.
    const items = nodeMenu(group, 'edit', false, mac)

    expect(rows(items)[1]).toEqual(['Paste', '⌘V', 'Nothing is copied yet.', false, 1])
    expect(items.map((item) => item.reason)).toEqual([null, 'Nothing is copied yet.', null, null, null])
  })

  it('makes Disconnect all inert when the group has no connection, saying why', () => {
    // Fails without: the `connections === 0` reason of the several branch.
    const items = nodeMenu({ ...group, connections: 0 }, 'edit', true, plain)

    expect(items[3]?.reason).toBe('The 3 nodes have no connections.')
    expect(items[2]?.reason).toBeNull()
    expect(items[4]?.reason).toBeNull()
  })

  it('makes Duplicate inert when every chosen node is a trigger, and not when only some are; Copy stays able', () => {
    // Fails without: the `triggers === ids.length` reason of the several branch.
    expect(nodeMenu({ ids: ['x', 'y'], triggers: 2, connections: 1 }, 'edit', true, plain)[2]?.reason).toBe('x was not duplicated: a graph has one trigger.')
    expect(nodeMenu({ ...group, triggers: 1 }, 'edit', true, plain)[2]?.reason).toBeNull()
    expect(nodeMenu({ ids: ['x', 'y'], triggers: 2, connections: 1 }, 'edit', true, plain)[0]?.reason).toBeNull()
  })

  it('offers one who may only arrange or view Copy 3 nodes alone, with its key, on a Mac too, and no Paste', () => {
    // Fails without: the other readers' Copy of the several branch.
    for (const reader of ['arrange', 'view'] as const) {
      const items = nodeMenu(group, reader, true, plain)

      expect(rows(items)).toEqual([['Copy 3 nodes', 'Ctrl+C', null, false, 1]])
      expect(items.map((item) => [item.action, item.said])).toEqual([['copy', 'Control+C']])
      expect(nodeMenu(group, reader, false, mac).map((item) => [item.key, item.said])).toEqual([['⌘C', 'Meta+C']])
    }
  })
})

describe('canvasMenu', () => {
  const clip = { words: 'Paste 2 nodes route and declined', reason: null }
  const none = { words: 'Paste', reason: 'Nothing is copied yet.' }

  it('offers Fit to view to every reader and Tidy up to who may arrange', () => {
    // Fails without: the `mayArrange` item of canvasMenu().
    for (const reader of ['edit', 'arrange', 'view'] as const) {
      expect(rows(canvasMenu(reader, true, null, plain))).toEqual([['Fit to view', null, null, false, 0], ['Tidy up', null, null, false, 0]])
      expect(rows(canvasMenu(reader, false, null, plain))).toEqual([['Fit to view', null, null, false, 0]])
    }
  })

  it('names the actions', () => {
    // Fails without: the actions `fit` and `tidy`.
    expect(canvasMenu('edit', true, null, plain).map((item) => item.action)).toEqual(['fit', 'tidy'])
    // Fails without: the action `paste` of canvasMenu().
    expect(canvasMenu('edit', true, clip, plain).map((item) => item.action)).toEqual(['paste', 'fit', 'tidy'])
  })

  it('puts the editor\'s Paste first, named by what it pastes, with its key', () => {
    // Fails without: the Paste of canvasMenu() for one who may edit.
    expect(rows(canvasMenu('edit', true, clip, plain))).toEqual([
      ['Paste 2 nodes route and declined', 'Ctrl+V', null, false, 0],
      ['Fit to view', null, null, false, 0],
      ['Tidy up', null, null, false, 0],
    ])
    expect(canvasMenu('edit', true, clip, mac).map((item) => [item.key, item.said])).toEqual([['⌘V', 'Meta+V'], [null, null], [null, null]])
  })

  it('makes the editor\'s Paste inert with nothing copied, saying why', () => {
    // Fails without: `paste.reason` given to the item of canvasMenu().
    expect(rows(canvasMenu('edit', false, none, plain))).toEqual([
      ['Paste', 'Ctrl+V', 'Nothing is copied yet.', false, 0],
      ['Fit to view', null, null, false, 0],
    ])
  })

  it('offers no Paste to one who may only arrange or view, with a clip or without', () => {
    // Fails without: the `reader === 'edit'` condition of canvasMenu()'s Paste.
    for (const paste of [clip, none]) {
      expect(rows(canvasMenu('arrange', true, paste, plain))).toEqual([['Fit to view', null, null, false, 0], ['Tidy up', null, null, false, 0]])
      expect(rows(canvasMenu('view', false, paste, plain))).toEqual([['Fit to view', null, null, false, 0]])
    }
  })
})

describe('menuName', () => {
  it('names the node or the canvas', () => {
    // Fails without: the branches of menuName().
    expect(menuName({ node: 'decide' })).toBe('Node decide')
    expect(menuName('canvas')).toBe('Canvas')
    // Fails without: the `nodes` branch of menuName() (6.5).
    expect(menuName({ nodes: 3 })).toBe('3 nodes')
  })
})

describe('firstActive', () => {
  const item = (words: string, reason: string | null): MenuItem<string> => ({ action: words, words, key: null, said: null, reason, danger: false, group: 0 })

  it('is the first item that can act, else 0', () => {
    // Fails without: the search for `reason === null`.
    expect(firstActive([item('a', 'no'), item('b', null), item('c', null)])).toBe(1)
    expect(firstActive([item('a', 'no'), item('b', 'no')])).toBe(0)
    expect(firstActive([])).toBe(0)
  })
})

describe('menuStep', () => {
  const item = (words: string, reason: string | null = null): MenuItem<string> => ({ action: words, words, key: null, said: null, reason, danger: false, group: 0 })
  const items = [item('Open settings'), item('Rename'), item('Duplicate', 'inert'), item('Delete')]

  it('moves one with the arrows, wrapping, over the inert ones too', () => {
    // Fails without: the arrow branches of menuStep().
    expect(menuStep(items, 0, 'ArrowDown')).toBe(1)
    expect(menuStep(items, 1, 'ArrowDown')).toBe(2)
    expect(menuStep(items, 3, 'ArrowDown')).toBe(0)
    expect(menuStep(items, 1, 'ArrowUp')).toBe(0)
    expect(menuStep(items, 0, 'ArrowUp')).toBe(3)
  })

  it('goes to the ends with Home and End', () => {
    // Fails without: the Home and End branches.
    expect(menuStep(items, 2, 'Home')).toBe(0)
    expect(menuStep(items, 1, 'End')).toBe(3)
  })

  it('goes to the next item that starts with the letter, any case, wrapping', () => {
    // Fails without: the letter search.
    expect(menuStep(items, 0, 'd')).toBe(2)
    expect(menuStep(items, 0, 'D')).toBe(2)
    expect(menuStep(items, 2, 'd')).toBe(3)
    expect(menuStep(items, 3, 'd')).toBe(2)
    expect(menuStep(items, 3, 'o')).toBe(0)
  })

  it('answers null for a letter nothing starts with, another key and an empty list', () => {
    // Fails without: the `null` answers of menuStep().
    expect(menuStep(items, 0, 'x')).toBeNull()
    expect(menuStep(items, 0, 'Enter')).toBeNull()
    expect(menuStep(items, 0, 'Tab')).toBeNull()
    expect(menuStep(items, 0, ' ')).toBeNull()
    expect(menuStep([], 0, 'ArrowDown')).toBeNull()
    expect(menuStep([], 0, 'Home')).toBeNull()
    expect(menuStep([], 0, 'd')).toBeNull()
  })

  it('stays on the one item that starts with the letter', () => {
    // Fails without: the wrap reaching `at` itself.
    expect(menuStep(items, 1, 'r')).toBe(1)
  })
})

describe('menuPlace', () => {
  const size = { width: 220, height: 180 }

  it('keeps a menu that fits where it was asked', () => {
    // Pin: the anchor is the start; a shell that answers the anchor passes.
    expect(menuPlace({ x: 100, y: 120 }, size, { width: 1280, height: 800 })).toEqual({ x: 100, y: 120 })
  })

  it('moves a menu near the right and the bottom edge in, with 8 px to spare, at 375 x 812', () => {
    // Fails without: the `view - size - 8` bound.
    const view = { width: 375, height: 812 }

    expect(menuPlace({ x: 370, y: 100 }, size, view)).toEqual({ x: 147, y: 100 })
    expect(menuPlace({ x: 100, y: 800 }, size, view)).toEqual({ x: 100, y: 624 })
    expect(menuPlace({ x: 374, y: 811 }, size, view)).toEqual({ x: 147, y: 624 })
  })

  it('moves a menu near the right and the bottom edge in at 2560 x 1440', () => {
    // Fails without: the `view - size - 8` bound.
    const view = { width: 2560, height: 1440 }

    expect(menuPlace({ x: 2555, y: 10 }, size, view)).toEqual({ x: 2332, y: 10 })
    expect(menuPlace({ x: 10, y: 1435 }, size, view)).toEqual({ x: 10, y: 1252 })
    expect(menuPlace({ x: 1200, y: 700 }, size, view)).toEqual({ x: 1200, y: 700 })
  })

  it('keeps 8 px from the left and the top', () => {
    // Fails without: the lower bound of 8.
    expect(menuPlace({ x: 0, y: 3 }, size, { width: 375, height: 812 })).toEqual({ x: 8, y: 8 })
    expect(menuPlace({ x: -20, y: -4 }, size, { width: 375, height: 812 })).toEqual({ x: 8, y: 8 })
  })

  it('puts a menu larger than the view at 8', () => {
    // Fails without: the `Math.max(8, …)` after the upper bound.
    expect(menuPlace({ x: 200, y: 300 }, { width: 400, height: 900 }, { width: 375, height: 812 })).toEqual({ x: 8, y: 8 })
  })

  it('rounds to whole pixels', () => {
    // Fails without: the Math.round.
    expect(menuPlace({ x: 10.6, y: 20.4 }, size, { width: 1280, height: 800 })).toEqual({ x: 11, y: 20 })
  })
})
