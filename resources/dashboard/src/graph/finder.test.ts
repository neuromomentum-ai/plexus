import { describe, expect, it } from 'vitest'
import { holding, ranked } from './finder'

interface Thing {
  name: string
  line: string
}

const find = (things: Thing[], words: string): string[] => ranked(things, words, (thing) => ({ names: [thing.name], line: thing.line })).map((thing) => thing.name)

const THINGS: Thing[] = [
  { name: 'only in line', line: 'the sort of thing' },
  { name: 'resort', line: '' },
  { name: 'a sort of name', line: '' },
  { name: 'sorter', line: '' },
]

describe('ranked', () => {
  // Fails without: a name that starts with the query first, then a word of the name, then the query inside the name, then the line alone.
  it('puts where the query matches in order: name starts, a word of the name starts, inside the name, the line only', () => {
    expect(find(THINGS, 'sort')).toEqual(['sorter', 'a sort of name', 'resort', 'only in line'])
  })

  // Fails without: candidates of one rank kept in the order given.
  it('keeps the given order among candidates of one rank', () => {
    const same = [{ name: 'beta sort', line: '' }, { name: 'alpha sort', line: '' }, { name: 'sort b', line: '' }, { name: 'sort a', line: '' }]

    expect(find(same, 'sort')).toEqual(['sort b', 'sort a', 'beta sort', 'alpha sort'])
  })

  // Fails without: the query read whatever its letter case, in the name and in the line.
  it('reads the query and the candidates in any letter case', () => {
    expect(find([{ name: 'Sorter', line: '' }, { name: 'x', line: 'SORT' }], 'SoRt')).toEqual(['Sorter', 'x'])
  })

  // Fails without: a word of the name found at the start of any word, split at spaces, dots and signs.
  it('takes a word of the name to start after a space, a dot or a sign', () => {
    expect(find([{ name: 'xsort', line: '' }, { name: 'trigger.sort', line: '' }, { name: 'x-sort', line: '' }], 'sort')).toEqual(['trigger.sort', 'x-sort', 'xsort'])
  })

  // Fails without: every word typed needed, a candidate ranked by its worst word.
  it('needs every word, and ranks a candidate by its worst word', () => {
    const list = [{ name: 'reply text', line: '' }, { name: 'text', line: 'a reply' }, { name: 'other', line: '' }]

    expect(find(list, 'text reply')).toEqual(['reply text', 'text'])
    expect(find(list, 'reply')).toEqual(['reply text', 'text'])
  })

  // Fails without: the best of a candidate's names counted.
  it('ranks by the best of several names', () => {
    const list = [{ names: ['zzz', 'in sort'], line: '' }, { names: ['qqq', 'sort'], line: '' }]

    expect(ranked(list, 'sort', (one) => ({ names: one.names, line: one.line })).map((one) => one.names[0])).toEqual(['qqq', 'zzz'])
  })

  // Fails without: nothing typed leaving the candidates as given, and words no candidate holds finding none.
  it('leaves every candidate as given for no words, and none for words nobody holds', () => {
    expect(find(THINGS, '  ')).toEqual(THINGS.map((thing) => thing.name))
    expect(find(THINGS, 'qwxz')).toEqual([])
  })
})

describe('holding', () => {
  const read = (thing: Thing) => ({ names: [thing.name], line: thing.line })

  // Fails without: a search that only holds back, leaving the order as given where ranking would change it.
  it('keeps the order given where ranked changes it', () => {
    expect(holding(THINGS, 'sort', read).map((thing) => thing.name)).toEqual(['only in line', 'resort', 'a sort of name', 'sorter'])
    expect(find(THINGS, 'sort')[0]).toBe('sorter')
  })

  // Fails without: a candidate that holds no word left out by both, and nothing typed leaving all.
  it('leaves out what does not hold every word, as ranked does', () => {
    expect(holding(THINGS, 'sort name', read).map((thing) => thing.name)).toEqual(['a sort of name'])
    expect(find(THINGS, 'sort name')).toEqual(['a sort of name'])
    expect(holding(THINGS, ' ', read)).toEqual(THINGS)
  })
})
