import { describe, expect, it } from 'vitest'
import type { Field } from '../../types'
import { arranged, type Arranged } from './sections'

const field = (key: string, section?: string): Field => ({
  key,
  label: key,
  kind: 'text',
  ...(section === undefined ? {} : { section }),
})
const section = (name: string) => ({ name, title: name, says: `What ${name} holds.` })
/** The name of each group with the keys of its fields. */
const keysOf = ({ groups }: Arranged) => groups.map((group) => [group.section.name, group.fields.map((one) => one.key)])

describe('a form arranged by its groups', () => {
  // Fails without: a field whose section names no group standing open, in the form's order.
  it('leaves a field of an unknown group open and loses none', () => {
    const form = [field('a'), field('b', 'gone'), field('c', 'mark'), field('d')]

    const laid = arranged(form, [section('mark')])

    expect(laid.open.map((one) => one.key)).toEqual(['a', 'b', 'd'])
    expect(keysOf(laid)).toEqual([['mark', ['c']]])
  })

  // Fails without: the groups in the order they are named, their fields in the form's, and none that holds no field.
  it('keeps the order of the groups and leaves out one with no field', () => {
    const form = [field('a', 'late'), field('b', 'early'), field('c', 'late')]
    const laid = arranged(form, [section('early'), section('bare'), section('late')])

    expect(keysOf(laid)).toEqual([['early', ['b']], ['late', ['a', 'c']]])
  })

  // Fails without: the first of two groups of one name kept alone, so that a field stands once.
  it('keeps the first of two groups of one name', () => {
    const again = { ...section('mark'), title: 'The mark again' }
    const laid = arranged([field('a', 'mark')], [section('mark'), again])

    expect(laid.groups).toEqual([{ section: section('mark'), fields: [field('a', 'mark')] }])
  })
})
