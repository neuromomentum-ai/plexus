import { describe, expect, it } from 'vitest'
import { fieldsOf, optionsOf } from '../../registry'
import type { Field, GraphNode, ModelEffort, Registry } from '../../types'
import {
  changedLine,
  choiceOptions,
  effortChoice,
  effortHelp,
  effortOptions,
  valueAt,
  withValueAt,
  fieldRows,
  givenAtOnce,
  givenOffer,
  withGivenInOrder,
  skillsTicked,
  withGivenKept,
  jsonIsCurrent,
  jsonRereads,
  keepIfSame,
  jsonText,
  namesNote,
  labelParts,
  namesRows,
  nextNames,
  numberFrom,
  numberNote,
  parseJson,
  refuseOthers,
  rowsAfter,
  STORED_OPTION,
  textFrom,
  textNote,
  areaText,
  saysNoSettings,
  textShown,
  withField,
  withOthers,
  alsoStored,
  fieldsOfNode,
} from './values'
import { otherSettings, sameConfig } from '../../graph/edit'

const field = (key: string, kind: Field['kind'] = 'text'): Field => ({ key, label: key, kind })

describe('textFrom', () => {
  it('is the text, and nothing when the text is empty', () => {
    expect(textFrom('hello')).toBe('hello')
    expect(textFrom('')).toBeUndefined()
  })

  it('keeps a text of spaces as it is typed', () => {
    expect(textFrom('  ')).toBe('  ')
  })
})

describe('areaText', () => {
  it('is the text as a text box holds it: every line ending a single newline', () => {
    expect(areaText('a\r\nb\r\nc')).toBe('a\nb\nc')
    expect(areaText('a\rb')).toBe('a\nb')
    expect(areaText('a\nb')).toBe('a\nb')
  })

  it('is empty for what is no text', () => {
    expect(areaText(undefined)).toBe('')
    expect(areaText(5)).toBe('')
  })
})

describe('textShown', () => {
  it('is a string as it is, and nothing for a key that is absent', () => {
    expect(textShown('a\nb')).toBe('a\nb')
    expect(textShown(undefined)).toBe('')
  })

  it('is nothing for a value that is no text: the control is empty and the note says what is stored', () => {
    expect(textShown(5)).toBe('')
    expect(textShown(false)).toBe('')
    expect(textShown(['a'])).toBe('')
    expect(textShown(null)).toBe('')
    expect(textShown({ a: 1 })).toBe('')
  })
})

describe('textNote', () => {
  it('says nothing of text or of a key that is absent', () => {
    expect(textNote('x')).toBeNull()
    expect(textNote('')).toBeNull()
    expect(textNote(undefined)).toBeNull()
  })

  it.each([[null, 'null'], [5, '5'], [false, 'false'], [['a'], '["a"]'], [{ a: 1 }, '{"a":1}']])('says what %j is', (value, json) => {
    expect(textNote(value)).toBe(`Stored as ${json}, which is not text.`)
  })
})

describe('namesNote', () => {
  it('says nothing of a list or of a key that is absent', () => {
    expect(namesNote(['a'])).toBeNull()
    expect(namesNote([])).toBeNull()
    expect(namesNote(undefined)).toBeNull()
  })

  it.each([['a', '"a"'], [{ a: 1 }, '{"a":1}'], [3, '3'], [null, 'null']])('says what %j is', (value, json) => {
    expect(namesNote(value)).toBe(`Stored as ${json}, which is not a list of names.`)
  })
})

describe('numberFrom', () => {
  it.each([['5', 5], ['0', 0], ['-3', -3], ['2.5', 2.5], ['1e3', 1000], ['+4', 4], ['.5', 0.5], [' 7 ', 7]])('reads %s as %s', (text, value) => {
    expect(numberFrom(text, false)).toEqual({ ok: true, value })
  })

  it.each([[''], ['  ']])('reads an empty text (%j) as no value', (text) => {
    expect(numberFrom(text, false)).toEqual({ ok: true, value: undefined })
  })

  it.each([['abc'], ['1,5'], ['0x10'], ['Infinity'], ['NaN'], ['1e999'], ['5 6']])('refuses %s', (text) => {
    expect(numberFrom(text, false)).toEqual({ ok: false })
  })

  it('refuses an empty text a browser gives for text that is not a number', () => {
    expect(numberFrom('', true)).toEqual({ ok: false })
  })
})

describe('numberNote', () => {
  it('says nothing of a number or of no value', () => {
    expect(numberNote(5)).toBeNull()
    expect(numberNote(undefined)).toBeNull()
  })

  it('says what a value that is no number is', () => {
    expect(numberNote('many')).toBe('Stored as "many", which is not a number.')
    expect(numberNote([1])).toBe('Stored as [1], which is not a number.')
  })
})

describe('nextNames', () => {
  it('appends a name that is ticked, at the end', () => {
    expect(nextNames(['b', 'a'], 'c', true)).toEqual(['b', 'a', 'c'])
  })

  it('takes a name that is unticked out in place, the others keep their order', () => {
    expect(nextNames(['c', 'a', 'b'], 'a', false)).toEqual(['c', 'b'])
  })

  // A name stored twice is one name to the form: unticking takes out every copy of it.
  it('takes every copy of a name out when it is unticked', () => {
    expect(nextNames(['a', 'b', 'a'], 'a', false)).toEqual(['b'])
    expect(nextNames(['a', 'a'], 'a', false)).toBeUndefined()
  })

  it("leaves out an agent's skill when it is unticked, and the key when it was the only one", () => {
    expect(nextNames(['draft-message', 'plain-words'], 'draft-message', false)).toEqual(['plain-words'])
    expect(nextNames(['draft-message'], 'draft-message', false)).toBeUndefined()

    // What the form sends: the config without the key, so the save holds no copy of the skill.
    const field: Field = { key: 'skills', label: 'Skills', kind: 'names', options: 'skills' }
    const config = { instructions: 'Help.', skills: ['draft-message'] }
    expect(withField(config, field, nextNames(config.skills, 'draft-message', false), { set: true, value: ['draft-message'] })).toEqual({ instructions: 'Help.' })
  })

  it('does not repeat a name that is there', () => {
    expect(nextNames(['a'], 'a', true)).toEqual(['a'])
  })

  it('is nothing when the last name is taken out', () => {
    expect(nextNames(['a'], 'a', false)).toBeUndefined()
  })

  it('starts a list when the key was absent or held something that is no list', () => {
    expect(nextNames(undefined, 'a', true)).toEqual(['a'])
    expect(nextNames('a', 'b', true)).toEqual(['b'])
  })

  it('keeps an item that is no string', () => {
    expect(nextNames([1, 'a'], 'b', true)).toEqual([1, 'a', 'b'])
  })

  it('does not change the list it was given', () => {
    const list = ['a']

    nextNames(list, 'b', true)

    expect(list).toEqual(['a'])
  })
})

describe('namesRows', () => {
  const options = [{ value: 'x', label: 'X' }, { value: 'y', label: 'Y' }]

  it('has a row an option, ticked when the list holds it', () => {
    expect(namesRows(['y'], options, 'tools')).toEqual([
      { value: 'x', label: 'X', ticked: false },
      { value: 'y', label: 'Y', ticked: true },
    ])
  })

  it('has a ticked row, after the options, for a name that is no option', () => {
    expect(namesRows(['z', 'x'], options, 'tools')).toEqual([
      { value: 'x', label: 'X', ticked: true },
      { value: 'y', label: 'Y', ticked: false },
      { value: 'z', label: 'z (not registered here)', ticked: true },
    ])
  })

  it('says a name that is no option by where the options come from', () => {
    const label = (source: Parameters<typeof namesRows>[2]) => namesRows(['z'], options, source).find((row) => row.value === 'z')!.label

    expect(label('tools')).toBe('z (not registered here)')
    expect(label('guards')).toBe('z (not registered here)')
    expect(label('histories')).toBe('z (not registered here)')
    expect(label('records')).toBe('z (not registered here)')
    expect(label('events')).toBe('z (not registered here)')
    expect(label('knowledge')).toBe('z (not in this version)')
    expect(label('skills')).toBe('z (not in the library)')
    expect(label(['x', 'y'])).toBe('z (not one of the choices)')
    expect(label({ x: 'X' })).toBe('z (not one of the choices)')
  })

  it('has an unticked row for a skill the version holds and the library has not, so another agent can tick it', () => {
    const registry = { nodes: [], tools: [], guards: [], histories: [], sources: [], models: [], default_model: null, skills: [{ name: 'plain-words', description: 'Says it plainly.', tools: [] }], tool_details: [] } as Registry
    const field: Field = { key: 'skills', label: 'Skills', kind: 'names', options: 'skills' }
    const offered = optionsOf(field, { registry, knowledge: [], skills: ['old-notes'], graph: { nodes: [] } })

    expect(namesRows(undefined, offered, 'skills')).toEqual([
      { value: 'old-notes', label: 'old-notes (not in the library)', ticked: false },
      { value: 'plain-words', label: 'plain-words', ticked: false },
    ])
    expect(namesRows(['old-notes'], offered, 'skills')).toEqual([
      { value: 'old-notes', label: 'old-notes (not in the library)', ticked: true },
      { value: 'plain-words', label: 'plain-words', ticked: false },
    ])
  })

  it('parts a label into the name and what is said after it, so the name can stand in its own face', () => {
    expect(labelParts({ value: 'old-pricing', label: 'old-pricing (not in the library)' })).toEqual({ name: 'old-pricing', aside: '(not in the library)' })
    expect(labelParts({ value: 'draft-message', label: 'draft-message' })).toEqual({ name: 'draft-message', aside: null })
    expect(labelParts({ value: 'x', label: 'X' })).toEqual({ name: 'X', aside: null })
  })

  it('has one row for a name that is there twice', () => {
    expect(namesRows(['z', 'z'], options, 'tools').filter((row) => row.value === 'z')).toHaveLength(1)
  })

  it('has no row for an item that is no string, and none for no list', () => {
    expect(namesRows([1, null], options, 'tools').map((row) => row.ticked)).toEqual([false, false])
    expect(namesRows(undefined, options, 'tools').map((row) => row.ticked)).toEqual([false, false])
  })
})

describe('choiceOptions', () => {
  const options = [{ value: 'low', label: 'Low' }]

  it('is the options when the value is one of them, or none', () => {
    expect(choiceOptions('low', options, ['low'])).toEqual(options)
    expect(choiceOptions(undefined, options, ['low'])).toEqual(options)
    expect(choiceOptions('', options, ['low'])).toEqual(options)
  })

  it('keeps a value that is none of them, after the options, said by where the options come from', () => {
    expect(choiceOptions('odd', options, 'guards')).toEqual([...options, { value: 'odd', label: 'odd (not registered here)' }])
    expect(choiceOptions('odd', options, ['low'])).toEqual([...options, { value: 'odd', label: 'odd (not one of the choices)' }])
    expect(choiceOptions('odd', options, { low: 'Low' })).toEqual([...options, { value: 'odd', label: 'odd (not one of the choices)' }])
    expect(choiceOptions('odd', options, 'knowledge')).toEqual([...options, { value: 'odd', label: 'odd (not in this version)' }])
    expect(choiceOptions('odd', options, 'skills')).toEqual([...options, { value: 'odd', label: 'odd (not in the library)' }])
  })

  // Fails without: the `records` and `events` cases of notOnOffer().
  it('offers a stored record or event that is not registered once, as an unregistered tool is', () => {
    expect(choiceOptions('orders', options, 'records')).toEqual([...options, { value: 'orders', label: 'orders (not registered here)' }])
    expect(choiceOptions('order-paid', options, 'events')).toEqual([...options, { value: 'order-paid', label: 'order-paid (not registered here)' }])
    expect(choiceOptions('orders', [{ value: 'orders', label: 'orders' }], 'records')).toEqual([{ value: 'orders', label: 'orders' }])
  })

  // Fails without: the `flows` case of notOnOffer().
  it('says that no flow is named as a stored one the choice does not offer', () => {
    expect(choiceOptions('gone', options, 'flows').at(-1)).toEqual({ value: 'gone', label: 'gone (no flow is named so here)' })
  })

  it('adds no option for a model that is not listed: its choice says it apart', () => {
    expect(choiceOptions('odd', options, 'models')).toEqual(options)
  })

  it('keeps a value that is no string as one option of its own, said as JSON, apart from every name', () => {
    expect(choiceOptions(5, options, 'tools')[1]).toEqual({ value: STORED_OPTION, label: '5 (not a name)' })
    expect(choiceOptions(['a'], options, 'tools')[1]).toEqual({ value: STORED_OPTION, label: '["a"] (not a name)' })
    expect(choiceOptions(null, options, 'tools')[1]).toEqual({ value: STORED_OPTION, label: 'null (not a name)' })
    expect(choiceOptions(5, [{ value: '5', label: '5' }], 'tools')).toHaveLength(2)
  })
})

describe('jsonText', () => {
  it('is empty for a key that is absent', () => {
    expect(jsonText(undefined)).toBe('')
  })

  it('is the value with two spaces of indentation', () => {
    expect(jsonText({ a: [1, 2] })).toBe('{\n  "a": [\n    1,\n    2\n  ]\n}')
    expect(jsonText('x')).toBe('"x"')
    expect(jsonText(0)).toBe('0')
    expect(jsonText([])).toBe('[]')
  })
})

describe('parseJson', () => {
  it('gives the parsed value', () => {
    expect(parseJson('{"a": 1}')).toEqual({ ok: true, value: { a: 1 } })
    expect(parseJson('false')).toEqual({ ok: true, value: false })
    expect(parseJson('null')).toEqual({ ok: true, value: null })
  })

  it('gives no value for an emptied field', () => {
    expect(parseJson('')).toEqual({ ok: true, value: undefined })
    expect(parseJson(' \n ')).toEqual({ ok: true, value: undefined })
  })

  it.each([['{'], ['{"a": }'], ['abc'], ["{'a': 1}"], ['[1,]']])('refuses %s', (text) => {
    expect(parseJson(text)).toEqual({ ok: false })
  })

  it('keeps a key named __proto__ as an own property', () => {
    const parsed = parseJson('{"__proto__": 1}')

    expect(parsed.ok && Object.prototype.hasOwnProperty.call(parsed.value, '__proto__')).toBe(true)
  })
})

describe('jsonIsCurrent', () => {
  it('is false before anything was emitted, so the field shows what it is given', () => {
    expect(jsonIsCurrent({ a: 1 }, null)).toBe(false)
  })

  it('is true for what was just emitted, however its keys are ordered', () => {
    expect(jsonIsCurrent({ b: 2, a: 1 }, { value: { a: 1, b: 2 } })).toBe(true)
  })

  it('is false for another value', () => {
    expect(jsonIsCurrent({ a: 2 }, { value: { a: 1 } })).toBe(false)
  })

  it('takes a value the config left out for what was emptied', () => {
    expect(jsonIsCurrent(undefined, { value: undefined })).toBe(true)
    expect(jsonIsCurrent(undefined, { value: [] })).toBe(true)
    expect(jsonIsCurrent(undefined, { value: {} })).toBe(true)
    expect(jsonIsCurrent(undefined, { value: '' })).toBe(true)
  })

  it('is false when what was emitted is not empty and the config has nothing', () => {
    expect(jsonIsCurrent(undefined, { value: { a: 1 } })).toBe(false)
  })
})

describe('jsonRereads', () => {
  it('keeps the text when nothing was emitted and the value arrives again as it was shown', () => {
    // The person is typing "{": nothing parsed, nothing emitted; another field changed and the value came as a new object.
    expect(jsonRereads({ a: 1 }, null, { value: { a: 1 } })).toBe(false)
  })

  it('keeps the text when the value is what was last emitted', () => {
    expect(jsonRereads({ a: 2 }, { value: { a: 2 } }, { value: { a: 1 } })).toBe(false)
  })

  it('reads again a value that is neither what was emitted nor what was shown', () => {
    expect(jsonRereads({ a: 3 }, { value: { a: 2 } }, { value: { a: 2 } })).toBe(true)
    expect(jsonRereads({ a: 3 }, null, { value: { a: 1 } })).toBe(true)
  })

  it('reads again a value put back to the one first shown, after the field emitted another and showed that', () => {
    expect(jsonRereads({ a: 1 }, { value: { a: 2 } }, { value: { a: 2 } })).toBe(true)
  })

  it('takes a key left out for an emptied field', () => {
    expect(jsonRereads(undefined, null, { value: {} })).toBe(false)
  })
})

describe('keepIfSame', () => {
  it('gives back the earlier object while the new one says the same', () => {
    const before = { a: 1, b: [1] }

    expect(keepIfSame(before, { b: [1], a: 1 })).toBe(before)
  })

  it('gives the new one when it says something else, or there was none', () => {
    const next = { a: 2 }

    expect(keepIfSame({ a: 1 }, next)).toBe(next)
    expect(keepIfSame(null, next)).toBe(next)
  })
})

describe('refuseOthers', () => {
  const form = [field('model'), field('instructions')]

  it('allows an emptied field, an object and an empty list', () => {
    expect(refuseOthers(undefined, form)).toBeNull()
    expect(refuseOthers({ effort: 'high' }, form)).toBeNull()
    expect(refuseOthers([], form)).toBeNull()
  })

  it('refuses a key a field covers, naming it', () => {
    expect(refuseOthers({ effort: 1, model: 'm' }, form)).toBe('model has a field of its own above.')
  })

  it('refuses what is no object of settings', () => {
    expect(refuseOthers(5, form)).toBe('This is not an object of settings.')
    expect(refuseOthers([1], form)).toBe('This is not an object of settings.')
    expect(refuseOthers(null, form)).toBe('This is not an object of settings.')
  })

  it('allows every key when there is no form', () => {
    expect(refuseOthers({ model: 'm' }, [])).toBeNull()
  })
})

describe('withOthers', () => {
  const form = [field('model')]

  it('keeps the covered keys and replaces the others', () => {
    expect(withOthers({ model: 'm', old: 1 }, form, { fresh: 2 })).toEqual({ model: 'm', fresh: 2 })
  })

  it('takes every other key out for an emptied field or an empty list', () => {
    expect(withOthers({ model: 'm', old: 1 }, form, undefined)).toEqual({ model: 'm' })
    expect(withOthers({ model: 'm', old: 1 }, form, [])).toEqual({ model: 'm' })
  })

  it('is the whole config when there is no form', () => {
    expect(withOthers({ a: 1 }, [], { b: 2 })).toEqual({ b: 2 })
  })

  it('keeps a key named __proto__ as an own property, and the prototype', () => {
    const result = withOthers({ model: 'm' }, form, JSON.parse('{"__proto__": 1}'))

    expect(Object.prototype.hasOwnProperty.call(result, '__proto__')).toBe(true)
    expect(Object.getPrototypeOf(result)).toBe(Object.prototype)
  })

  it('keeps every covered key and value, and the others in the order the person wrote them', () => {
    const result = withOthers({ b: 1, model: 'm', a: 2 }, form, JSON.parse('{"z": 1, "m": 2, "a": 3}'))

    expect(Object.keys(result)).toEqual(['model', 'z', 'm', 'a'])
    expect(result).toEqual({ model: 'm', z: 1, m: 2, a: 3 })
  })

  it('does not change the config it was given', () => {
    const config = { model: 'm', old: 1 }

    withOthers(config, form, {})

    expect(config).toEqual({ model: 'm', old: 1 })
  })
})

describe('changedLine', () => {
  const was = (value: unknown) => ({ set: true, value })
  const absent = { set: false, value: undefined }

  it('is nothing when the value is what the version holds', () => {
    expect(changedLine('Model', 3, was('m'), 'm')).toBeNull()
    expect(changedLine('Model', 3, absent, undefined)).toBeNull()
    expect(changedLine('Options', 3, was({ a: 1, b: 2 }), { b: 2, a: 1 })).toBeNull()
  })

  it('says a short string, a number or a boolean as they were', () => {
    expect(changedLine('Model', 3, was('claude-a'), 'claude-b')).toBe('Model is “claude-a” in version 3.')
    expect(changedLine('Max tokens', 12, was(1024), 2048)).toBe('Max tokens is 1024 in version 12.')
    expect(changedLine('Max tokens', 1, was(0), undefined)).toBe('Max tokens is 0 in version 1.')
    expect(changedLine('Strict', 2, was(false), true)).toBe('Strict is false in version 2.')
  })

  it('says an empty string as empty', () => {
    expect(changedLine('Name', 2, was(''), 'x')).toBe('Name is empty in version 2.')
  })

  it('says a string of sixty characters, and not one of sixty-one', () => {
    expect(changedLine('Name', 2, was('a'.repeat(60)), 'x')).toBe(`Name is “${'a'.repeat(60)}” in version 2.`)
    expect(changedLine('Name', 2, was('a'.repeat(61)), 'x')).toBe('Changed since version 2.')
  })

  it('does not say a string of several lines', () => {
    expect(changedLine('Name', 2, was('a\nb'), 'x')).toBe('Changed since version 2.')
    expect(changedLine('Name', 2, was('a\rb'), 'x')).toBe('Changed since version 2.')
  })

  it('says a key the version did not have is not set', () => {
    expect(changedLine('Model', 3, absent, 'm')).toBe('Model is not set in version 3.')
  })

  it('says a structured value only changed', () => {
    expect(changedLine('Tools', 3, was(['a']), ['a', 'b'])).toBe('Changed since version 3.')
    expect(changedLine('Options', 3, was({ a: 1 }), { a: 2 })).toBe('Changed since version 3.')
    expect(changedLine('Options', 3, was(null), 1)).toBe('Changed since version 3.')
  })

  // Fails without: a line in a list of removed keys naming its key where its value cannot be said.
  it('names the key of a structured value in a list of removed keys', () => {
    expect(changedLine('note', 1, was('a'.repeat(61)), undefined, true)).toBe('note has been removed since version 1.')
    expect(changedLine('tag', 1, was('kept'), undefined, true)).toBe('tag is “kept” in version 1.')
  })
})

describe('fieldRows', () => {
  it('puts adjacent number fields in a row of up to three, and every other field alone', () => {
    const rows = fieldRows([field('a', 'text'), field('b', 'number'), field('c', 'number'), field('d', 'number'), field('e', 'number'), field('f', 'long_text'), field('g', 'number')])

    expect(rows.map((row) => row.map((one) => one.key))).toEqual([['a'], ['b', 'c', 'd'], ['e'], ['f'], ['g']])
  })

  it('does not join numbers that something else parts', () => {
    expect(fieldRows([field('a', 'number'), field('b', 'choice'), field('c', 'number')]).map((row) => row.length)).toEqual([1, 1, 1])
  })

  it('is no row for no field', () => {
    expect(fieldRows([])).toEqual([])
  })
})

describe('rowsAfter', () => {
  const fitting = (needed: number) => (rows: number) => rows >= needed

  it('stays where it is when the text fits and one row less would not', () => {
    expect(rowsAfter(6, fitting(6))).toBe(6)
  })

  it('grows a row at a time until the text fits', () => {
    expect(rowsAfter(4, fitting(7))).toBe(7)
  })

  it('shrinks while one row less still fits, down to four', () => {
    expect(rowsAfter(10, fitting(6))).toBe(6)
    expect(rowsAfter(10, fitting(1))).toBe(4)
  })

  it('stops at sixteen however long the text is', () => {
    expect(rowsAfter(4, fitting(100))).toBe(16)
  })

  it('takes a count outside four to sixteen back into it', () => {
    expect(rowsAfter(1, fitting(1))).toBe(4)
    expect(rowsAfter(30, fitting(30))).toBe(16)
  })
})

describe('withField: an emptied field keeps an empty value the stored version has', () => {
  const kind = (k: Field['kind']): Field => ({ key: 'tools', label: 'Tools', kind: k })
  const stored = (value: unknown) => ({ set: true, value })
  const absent = { set: false, value: undefined }

  it('puts a stored empty list back, so the node is not edited', () => {
    const was = { tools: [] }
    const edited = withField({ tools: ['a'] }, kind('names'), undefined, stored([]))

    expect(edited).toEqual({ tools: [] })
    expect(sameConfig(edited, was)).toBe(true)
  })

  it.each([['an empty string', ''], ['an empty object', {}]])('puts back %s', (_name, value) => {
    expect(withField({ tools: 'x' }, kind('text'), undefined, stored(value))).toEqual({ tools: value })
  })

  it('takes the key out when the stored version does not have it', () => {
    expect(withField({ tools: ['a'], other: 1 }, kind('names'), undefined, absent)).toEqual({ other: 1 })
  })

  it('takes the key out when the stored value is not empty', () => {
    expect(withField({ tools: 'y', other: 1 }, kind('text'), undefined, stored('x'))).toEqual({ other: 1 })
  })

  it('sets a value that is not empty as it is', () => {
    expect(withField({ tools: [] }, kind('names'), ['a'], stored([]))).toEqual({ tools: ['a'] })
  })

  it('keeps the place of the key', () => {
    expect(Object.keys(withField({ a: 1, tools: ['x'], b: 2 }, kind('names'), undefined, stored([])))).toEqual(['a', 'tools', 'b'])
  })
})

describe('withField: a long text keeps the line endings it was stored with', () => {
  const long: Field = { key: 'prompt', label: 'Prompt', kind: 'long_text' }
  const was = (value: unknown) => ({ set: true, value })

  it('emits the stored text itself when the typed text is it with its \r\n read as \n', () => {
    const result = withField({ prompt: 'x' }, long, 'a\nb\nc', was('a\r\nb\r\nc'))

    expect(result).toEqual({ prompt: 'a\r\nb\r\nc' })
  })

  it('emits the stored text when a text was changed and changed back', () => {
    const changed = withField({ prompt: 'a\r\nb' }, long, 'a\nbz', was('a\r\nb'))
    const back = withField(changed, long, 'a\nb', was('a\r\nb'))

    expect(back).toEqual({ prompt: 'a\r\nb' })
    expect(sameConfig(back, { prompt: 'a\r\nb' })).toBe(true)
  })

  it('writes the typed text with \r\n when the stored text uses \r\n throughout, a line added included', () => {
    expect(withField({}, long, 'a\nb\nc', was('a\r\nb'))).toEqual({ prompt: 'a\r\nb\r\nc' })
  })

  it('leaves a stored text that mixes line endings as typed', () => {
    expect(withField({}, long, 'a\nb\nc\nd', was('a\r\nb\nc'))).toEqual({ prompt: 'a\nb\nc\nd' })
  })

  it('leaves a stored text with \n only as typed', () => {
    expect(withField({}, long, 'a\nb\nc', was('a\nb'))).toEqual({ prompt: 'a\nb\nc' })
    expect(withField({}, long, 'a\nb', was('a\nb'))).toEqual({ prompt: 'a\nb' })
  })

  it('leaves a key the stored version does not have, and another kind of field, as typed', () => {
    expect(withField({}, long, 'a\nb', { set: false, value: undefined })).toEqual({ prompt: 'a\nb' })
    expect(withField({}, { ...long, kind: 'text' }, 'a\nb', was('a\r\nb'))).toEqual({ prompt: 'a\nb' })
  })
})

describe('skillsTicked and givenAtOnce', () => {
  it('lists the names ticked in `skills`, in that order and once, and ignores what is no name', () => {
    expect(skillsTicked({ skills: ['policy', 'draft-message', 'policy', 3] })).toEqual(['policy', 'draft-message'])
    expect(skillsTicked({ skills: 'policy' })).toEqual([])
    expect(skillsTicked({})).toEqual([])
  })

  it('lists the names `preload` holds, and none when it holds something that is no list', () => {
    expect(givenAtOnce({ preload: ['draft-message', 4] })).toEqual(['draft-message'])
    expect(givenAtOnce({ preload: 'draft-message' })).toEqual([])
    expect(givenAtOnce({})).toEqual([])
  })
})

describe('withGivenKept', () => {
  it('takes a name that is no longer among the skills out of `preload`', () => {
    expect(withGivenKept({ skills: ['policy'], preload: ['draft-message', 'policy'] })).toEqual({ skills: ['policy'], preload: ['policy'] })
  })

  it('takes the key out when nothing is left, never storing an empty list', () => {
    expect(withGivenKept({ skills: ['policy'], preload: ['draft-message'] })).toEqual({ skills: ['policy'] })
    expect(withGivenKept({ preload: ['draft-message'], max_steps: 2 })).toEqual({ max_steps: 2 })
  })

  it('leaves the config as it is when nothing is taken out, the same object', () => {
    const config = { skills: ['policy'], preload: ['policy'] }

    expect(withGivenKept(config)).toBe(config)
    expect(withGivenKept({ skills: ['policy'] })).toEqual({ skills: ['policy'] })
    const empty = { preload: [] }
    expect(withGivenKept(empty)).toBe(empty)
  })

  it('leaves a `preload` that is no list for the person to see', () => {
    const config = { skills: [], preload: 'draft-message' }

    expect(withGivenKept(config)).toBe(config)
  })

  it('drops an item that is no name along with the names that are gone', () => {
    expect(withGivenKept({ skills: ['a'], preload: ['a', 7] })).toEqual({ skills: ['a'], preload: ['a'] })
  })
})

describe('a name stored under "Given at once" that is not ticked above', () => {
  it('is said to be not ticked above', () => {
    const offer = [{ value: 'a', label: 'a' }]

    expect(namesRows(['a', 'z'], offer, undefined, 'not ticked above')).toEqual([
      { value: 'a', label: 'a', ticked: true },
      { value: 'z', label: 'z (not ticked above)', ticked: true },
    ])
    expect(labelParts({ value: 'z', label: 'z (not ticked above)' })).toEqual({ name: 'z', aside: '(not ticked above)' })
  })
})

describe('the order of the skills given at once', () => {
  const options = [
    { value: 'a', label: 'a' },
    { value: 'b', label: 'b' },
  ]

  it('writes `preload` in the order `skills` holds the names, whatever the order the ticks were made in', () => {
    const first = nextNames(undefined, 'a', true)
    const both = nextNames(first, 'b', true)

    expect(withGivenInOrder({ skills: ['b', 'a'], preload: both })).toEqual({ skills: ['b', 'a'], preload: ['b', 'a'] })
  })

  it('leaves the same object when it is in order, and a `preload` that is no list as it is', () => {
    const config = { skills: ['b', 'a'], preload: ['b', 'a'] }
    const odd = { skills: ['a'], preload: 'a' }

    expect(withGivenInOrder(config)).toBe(config)
    expect(withGivenInOrder(odd)).toBe(odd)
    expect(withGivenInOrder({ skills: ['a'] })).toEqual({ skills: ['a'] })
  })

  it('keeps a name that is not among the skills after the others, in its place among themselves', () => {
    expect(withGivenInOrder({ skills: ['b', 'a'], preload: ['z', 'a', 'y', 'b'] })).toEqual({ skills: ['b', 'a'], preload: ['b', 'a', 'z', 'y'] })
  })

  it('offers the skills ticked in the order the list of Skills shows them: the options, then a name that is none of them', () => {
    expect(givenOffer({ skills: ['b', 'a'] }, options)).toEqual(options)
    expect(givenOffer({ skills: ['x', 'b', 'a', 'a', 3] }, options)).toEqual([...options, { value: 'x', label: 'x' }])
    expect(givenOffer({}, options)).toEqual([])
    expect(givenOffer({ skills: ['b'] }, options)).toEqual([{ value: 'b', label: 'b' }])
  })
})

describe('saysNoSettings', () => {
  const node = (trigger: boolean | null, config: Record<string, unknown>): GraphNode => ({ id: 'start', type: 'trigger.chat', known: true, trigger, calls_model: false, ports: ['out'], config })

  it('is true for a trigger with no form and no settings, whether they arrive as {} or []', () => {
    // Fails without: saysNoSettings() in values.ts.
    expect(saysNoSettings(node(true, {}), [], null)).toBe(true)
    expect(saysNoSettings(node(true, [] as unknown as Record<string, unknown>), [], null)).toBe(true)
  })

  it('is false for a trigger that holds a setting, a type with a form, and a type that is no trigger or not known here', () => {
    // Fails without: the `empty(node.config)` and `node.trigger === true` conditions of saysNoSettings().
    expect(saysNoSettings(node(true, { a: 1 }), [], {})).toBe(false)
    expect(saysNoSettings(node(true, {}), [{ key: 'a', label: 'A', kind: 'text' }], {})).toBe(false)
    expect(saysNoSettings(node(false, {}), [], {})).toBe(false)
    expect(saysNoSettings(node(null, {}), [], {})).toBe(false)
  })

  it('is false for a trigger emptied of settings that the version shown holds, and true where it holds none', () => {
    // Fails without: the stored config asked in saysNoSettings() of values.ts.
    expect(saysNoSettings(node(true, {}), [], { path: 'hook' })).toBe(false)
    expect(saysNoSettings(node(true, {}), [], {})).toBe(true)
    expect(saysNoSettings(node(true, {}), [], [] as unknown as Record<string, unknown>)).toBe(true)
    expect(saysNoSettings(node(true, {}), [], null)).toBe(true)
  })
})

const opus: ModelEffort = { model: 'claude-opus-5-5', provider: 'anthropic', path: ['output_config', 'effort'], values: ['low', 'medium', 'high'] }
const gpt: ModelEffort = { model: 'gpt-x', provider: 'openai', path: ['reasoning', 'effort'], values: ['low', 'high'] }
const modelForm: Field[] = [
  { key: 'model', label: 'Model', kind: 'choice', options: 'models' },
  { key: 'provider', label: 'Provider', kind: 'text' },
]
const HELD = ['options', 'output_config', 'effort']
/** A node as a host may store it. */
const stored = { model: 'claude-opus-5-5', instructions: 'Answer.', options: { output_config: { effort: 'high' } } }

describe('effortChoice', () => {
  it('is the chosen model\'s entry when the form chooses a model and leaves options out', () => {
    // Fails without: effortChoice() in values.ts.
    expect(effortChoice(modelForm, { model: 'claude-opus-5-5' }, [gpt, opus])).toBe(opus)
    expect(effortChoice(modelForm, { model: 'claude-opus-5-5', provider: '' }, [opus])).toBe(opus)
    expect(effortChoice(modelForm, { ...stored, provider: 'anthropic' }, [opus])).toBe(opus)
  })

  it('reads an options or an output_config stored as [] as the empty object PHP sent', () => {
    // Fails without: an empty list taken as an object on the path in effortChoice().
    expect(effortChoice(modelForm, { model: 'claude-opus-5-5', options: [] }, [opus])).toBe(opus)
    expect(effortChoice(modelForm, { model: 'claude-opus-5-5', options: { output_config: [] } }, [opus])).toBe(opus)
  })

  it('is none without a model choice, with a field of options, for a model with no entry, and with no list', () => {
    // Fails without: the form's conditions of effortChoice().
    expect(effortChoice([{ key: 'model', label: 'Model', kind: 'text' }], stored, [opus])).toBeNull()
    expect(effortChoice([...modelForm, { key: 'options', label: 'Options', kind: 'json' }], stored, [opus])).toBeNull()
    expect(effortChoice(modelForm, { ...stored, model: 'claude-haiku-4-5' }, [opus])).toBeNull()
    expect(effortChoice(modelForm, { instructions: 'Answer.' }, [opus])).toBeNull()
    expect(effortChoice(modelForm, stored, undefined)).toBeNull()
  })

  it('is none when the node names another provider than the entry\'s', () => {
    // Fails without: the provider's condition of effortChoice().
    expect(effortChoice(modelForm, { ...stored, provider: 'openai' }, [opus])).toBeNull()
    expect(effortChoice(modelForm, { ...stored, provider: 5 }, [opus])).toBeNull()
  })

  it('is none when the value is no string or a parent on the path is no object', () => {
    // Fails without: the path's conditions of effortChoice().
    expect(effortChoice(modelForm, { model: 'claude-opus-5-5', options: { output_config: { effort: 3 } } }, [opus])).toBeNull()
    expect(effortChoice(modelForm, { model: 'claude-opus-5-5', options: { output_config: 'high' } }, [opus])).toBeNull()
    expect(effortChoice(modelForm, { model: 'claude-opus-5-5', options: { output_config: ['high'] } }, [opus])).toBeNull()
    expect(effortChoice(modelForm, { model: 'claude-opus-5-5', options: 'x' }, [opus])).toBeNull()
  })
})

describe('valueAt and withValueAt', () => {
  it('reads the value at the path, and nothing where a parent is absent', () => {
    // Fails without: valueAt() in values.ts.
    expect(valueAt(stored, HELD)).toBe('high')
    expect(valueAt({ model: 'm' }, HELD)).toBeUndefined()
    expect(valueAt({ options: [] }, HELD)).toBeUndefined()
  })

  it('writes the value, making the parents it needs, and keeps the keys beside it', () => {
    // Fails without: withValueAt() in values.ts.
    expect(withValueAt({ model: 'm', options: { thinking: { type: 'enabled' } } }, HELD, 'high', null)).toEqual({ model: 'm', options: { thinking: { type: 'enabled' }, output_config: { effort: 'high' } } })
    expect(withValueAt({ model: 'm', options: [] }, HELD, 'low', null)).toEqual({ model: 'm', options: { output_config: { effort: 'low' } } })
    expect(withValueAt({ model: 'm' }, ['options', 'reasoning', 'effort'], 'low', null)).toEqual({ model: 'm', options: { reasoning: { effort: 'low' } } })
  })

  it('"Not set" takes the key out and each parent it leaves empty, and nothing beside it', () => {
    // Fails without: withoutAt() pruning the parents the removal emptied.
    expect(withValueAt(stored, HELD, undefined, null)).toEqual({ model: 'claude-opus-5-5', instructions: 'Answer.' })
    expect(withValueAt({ model: 'm', options: { thinking: {}, output_config: { effort: 'high' } } }, HELD, undefined, null)).toEqual({ model: 'm', options: { thinking: {} } })
    expect(withValueAt({ model: 'm', options: { output_config: { effort: 'high', other: 1 } } }, HELD, undefined, null)).toEqual({ model: 'm', options: { output_config: { other: 1 } } })
  })

  it('"Not set" gives back a parent the stored version holds empty, as an emptied field does', () => {
    // Fails without: the `was` arm of withValueAt() (the rule of withField, values.ts:376-378).
    const edited = { model: 'm', options: { output_config: { effort: 'high' } } }
    expect(withValueAt(edited, HELD, undefined, { model: 'm', options: { output_config: [] } })).toEqual({ model: 'm', options: { output_config: [] } })
    expect(withValueAt(edited, HELD, undefined, { model: 'm', options: [] })).toEqual({ model: 'm', options: [] })
  })

  it('"Not set" on a parent the stored version holds as an empty object leaves it an empty object', () => {
    // A pin: the stored version may hold the parent as {} as well as [] (PHP sends [], a host's own JSON may send {}).
    const was = { model: 'claude-opus-5-5', options: { output_config: {} } }
    const config = { model: 'claude-opus-5-5', options: { output_config: { effort: 'high' } } }
    const result = withValueAt(config, HELD, undefined, was)
    expect(sameConfig(result, was)).toBe(true)
    expect(valueAt(result, ['options', 'output_config'])).toEqual({})
  })

  it('a stored effort written back as it is, or set again after Not set, is the stored config', () => {
    // Fails without: the `return setAt(config, path, value)` line of withValueAt() in values.ts. A host's stored nodes may hold options.output_config.effort; choosing what they hold is no edit, so no version is made.
    expect(sameConfig(withValueAt(stored, HELD, 'high', stored), stored)).toBe(true)
    expect(sameConfig(withValueAt(withValueAt(stored, HELD, undefined, stored), HELD, 'high', stored), stored)).toBe(true)
  })
})

describe('the held key and Other settings', () => {
  it('leaves the held key out of Other settings, and what they send back keeps it', () => {
    // Fails without: the `held` argument of otherSettings() and withOthers().
    expect(otherSettings(stored, modelForm, HELD)).toEqual({ instructions: 'Answer.' })
    expect(sameConfig(withOthers(stored, modelForm, otherSettings(stored, modelForm, HELD), HELD), stored)).toBe(true)
    expect(withOthers(stored, modelForm, { options: { thinking: { type: 'enabled' } } }, HELD)).toEqual({ model: 'claude-opus-5-5', options: { thinking: { type: 'enabled' }, output_config: { effort: 'high' } } })
  })

  it('lets Other settings that replace a parent with what is no object take the effort with it', () => {
    // Fails without: the parents' condition of withOthers() (writing through 5 would throw or make an object of it).
    expect(withOthers(stored, modelForm, { options: 5 }, HELD)).toEqual({ model: 'claude-opus-5-5', options: 5 })
  })

  it('refuses the held key typed into Other settings, in the words of its path, and only while it is held', () => {
    // Fails without: the held path's arm of refuseOthers().
    expect(refuseOthers({ options: { output_config: { effort: 'low' } } }, modelForm, HELD)).toBe('options › output_config › effort has a field of its own above.')
    expect(refuseOthers({ options: { output_config: { other: 1 } } }, modelForm, HELD)).toBeNull()
    expect(refuseOthers({ options: { output_config: { effort: 'low' } } }, modelForm)).toBeNull()
  })

  it('shows the key in Other settings again once the model takes no effort, and keeps the value', () => {
    // Fails without: the `entry.model === model` condition of effortChoice() in values.ts. A changed model keeps the value; without a choice nothing is held.
    const changed = { ...stored, model: 'claude-haiku-4-5' }
    expect(effortChoice(modelForm, changed, [opus])).toBeNull()
    expect(otherSettings(changed, modelForm, null)).toEqual({ instructions: 'Answer.', options: { output_config: { effort: 'high' } } })
  })
})

describe('effortOptions and effortHelp', () => {
  it('offers Not given, then the catalog\'s values in order', () => {
    // Fails without: effortOptions() in values.ts, its none said as Not given.
    expect(effortOptions(opus, undefined)).toEqual([
      { value: '', label: 'Not given' },
      { value: 'low', label: 'low' },
      { value: 'medium', label: 'medium' },
      { value: 'high', label: 'high' },
    ])
  })

  it('keeps a stored value the catalog does not list, with its note', () => {
    // Fails without: the stored value's option of effortOptions().
    expect(effortOptions(opus, 'max').at(-1)).toEqual({ value: 'max', label: 'max (not in the catalog for this model)' })
    expect(effortOptions(opus, 'high')).toHaveLength(4)
  })

  it('says where the value is stored, by the provider\'s path', () => {
    // Fails without: effortHelp() in values.ts.
    expect(effortHelp(opus)).toBe("How much the model reasons before it answers; the provider's default when not set. Stored as options.output_config.effort.")
    expect(effortHelp(gpt)).toBe("How much the model reasons before it answers; the provider's default when not set. Stored as options.reasoning.effort.")
  })
})

describe('alsoStored', () => {
  const MODEL_FORM: Field[] = [field('prompt', 'long_text'), { key: 'model', label: 'Model', kind: 'choice', options: 'models' }, { key: 'provider', label: 'Provider', kind: 'choice', options: 'providers' }]
  const detail = (model: string, temperature: number | null, bySdk = false) => ({ model, provider: bySdk ? 'anthropic' : 'openai', temperature, by_sdk: bySdk, off: false })
  const models: Pick<Registry, 'model_efforts' | 'model_settings' | 'model_details' | 'guard_details'> = {
    model_efforts: [{ model: 'gpt-5.2', provider: 'openai', path: ['reasoning', 'effort'], values: ['low', 'high'] }],
    model_settings: [{ key: 'top', label: 'Top', kind: 'number', path: ['foo', 'top'], models: ['gpt-5.2'] }],
    model_details: [detail('gpt-5.2', 2), detail('gpt-5-mini', null), detail('gpt-4o', 1), detail('claude-haiku-4-5', 1, true)],
    guard_details: [
      { name: 'withhold', requires: ['pattern', 'fallback', 'level'], fields: [{ key: 'pattern', label: 'Pattern', kind: 'pattern' }, { key: 'fallback', label: 'Fallback', kind: 'long_text' }], validates: true },
      { name: 'echo', requires: [], fields: [{ key: 'text', label: 'Guarded text', kind: 'text' }], validates: false },
    ],
  }
  const paths = (entries: { path: string[] }[]): string[] => entries.map((entry) => entry.path.join(' › '))

  // Fails without: a type of an application left to its own box, so the list is asked only of the package's types.
  it("asks nothing of an application's type", () => {
    expect(alsoStored({ note: 1 }, [], models, 'acme.note')).toBeNull()
  })

  // Fails without: the two keys of a failed step counted as drawn where no group draws them, as for a case set's judge.
  it('lists a key of a failed step that no field of the form given holds', () => {
    expect(paths(alsoStored({ on_failure: 'error' }, [], models, 'judge')!.node)).toEqual(['on_failure'])
  })

  // Fails without: the keys no field covers listed in the config's order, and a field's key left to its field.
  it('lists the keys of the node no field describes, in their order', () => {
    const also = alsoStored({ zeta: 1, prompt: 'Hi', alpha: [2] }, MODEL_FORM, models, 'agent')!

    expect(also.node).toEqual([{ path: ['zeta'], value: 1 }, { path: ['alpha'], value: [2] }])
    expect(also.options).toEqual([])
  })

  // Fails without: the keys of `options` no effort and no named setting of the model covers, each by its whole path.
  it("lists the keys of the model's options no field of the block draws", () => {
    const options = { reasoning: { effort: 'low' }, thinking: { type: 'enabled' }, foo: { bar: 1, top: 2 } }
    const also = alsoStored({ model: 'gpt-5.2', options }, MODEL_FORM, models, 'agent')!

    expect(also.options).toEqual([{ path: ['options', 'thinking'], value: { type: 'enabled' } }, { path: ['options', 'foo', 'bar'], value: 1 }])
    expect(also.node).toEqual([])
  })

  // Fails without: every key of `options` listed where no model is chosen, as the block then draws none of them.
  it('lists every key of the options where no model is chosen', () => {
    expect(paths(alsoStored({ options: { reasoning: { effort: 'low' } } }, MODEL_FORM, models, 'agent')!.options)).toEqual(['options › reasoning'])
  })

  // Fails without: an empty list taken as the empty object it stands for, as the block writes into it.
  it('lists nothing of an options that is an empty list', () => {
    const also = alsoStored({ model: 'gpt-5.2', options: [] }, MODEL_FORM, models, 'agent')!

    expect([...also.node, ...also.options]).toEqual([])
  })

  // Fails without: an `options` that is no object listed whole, where the block can draw none of it.
  it.each([['high'], [[1]]])('lists an options of %j whole, as a key of the node', (options) => {
    const also = alsoStored({ model: 'gpt-5.2', options }, MODEL_FORM, models, 'agent')!

    expect(also.node).toEqual([{ path: ['options'], value: options }])
    expect(also.options).toEqual([])
  })

  // Fails without: a stored temperature the call does not send listed with the sentence of its reason.
  it.each([
    ['gpt-5-mini', 0.7, 'gpt-5-mini takes no temperature, so it is not sent.'],
    ['gpt-4o', 1.4, 'gpt-4o takes a temperature up to 1, so 1.4 is not sent.'],
    ['gpt-4o', '0.7', 'This is not a number, so it is not sent.'],
    ['claude-3-opus', 0.7, 'claude-3-opus is not among the models of Settings, so whether it is sent is not known here.'],
  ])('lists a temperature on %s of %j with why it is not sent', (model, temperature, why) => {
    const also = alsoStored({ model, temperature }, MODEL_FORM, models, 'classify')!

    expect(also.temperature).toEqual([{ path: ['temperature'], value: temperature, why }])
    expect(also.node).toEqual([])
  })

  // Fails without: a temperature the field draws (sent, or held back beside a thinking that is on) left to the field.
  it.each([
    [{ model: 'gpt-4o', temperature: 0.7 }],
    [{ model: 'claude-haiku-4-5', temperature: 0.7, options: { thinking: { type: 'enabled', budget_tokens: 2000 } } }],
  ])('lists no temperature the field draws: %j', (config) => {
    const also = alsoStored(config, MODEL_FORM, models, 'judge')!

    expect(also.temperature).toEqual([])
    expect(also.node).toEqual([])
  })

  // Fails without: no model chosen asked before what the temperature holds, so it is listed with its sentence whatever it is.
  it.each([[0.7], ['0.7']])('lists a temperature of %j with no model chosen, with its sentence', (temperature) => {
    expect(alsoStored({ temperature, options: { thinking: { type: 'enabled' } } }, MODEL_FORM, models, 'agent')!.temperature).toEqual([
      { path: ['temperature'], value: temperature, why: 'No model is chosen, so it is not sent.' },
    ])
  })

  // Fails without: a model Settings does not hold asked before what the temperature holds.
  it('says of a text on a model Settings does not hold that whether it is sent is not known', () => {
    expect(alsoStored({ model: 'claude-3-opus', temperature: '0.7' }, MODEL_FORM, models, 'agent')!.temperature[0]!.why).toBe('claude-3-opus is not among the models of Settings, so whether it is sent is not known here.')
  })

  // Fails without: the temperature read only on the types that take one, so on another it is a key nobody describes.
  it('lists a temperature on another type as a key of the node', () => {
    const also = alsoStored({ temperature: 0.7 }, [field('cases', 'cases')], models, 'condition')!

    expect(also.temperature).toEqual([])
    expect(also.node).toEqual([{ path: ['temperature'], value: 0.7 }])
  })

  // Fails without: a guard that says fields leaving a key it neither draws nor requires to the list, and a required one to its row.
  it("lists a guard's key no field names and the guard does not require", () => {
    const also = alsoStored({ use: 'withhold', pattern: '/a/', note: 1, level: 2 }, [field('use', 'choice'), field('text', 'long_text')], models, 'guard')!

    expect(paths(also.node)).toEqual(['note'])
  })

  // Fails without: a guard that says no fields drawing each other key as its option row, and one the registry lacks listing them.
  it("lists nothing of a guard that says no fields, and every other key of a guard the registry lacks", () => {
    const form = [field('use', 'choice'), field('text', 'long_text')]

    expect(alsoStored({ use: 'echo', text: 'Hi', tone: 'calm' }, form, models, 'guard')!.node).toEqual([])
    expect(paths(alsoStored({ use: 'gone', pattern: '/a/' }, form, models, 'guard')!.node)).toEqual(['pattern'])
  })
})

describe('fieldsOfNode', () => {
  const GUARD_FORM: Field[] = [field('use', 'choice'), field('text', 'long_text')]
  const routeTo: Field[] = [field('to', 'node'), { key: 'settings', label: 'Settings', kind: 'group', fields: [field('reviewer', 'node')] }]
  const registry: Registry = {
    nodes: [
      { type: 'guard', trigger: false, calls_model: false, form: GUARD_FORM },
      { type: 'app.router', trigger: false, calls_model: false, form: [field('to', 'text')] },
    ],
    tools: [],
    guards: ['route_to', 'echo'],
    histories: [],
    sources: [],
    models: [],
    default_model: null,
    skills: [],
    tool_details: [],
    guard_details: [
      { name: 'route_to', requires: [], fields: routeTo, validates: false },
      { name: 'echo', requires: [], fields: [field('text', 'text'), field('to', 'node')], validates: false },
    ],
  }

  // Fails without: a guard node's form joined with the fields of the guard its `use` names, after the type's own.
  it('is the form of a guard node and the fields of the guard it uses', () => {
    expect(fieldsOfNode(registry, 'guard', { use: 'route_to' })).toEqual([...GUARD_FORM, ...routeTo])
  })

  // Fails without: the guard's fields given through guardFields(), so one keyed as the node's own is left to the node's field.
  it("leaves out a guard's field keyed as one of the node's own", () => {
    expect(fieldsOfNode(registry, 'guard', { use: 'echo' })).toEqual([...GUARD_FORM, field('to', 'node')])
  })

  it.each([
    // Fails without: a guard the registry does not describe answered with the type form, as GuardOptions draws none.
    ['a guard the registry lacks', 'guard', { use: 'gone' }],
    // Fails without: the join asked only of a node of the type guard.
    ['a node of another type', 'app.router', { use: 'route_to' }],
  ])('is the type form alone for %s', (_case, type, config) => {
    expect(fieldsOfNode(registry, type, config)).toEqual(fieldsOf(registry, type))
  })
})
