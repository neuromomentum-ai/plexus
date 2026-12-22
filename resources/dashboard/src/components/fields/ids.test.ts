import { describe, expect, it } from 'vitest'
import { ariaDescribedBy, ariaInvalid, faultAria, pathId, rowControlId } from './ids'

describe('pathId', () => {
  // Fails without: a dotted path keeps its dots, which an id selector reads as classes.
  it('puts the form id before the path, with every dot a dash', () => {
    expect(pathId('f1', 'groups.0.name')).toBe('f1-groups-0-name')
    expect(pathId('f1', 'name')).toBe('f1-name')
  })
})

describe('ariaDescribedBy', () => {
  // Fails without: empty ids leave stray spaces, or no id at all gives an empty attribute instead of none.
  it('joins the ids that are set with one space, and gives undefined when none is', () => {
    expect(ariaDescribedBy('a-help', '', null, undefined, 'a-error')).toBe('a-help a-error')
    expect(ariaDescribedBy('', null, undefined)).toBeUndefined()
    expect(ariaDescribedBy()).toBeUndefined()
  })
})

describe('ariaInvalid', () => {
  // Fails without: a control with sentences under it is not marked invalid, or one with none is.
  it('is true while there are sentences, else undefined', () => {
    expect(ariaInvalid(['Too long.'])).toBe('true')
    expect(ariaInvalid([])).toBeUndefined()
  })
})

describe('faultAria', () => {
  const errors: Record<string, string[]> = { name: ['Taken.'] }
  const { errorId, invalid, described } = faultAria(
    (path) => `f-${path}`,
    (path) => errors[path] ?? [],
  )

  // Fails without: a control is described by an error id that no sentence carries, or not by one that does.
  it('names the error id by the control id, and describes a control by its help and its error only while it has one', () => {
    expect(errorId('name')).toBe('f-name-error')
    expect(invalid('name')).toBe('true')
    expect(invalid('id')).toBeUndefined()
    expect(described('name', 'f-name-help')).toBe('f-name-help f-name-error')
    expect(described('id', 'f-id-help')).toBe('f-id-help')
    expect(described('id')).toBeUndefined()
  })
})

describe('rowControlId', () => {
  // Fails without: two rows of one field, or two parts of one row, share an id.
  it('names a part of a row by the field id, the row key and the part', () => {
    expect(rowControlId('f-rows', 3, 'name')).toBe('f-rows-3-name')
  })
})
