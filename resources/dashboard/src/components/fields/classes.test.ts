import { describe, expect, it } from 'vitest'
import { faults, listed, moved, soundName, written, type ClassRow } from './classes'

const label = (key: string, name: string, meaning = `${name} it is.`) => ({ key, name, meaning })
const row = (key: string, name: string, labels: ClassRow['labels']): ClassRow => ({ key, name, labels })
const names = (rows: ClassRow[] | null) => rows?.map((one) => [one.name, one.labels.map((each) => [each.name, each.meaning])])
const NONE = new Map<string, string>()

describe('listed', () => {
  // Fails without: the classes and the labels drawn in the order of their names, as a version reads them back.
  it('draws the classes and their labels in the order of their names', () => {
    const stored = { topic: { labels: { refund: 'Money back.', billing: 'A bill.' } }, language: { labels: { lt: 'Lithuanian.', en: 'English.' } } }

    expect(names(listed(stored))).toEqual([
      ['language', [['en', 'English.'], ['lt', 'Lithuanian.']]],
      ['topic', [['billing', 'A bill.'], ['refund', 'Money back.']]],
    ])
  })

  // Fails without: nothing, and an empty object that arrives as [], drawn as no class.
  it.each([undefined, null, []])('draws %j as no class', (stored) => {
    expect(listed(stored)).toEqual([])
  })

  // Fails without: labels that arrive as [] drawn as none.
  it('draws labels that arrive as [] as none', () => {
    expect(names(listed({ topic: { labels: [] } }))).toEqual([['topic', []]])
  })

  // Fails without: each shape rows cannot draw refused, so it is shown as stored.
  it.each([
    ['a list of classes', [{ labels: { a: 'A.' } }]],
    ['a text', 'topic'],
    ['a class with no labels', { topic: {} }],
    ['a key beside labels', { topic: { labels: { a: 'A.', b: 'B.' }, note: 'x' } }],
    ['a meaning that is no text', { topic: { labels: { a: 1, b: 'B.' } } }],
    ['labels that are a list', { topic: { labels: ['a', 'b'] } }],
    ['a class that is no object', { topic: 'a' }],
  ])('cannot draw %s', (_, stored) => {
    expect(listed(stored)).toBeNull()
  })
})

describe('written', () => {
  // Fails without: the stored object itself given back where nothing changed, whatever the order of its keys.
  it('gives back the stored object itself for rows drawn from it', () => {
    const stored = { topic: { labels: { refund: 'Money back.', billing: 'A bill.' } }, language: { labels: { lt: 'Lithuanian.', en: 'English.' } } }

    expect(written(listed(stored)!, stored, NONE, NONE)).toBe(stored)
  })

  // Fails without: a class nobody changed kept as its stored object, and the stored order of the classes and labels kept.
  it('keeps the other classes as stored where one changes', () => {
    const stored = { topic: { labels: { refund: 'Money back.', billing: 'A bill.' } }, language: { labels: { lt: 'Lithuanian.', en: 'English.' } } }
    const rows = listed(stored)!
    rows[1]!.labels[0]!.meaning = 'A bill to pay.'

    const next = written(rows, stored, NONE, NONE)

    expect(next.language).toBe(stored.language)
    expect(Object.keys(next)).toEqual(['topic', 'language'])
    expect(Object.entries(next.topic!.labels)).toEqual([['refund', 'Money back.'], ['billing', 'A bill to pay.']])
  })

  // Fails without: a class or a label whose name is empty or doubled written under its last whole name, and one with none left out.
  it('writes a row whose name is empty or doubled under its last whole name, and leaves out one with none', () => {
    const rows = [row('a', 'topic', [label('a1', 'billing'), label('a2', '', 'Money back.'), label('a3', 'billing', 'Again.')]), row('b', '', [label('b1', 'x')]), row('c', 'topic', [label('c1', 'y')])]
    const classLast = new Map([['a', 'topic'], ['c', 'mood']])
    const labelLast = new Map([['a1', 'billing'], ['a2', 'refund']])

    expect(written(rows, undefined, classLast, labelLast)).toEqual({ topic: { labels: { billing: 'billing it is.', refund: 'Money back.' } }, mood: { labels: { y: 'y it is.' } } })
  })

  // Fails without: a meaning written as it is typed, an empty one too.
  it('writes an empty meaning as typed', () => {
    expect(written([row('a', 'topic', [label('a1', 'billing', '')])], undefined, NONE, NONE)).toEqual({ topic: { labels: { billing: '' } } })
  })
})

describe('faults', () => {
  const two = (key: string) => [label(`${key}1`, 'yes'), label(`${key}2`, 'no')]
  const sentences = (rows: ClassRow[], stops: string[] = [], route: string | null = null) => Object.fromEntries(faults(rows, stops, route))

  // Fails without: each sentence a class's name gives, by the server's rules and the version's.
  it.each([
    ['', 'A class needs a name.'],
    ['Topic', "A class's name is small letters, digits and _, and not digits alone."],
    ['123', "A class's name is small letters, digits and _, and not digits alone."],
    ['reason', "A class cannot be named reason: that name holds the model's reason."],
    ['route', 'A class cannot be named route: that name holds the way the run went.'],
    ['ended_at', 'A class cannot be named ended_at: that name holds where the run ended.'],
  ])('says of a class named %j: %s', (name, sentence) => {
    expect(sentences([row('a', name, two('a'))])).toEqual({ a: sentence })
  })

  // Fails without: two classes of one name each said so.
  it('says two classes are named alike', () => {
    expect(sentences([row('a', 'topic', two('a')), row('b', 'topic', two('b'))])).toEqual({ a: 'Two classes are named topic.', b: 'Two classes are named topic.' })
  })

  // Fails without: the count of labels held to 2 to 20.
  it.each([1, 21])('says a class of %i labels needs 2 to 20', (count) => {
    const labels = Array.from({ length: count }, (_, at) => label(`a${at}`, `l${at}`))

    expect(sentences([row('a', 'topic', labels)])).toEqual({ 'a/labels': 'A class needs 2 to 20 labels.' })
  })

  // Fails without: a label with no name said so, and its meaning said only once it has a name.
  it('says a label needs a name, and nothing of its meaning before it has one', () => {
    expect(sentences([row('a', 'topic', [label('a1', '', ''), label('a2', 'no')])])).toEqual({ a1: 'A label needs a name.' })
  })

  // Fails without: a meaning of spaces alone refused as the server refuses it.
  it('says what a label with no meaning means', () => {
    expect(sentences([row('a', 'topic', [label('a1', 'yes', '  '), label('a2', 'no')])])).toEqual({ 'a1/meaning': 'Say what yes means, in one sentence.' })
  })

  // Fails without: two labels of one name in a class each said so.
  it('says two labels are named alike', () => {
    expect(sentences([row('a', 'topic', [label('a1', 'yes'), label('a2', 'yes')])])).toEqual({ a1: 'Two labels are named yes.', a2: 'Two labels are named yes.' })
  })

  // Fails without: the stop's sentence said for the labels of the routing class alone.
  it('says a label of the routing class is also a stop, and nothing of another class', () => {
    const rows = [row('a', 'topic', [label('a1', 'refused'), label('a2', 'no')]), row('b', 'tone', [label('b1', 'refused'), label('b2', 'calm')])]

    expect(sentences(rows, ['refused'], 'topic')).toEqual({ a1: 'refused is also a stop of this node: a port may be only one of them.' })
    expect(sentences(rows, ['refused'], null)).toEqual({})
  })

  // Fails without: a label's name of other characters left to the server, whose sentence the table does not word.
  it('says nothing of its own for a label named with other characters', () => {
    expect(sentences([row('a', 'topic', [label('a1', 'Yes'), label('a2', '12')])])).toEqual({})
  })
})

describe('moved', () => {
  const at = (pairs: [string, string][]) => new Map(pairs)
  const named = (pairs: [string, string][]) => pairs.map(([key, name]) => ({ key, name }))

  // Fails without: a row whose whole name differs from its last whole name moved from one to the other.
  it('moves a row from its last whole name to its whole name', () => {
    const last = at([['a', 'en']])

    expect(moved(named([['a', 'eng']]), last)).toEqual([{ from: 'en', to: 'eng' }])
    expect(last.get('a')).toBe('eng')
  })

  // Fails without: an empty name and a name two rows hold moving nothing.
  it('moves nothing for a row with no whole name', () => {
    const last = at([['a', 'en'], ['b', 'lt']])

    expect(moved(named([['a', ''], ['b', 'lt']]), last)).toEqual([])
    expect(moved(named([['a', 'lt'], ['b', 'lt']]), last)).toEqual([])
    expect(last.get('a')).toBe('en')
  })

  // Fails without: a move onto a row's last whole name held back while that row stays.
  it('holds back a move onto the last whole name of a row that stays', () => {
    const last = at([['a', 'en'], ['b', 'lt']])

    expect(moved(named([['a', 'lt'], ['b', '']]), last)).toEqual([])
    expect(last.get('a')).toBe('en')
  })

  // Fails without: two rows swapping standing together.
  it('moves two rows swapping their names together', () => {
    const last = at([['a', 'en'], ['b', 'lt']])

    expect(moved(named([['a', 'lt'], ['b', 'en']]), last)).toEqual([{ from: 'en', to: 'lt' }, { from: 'lt', to: 'en' }])
    expect([last.get('a'), last.get('b')]).toEqual(['lt', 'en'])
  })

  // Fails without: a taken name that no row holds as its last blocking a move onto it, the row read again later.
  it('holds back a move onto a port an edge of no row is on, and moves on from the last whole name', () => {
    const last = at([['a', 'cu']])

    expect(moved(named([['a', 'cut']]), last, soundName, ['cut', 'cu'])).toEqual([])
    expect(last.get('a')).toBe('cu')
    expect(moved(named([['a', 'cute']]), last, soundName, ['cut', 'cu'])).toEqual([{ from: 'cu', to: 'cute' }])
  })

  // Fails without: a taken name moved onto where the row that holds it moves away in the same change.
  it('moves three rows rotating their names together, each name taken', () => {
    const last = at([['a', 'a'], ['b', 'b'], ['c', 'c']])

    expect(moved(named([['a', 'b'], ['b', 'c'], ['c', 'a']]), last, soundName, ['a', 'b', 'c'])).toEqual([{ from: 'a', to: 'b' }, { from: 'b', to: 'c' }, { from: 'c', to: 'a' }])
  })

  // Fails without: a new row not taking as its last a name whose port an edge of no row is on.
  it('gives a new row no last whole name where its name is taken', () => {
    const last = new Map<string, string>()

    expect(moved(named([['n', 'x']]), last, soundName, ['x'])).toEqual([])
    expect(last.has('n')).toBe(false)
  })

  // Fails without: a row with no last whole name taking its name as its last, and none that is another row's last.
  it('gives a new row its whole name as its last, unless another row holds it', () => {
    const last = at([['a', 'en']])

    expect(moved(named([['a', ''], ['n', 'en']]), last)).toEqual([])
    expect(last.has('n')).toBe(false)
    expect(moved(named([['a', ''], ['n', 'de']]), last)).toEqual([])
    expect(last.get('n')).toBe('de')
  })
})
