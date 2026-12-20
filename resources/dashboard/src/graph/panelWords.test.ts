import { describe, expect, it } from 'vitest'
import { CODED, CODED_HELP, connectionsOf, goToWords, noNodeWords, originLine, portRows, portTargets, readersWords, renamedWords } from './panelWords'

const edge = (from: string, to: string, port = 'out') => ({ from, port, to })

describe('originLine', () => {
  it('says a node the stored version lacks is new', () => {
    expect(originLine('agent-2', null, 3)).toBe('New: version 3 has no node agent-2.')
  })

  it('says a new node that takes the id of a stored node replaces it', () => {
    expect(originLine('output', null, 2, true)).toBe('New: it replaces the node output of version 2.')
  })

  it('says what a renamed node was named in the stored version', () => {
    expect(originLine('writer', 'answer', 1)).toBe('Named answer in version 1.')
  })

  it('says nothing of a node that is what the stored version has', () => {
    expect(originLine('answer', 'answer', 1)).toBeNull()
  })

  it('keeps an id with odd but allowed characters as it is', () => {
    expect(originLine('a_b-C9', 'X-1_y', 12)).toBe('Named X-1_y in version 12.')
    expect(originLine('-_-', null, 2)).toBe('New: version 2 has no node -_-.')
  })
})

describe('renamedWords', () => {
  it('says where the node was named, and how many settings now read the new id', () => {
    // Fails without: the count of settings in the line, one in its own words, none left unsaid.
    expect(renamedWords('sort', 'rank', 0, 0, null)).toBe('Renamed from sort.')
    expect(renamedWords('sort', 'rank', 1, 0, null)).toBe('Renamed from sort. 1 setting that reads sort now reads rank.')
    expect(renamedWords('sort', 'rank', 3, 0, null)).toBe('Renamed from sort. 3 settings that read sort now read rank.')
  })

  it('says how many cases name the old id and are not changed', () => {
    // Fails without: the cases' sentence, one in its own words.
    expect(renamedWords('sort', 'rank', 0, 1, null)).toBe('Renamed from sort. 1 case names sort; it is not changed.')
    expect(renamedWords('sort', 'rank', 3, 2, null)).toBe('Renamed from sort. 3 settings that read sort now read rank. 2 cases name sort; they are not changed.')
  })

  it("ends with the save's sentence where the cases' judge is shown a path of the old id, and not of another", () => {
    // Fails without: the judge's sentence, said only for a path of `from`.
    expect(renamedWords('sort', 'rank', 1, 2, 'nodes.sort.structured.text')).toBe(
      "Renamed from sort. 1 setting that reads sort now reads rank. 2 cases name sort; they are not changed. The cases' judge is shown nodes.sort.structured.text, and the graph has no node sort.",
    )
    expect(renamedWords('sort', 'rank', 0, 0, 'nodes.sorted.text')).toBe('Renamed from sort.')
  })
})

describe('readersWords', () => {
  it('is empty for none', () => {
    expect(readersWords([])).toBe('')
  })
})

describe('what the panel says of a reading', () => {
  it('says where a reading is that no setting holds, and what that means', () => {
    expect(CODED).toBe("in the type's code")
    expect(CODED_HELP).toBe("A reading in the type's code is not changed by a setting: the graph needs a node of that id.")
  })

  it('says the graph has no such node', () => {
    expect(noNodeWords('classify')).toBe('The graph has no node classify.')
  })
})

describe('connectionsOf', () => {
  it('counts the connections that leave the node and those that reach it', () => {
    expect(connectionsOf([edge('a', 'b'), edge('b', 'c'), edge('c', 'a'), edge('c', 'd')], 'a')).toBe(2)
  })

  it('counts a connection from the node to itself once', () => {
    expect(connectionsOf([edge('a', 'a'), edge('a', 'b')], 'a')).toBe(2)
  })

  it('counts none for a node nothing touches', () => {
    expect(connectionsOf([edge('b', 'c')], 'a')).toBe(0)
  })
})

describe('portRows', () => {
  it('has a row for each port in its order, with where it leads or nothing', () => {
    expect(portRows({ id: 'route', ports: ['declined', 'else'] }, [edge('route', 'x', 'else')])).toEqual([
      { port: 'declined', to: '' },
      { port: 'else', to: 'x' },
    ])
  })

  // Fails without: a port with no name, such as a new case's, left out of the rows.
  it('has no row for a port with no name', () => {
    expect(portRows({ id: 'route', ports: ['five', ''] }, [])).toEqual([{ port: 'five', to: '' }])
  })

  it('adds, after them, a port a connection leaves by that the node does not list', () => {
    expect(portRows({ id: 'n', ports: ['out'] }, [edge('n', 'a', 'gone'), edge('n', 'b', 'also'), edge('n', 'c', 'out')])).toEqual([
      { port: 'out', to: 'c' },
      { port: 'also', to: 'b' },
      { port: 'gone', to: 'a' },
    ])
  })

  it('reads the first connection of a port that has several', () => {
    expect(portRows({ id: 'n', ports: ['out'] }, [edge('n', 'b'), edge('n', 'a')])).toEqual([{ port: 'out', to: 'b' }])
  })

  it('ignores the connections of other nodes and has no row for a node with no port and no connection', () => {
    expect(portRows({ id: 'n', ports: [] }, [edge('m', 'n')])).toEqual([])
  })

  it('keeps a connection to a node that is not there', () => {
    expect(portRows({ id: 'n', ports: ['out'] }, [edge('n', 'ghost')])).toEqual([{ port: 'out', to: 'ghost' }])
  })
})

describe('portTargets', () => {
  const none = new Set<string>()

  it('is the nodes as given when none is a trigger', () => {
    expect(portTargets(['a', 'b'], 'b', none)).toEqual(['a', 'b'])
    expect(portTargets(['a', 'b'], '', none)).toEqual(['a', 'b'])
  })

  it('adds, last, the node the port leads to when the graph has no such node', () => {
    expect(portTargets(['a', 'b'], 'ghost', none)).toEqual(['a', 'b', 'ghost'])
  })

  // Fails without: the filter of `triggers` in portTargets() of panelWords.ts.
  it('leaves out a trigger, which takes no input', () => {
    expect(portTargets(['start', 'a', 'b'], '', new Set(['start']))).toEqual(['a', 'b'])
    expect(portTargets(['start', 'a', 'b'], 'b', new Set(['start']))).toEqual(['a', 'b'])
  })

  // Fails without: the exception for `to` in portTargets() of panelWords.ts.
  it('keeps the trigger the port leads to, in its place in the order', () => {
    expect(portTargets(['a', 'start', 'b'], 'start', new Set(['start']))).toEqual(['a', 'start', 'b'])
  })

  // Fails without: the comparison with `to` in the filter of portTargets() (a filter that kept every trigger would pass the test above and fail this one).
  it('leaves out another trigger beside the one the port leads to', () => {
    expect(portTargets(['s1', 's2', 'a'], 's2', new Set(['s1', 's2']))).toEqual(['s2', 'a'])
  })

  it('offers the node itself, which is no trigger, and a node of unknown type', () => {
    // A node of unknown type is not in `triggers`: only a trigger that is known to be one is.
    expect(portTargets(['route', 'mystery', 'a'], '', new Set(['start']))).toEqual(['route', 'mystery', 'a'])
  })

  it('still adds, last, a node the graph lacks when triggers are left out', () => {
    expect(portTargets(['start', 'a'], 'ghost', new Set(['start']))).toEqual(['a', 'ghost'])
  })
})

describe('goToWords', () => {
  it('names the node the button chooses', () => {
    expect(goToWords('answered')).toBe('Go to answered')
    expect(goToWords('a_b-9')).toBe('Go to a_b-9')
  })
})
