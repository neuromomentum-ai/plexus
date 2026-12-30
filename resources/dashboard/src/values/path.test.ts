import { describe, expect, it } from 'vitest'
import { drawable, goneLines, inWords, pathWords, piecesOf, placeholder, sourceOf } from './path'

describe('piecesOf', () => {
  // Fails without: piecesOf() finding each placeholder with its offsets and path.
  it('is each placeholder of a text, with its offsets and its path', () => {
    expect(piecesOf('Sort {{ nodes.sort.text }} and {{input.text}}.')).toEqual([
      { from: 5, to: 26, path: 'nodes.sort.text' },
      { from: 31, to: 45, path: 'input.text' },
    ])
  })

  // Fails without: the pattern's spaces being the engine's six ASCII ones, as PCRE reads \s with no /u.
  it('reads a no-break space as part of a path, as Engine\\Template does', () => {
    expect(piecesOf('{{ a\u00A0b }} {{\u00A0c }}')).toEqual([
      { from: 0, to: 9, path: 'a\u00A0b' },
      { from: 10, to: 17, path: '\u00A0c' },
    ])
  })

  // Fails without: the engine's pattern, which takes no space and no brace inside a path.
  it('is none for braces that are no placeholder', () => {
    expect(piecesOf('{{ not a path }}')).toEqual([])
    expect(piecesOf('{ "a": 1 }')).toEqual([])
    expect(piecesOf('{{')).toEqual([])
    expect(piecesOf('{{ }}')).toEqual([])
  })

  // Fails without: the space beside a path taking a line break, as Engine\Template reads it.
  it('holds a placeholder broken across lines, which is not drawable', () => {
    const text = 'Sort {{\n nodes.sort.text }}'
    const pieces = piecesOf(text)

    expect(pieces).toEqual([{ from: 5, to: 27, path: 'nodes.sort.text' }])
    expect(drawable(pieces[0]!, text)).toBe(false)
    expect(drawable(piecesOf('{{ last.text }}')[0]!, '{{ last.text }}')).toBe(true)
  })
})

describe('placeholder', () => {
  // Fails without: placeholder() writing the path between braces and spaces.
  it('is the path as a template writes it', () => {
    expect(placeholder('last.text')).toBe('{{ last.text }}')
  })
})

describe('pathWords', () => {
  // Fails without: pathWords() naming the run's input, the step before and a node by its id.
  it('is the path in words, its parts joined', () => {
    expect(pathWords('nodes.sort.structured.tags')).toBe('sort › structured › tags')
    expect(pathWords('input.order')).toBe('input › order')
    expect(pathWords('last.text')).toBe('the step before › text')
  })
})

describe('inWords', () => {
  // Fails without: inWords() putting the path of the server's sentence in words.
  it('is the server sentence with its path in words', () => {
    expect(inWords('reads nodes.sorted.text, and the graph has no node sorted')).toBe('reads sorted › text, and the graph has no node sorted')
    expect(inWords('case 1 has no path')).toBe('case 1 has no path')
  })
})

describe('sourceOf', () => {
  // Fails without: sourceOf() telling a node's own state from what a node gives.
  it('is the source a path reads, its id and the key after it', () => {
    expect(sourceOf('feedback.write')).toEqual({ kind: 'state', id: 'write', key: '' })
    expect(sourceOf('nodes.a.structured.tags')).toEqual({ kind: 'node', id: 'a', key: 'structured.tags' })
    expect(sourceOf('input.order')).toEqual({ kind: 'input', id: null, key: 'order' })
    expect(sourceOf('last')).toEqual({ kind: 'last', id: null, key: '' })
    expect(sourceOf('nodes')).toEqual({ kind: 'other', id: null, key: 'nodes' })
    expect(sourceOf('feedback.')).toEqual({ kind: 'other', id: null, key: 'feedback.' })
    expect(sourceOf('feedback')).toEqual({ kind: 'other', id: null, key: 'feedback' })
  })
})

describe('goneLines', () => {
  // Fails without: a sentence said of the field that reads its path alone, under the field's name and with the path in words.
  it('says of a field the sentences that name a path it reads', () => {
    const problems = ['reads nodes.old.count, and the graph has no node old', 'reads nodes.old.text, and the graph has no node old', 'case 1 has no path']

    expect(goneLines('When', ['nodes.old.count'], problems)).toEqual(['When reads old › count, and the graph has no node old'])
    expect(goneLines('When', [''], problems)).toEqual([])
  })

  // Fails without: a sentence that says of a value where it is given, or what it is, said of the field as well.
  it.each([
    ['which only the steps of the loop each_story are given'],
    ['which is no list'],
  ])('says what goes on with %s', (rest) => {
    expect(goneLines('When', ['nodes.each_story.item'], [`reads nodes.each_story.item, ${rest}`])).toEqual([`When reads each_story › item, ${rest}`])
  })
})
