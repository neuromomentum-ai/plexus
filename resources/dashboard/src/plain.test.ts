import { describe, expect, it } from 'vitest'
import { capital, clone, compare, given, has, isObject, isStrings, keyMaker, list, newest, patched, phpTrim, plainDigits, queryPage, removedAt, replacedAt, same, sentence, sentences, swapped, typedNumber, uncapital, without, withoutSaid, withoutSaidAt, wrappedStep } from './plain'

describe('phpTrim', () => {
  // Fails without: phpTrim() leaving one of PHP's six bytes at an end.
  it("takes space, tab, newline, carriage return, NUL and vertical tab from both ends, as PHP's trim does", () => {
    expect(phpTrim(' \t\n\r\0\x0Bword\0\x0B\r\n\t ')).toBe('word')
    expect(phpTrim(' \t\n\r\0\x0B')).toBe('')
  })

  // Fails without: phpTrim() taking more than PHP's six bytes, a no-break space among them.
  it('leaves what PHP does not call blank: a non-breaking space, a form feed, an ideographic space, a mark', () => {
    for (const other of ['\u00A0', '\f', '\u3000', '\uFEFF', '\u2003', '\u200B']) {
      expect(phpTrim(other), JSON.stringify(other)).toBe(other)
    }

    expect(phpTrim('\u00a0word\u00a0')).toBe('\u00a0word\u00a0')

    // Which JavaScript's own trim does call blank: the two differ here, and the server's is PHP's.
    expect('\u00A0\u00A0'.trim()).toBe('')
    expect(phpTrim('\u00A0\u00A0')).toBe('\u00A0\u00A0')
  })

  // Fails without: phpTrim() taking blanks from the middle of a text.
  it('keeps what is inside', () => {
    expect(phpTrim('  a b\nc  ')).toBe('a b\nc')
  })
})

describe('plain helpers', () => {
  // Fails without: capital changing more than the first letter, or giving an empty word a word of its own.
  it('writes the first letter as a capital and leaves an empty word empty', () => {
    expect(capital('two WORDS')).toBe('Two WORDS')
    expect(capital('')).toBe('')
  })

  // Fails without: uncapital(), or it changing more than the first letter.
  it('writes the first letter small and leaves an empty word empty', () => {
    expect(uncapital('Two WORDS')).toBe('two WORDS')
    expect(uncapital('')).toBe('')
  })

  // Fails without: isObject accepting an array or null, which would read a list as a keyed config.
  it('takes an object and refuses null, a list and a scalar', () => {
    expect(isObject({ a: 1 })).toBe(true)
    expect(isObject(null)).toBe(false)
    expect(isObject([])).toBe(false)
    expect(isObject('a')).toBe(false)
  })

  // Fails without: isStrings taking a list with a non-text item, or a value that is no list.
  it('takes a list of texts, empty too, and refuses any other value', () => {
    expect(isStrings(['a', ''])).toBe(true)
    expect(isStrings([])).toBe(true)
    expect(isStrings(['a', 1])).toBe(false)
    expect(isStrings('a')).toBe(false)
  })

  // Fails without: has reading the prototype chain, so 'toString' would count as a key the config holds.
  it('asks only for keys the object holds itself', () => {
    expect(has({ a: 1 }, 'a')).toBe(true)
    expect(has({}, 'toString')).toBe(false)
  })

  // Fails without: same comparing by reference, so two equal lists would differ.
  it('holds two values the same when they serialise alike', () => {
    expect(same({ a: [1] }, { a: [1] })).toBe(true)
    expect(same({ a: [1] }, { a: [2] })).toBe(false)
  })

  // Fails without: compare using the locale, which puts 'a' before 'B'; by code unit 'B' comes first.
  it('orders by code unit, never by locale', () => {
    expect(['a', 'B'].sort(compare)).toEqual(['B', 'a'])
    expect(compare('a', 'a')).toBe(0)
  })

  // Fails without: sentence taking an empty string or a number, which would show a blank where a sentence belongs.
  it('takes a string with something in it as a sentence', () => {
    expect(sentence('No.')).toBe('No.')
    expect(sentence('')).toBeNull()
    expect(sentence(3)).toBeNull()
  })

  // Fails without: sentences keeping an empty or non-string item, or reading a string as a list.
  it('keeps the sentences of a list and nothing of anything else', () => {
    expect(sentences(['a', '', 3, 'b'])).toEqual(['a', 'b'])
    expect(sentences('a')).toEqual([])
    expect(sentences(undefined)).toEqual([])
  })

  // Fails without: removedAt changing the list it is given, or dropping other than the item at the index.
  it('gives a copy of the list without the item at the index', () => {
    const items = ['a', 'b', 'c']

    expect(removedAt(items, 1)).toEqual(['a', 'c'])
    expect(items).toEqual(['a', 'b', 'c'])
    expect(removedAt(items, 5)).toEqual(['a', 'b', 'c'])
  })

  // Fails without: swapped moving the wrong neighbour, changing the list it is given, or moving an item past either end.
  it('gives a copy of the list with the item swapped with its neighbour, and the list as it was at an end', () => {
    const items = ['a', 'b', 'c']

    expect(swapped(items, 1, -1)).toEqual(['b', 'a', 'c'])
    expect(swapped(items, 1, 1)).toEqual(['a', 'c', 'b'])
    expect(swapped(items, 0, -1)).toEqual(['a', 'b', 'c'])
    expect(swapped(items, 2, 1)).toEqual(['a', 'b', 'c'])
    expect(items).toEqual(['a', 'b', 'c'])
  })

  // Fails without: typedNumber turning text that is no number into one, so the server could not name what was typed.
  it('reads typed text as a number when it is one, else leaves the text as typed', () => {
    expect(typedNumber(' 12 ', true)).toBe(12)
    expect(typedNumber('1.5', false)).toBe(1.5)
    expect(typedNumber('1.5', true)).toBe('1.5')
    expect(typedNumber('abc', false)).toBe('abc')
  })

  // Fails without: the digits of a number too large for JavaScript, which JSON would send as null, left as typed.
  it('leaves a number too large to hold as typed', () => {
    const digits = '9'.repeat(309)

    expect(typedNumber(digits, false)).toBe(digits)
  })

  // Fails without: String()'s exponent written out, below a millionth and from 1e21 on.
  it.each([
    [0.0000001, '0.0000001'],
    [-0.00000125, '-0.00000125'],
    [1e21, '1000000000000000000000'],
    [1.25e22, '12500000000000000000000'],
    [0.5, '0.5'],
  ])('writes %d in plain digits', (value, digits) => {
    expect(plainDigits(value)).toBe(digits)
  })

  // Fails without: list passing a non-list through, which a caller would then map over.
  it('gives a list as it is and no items for anything else', () => {
    expect(list([1])).toEqual([1])
    expect(list('a')).toEqual([])
    expect(list(null)).toEqual([])
  })

  // Fails without: keyMaker sharing one count between makers, or not starting at 0, so two lists would give a row the same key.
  it('gives each maker its own count of keys from 0', () => {
    const first = keyMaker()
    const second = keyMaker()

    expect([first(), first(), first()]).toEqual([0, 1, 2])
    expect(second()).toBe(0)
  })

  // Fails without: wrappedStep, the one forward and back step through a list that wraps at both ends.
  it('steps to the neighbour, wraps at both ends, and goes back from nothing to the last entry', () => {
    expect([wrappedStep(1, 4, true), wrappedStep(1, 4, false)]).toEqual([2, 0])
    expect([wrappedStep(3, 4, true), wrappedStep(0, 4, false)]).toEqual([0, 3])
    expect([wrappedStep(-1, 4, true), wrappedStep(-1, 4, false)]).toEqual([0, 3])
  })
})

describe('newest', () => {
  // Fails without: an older read lands over a newer one, or the newest read is told it is stale.
  it('is true only for the read that began last', () => {
    const { start } = newest()
    const first = start()
    expect([first()]).toEqual([true])

    const second = start()

    expect([first(), second()]).toEqual([false, true])
  })

  // Fails without: a read that was dropped (its dialog closed) still lands.
  it('makes every read stale once dropped, and the next one begins fresh', () => {
    const { start, drop } = newest()
    const first = start()

    drop()
    const next = start()

    expect([first(), next()]).toEqual([false, true])
  })
})

describe('without', () => {
  // Fails without: a key meant to go would stay, or a key meant to stay would go, or the object read would be changed.
  it('copies the object without the named keys and leaves the object read as it was', () => {
    const read = { a: 1, b: 2, c: 3 }

    expect(without(read, ['a', 'c', 'missing'])).toEqual({ b: 2 })
    expect(without(read, [])).toEqual(read)
    expect(without(read, new Set(['a']))).toEqual({ b: 2, c: 3 })
    expect(read).toEqual({ a: 1, b: 2, c: 3 })
  })
})

describe('replacedAt', () => {
  // Fails without: the replaced key moving to the end, or the object read being changed.
  it('replaces one key\'s value in its place and leaves the object read as it was', () => {
    const read = { a: 1, b: 2, c: 3 }

    expect(Object.entries(replacedAt(read, 'b', 9))).toEqual([['a', 1], ['b', 9], ['c', 3]])
    expect(read.b).toBe(2)
  })
})

describe('clone', () => {
  // Fails without: the copy would share its nested objects with the original, or a reactive proxy would not be copied.
  it('copies a JSON value deeply, so a change to the copy leaves the original', () => {
    const read = { a: { b: [1, 2] }, c: 'x' }
    const copy = clone(read)

    copy.a.b.push(3)

    expect(copy).toEqual({ a: { b: [1, 2, 3] }, c: 'x' })
    expect(read.a.b).toEqual([1, 2])
  })
})

describe('a route query', () => {
  // Fails without: queryPage reading a page that is not a whole number above 1, or other than the first of several.
  it('reads the page of a route query as a whole number above 1, else 1', () => {
    expect(queryPage({ page: '3' })).toBe(3)
    expect(queryPage({ page: ['2', '5'] })).toBe(2)
    expect(queryPage({ page: ['0', '5'] })).toBe(1)
    expect(queryPage({ page: '2.5' })).toBe(1)
    expect(queryPage({})).toBe(1)
  })

  // Fails without: given reading other than the last string of a route query's name.
  it('reads the last string a route query gives a name, else empty', () => {
    expect(given({ a: ['x', 'y'] }, 'a')).toBe('y')
    expect(given({ a: 1 }, 'a')).toBe('')
    expect(given({}, 'a')).toBe('')
  })
})

describe('withoutSaid', () => {
  // Fails without: typing in a field that was said nothing of would give a new object, and a redraw.
  it('empties what a field was said, and returns the same object when nothing was said', () => {
    const said = { name: ['too long'], text: [] as string[] }

    expect(withoutSaid(said, 'name')).toEqual({ name: [], text: [] })
    expect(withoutSaid(said, 'text')).toBe(said)
  })
})

describe('withoutSaidAt', () => {
  // Fails without: a path that is said nothing of would give a new outcome, and a null outcome would be read.
  it('drops what the fields say of a path, and returns the same outcome when they say nothing of it', () => {
    const outcome = { fields: { 'a.b': ['wrong'], c: ['also'] } }

    expect(withoutSaidAt(outcome, 'a.b')).toEqual({ fields: { c: ['also'] } })
    expect(withoutSaidAt(outcome, 'd')).toBe(outcome)
    expect(withoutSaidAt(null, 'a.b')).toBeNull()
  })
})

describe('patched', () => {
  // Fails without: an item of another key would change, or the item of the key would lose the part given.
  it('changes the item of the key by the part, and leaves every item as it was when no key is its own', () => {
    const list = [{ key: 1, name: 'a' }, { key: 2, name: 'b' }]

    expect(patched(list, 2, { name: 'c' })).toEqual([{ key: 1, name: 'a' }, { key: 2, name: 'c' }])
    expect(patched(list, 3, { name: 'c' })[0]).toBe(list[0])
    expect(patched(list, 3, { name: 'c' })[1]).toBe(list[1])
  })
})
