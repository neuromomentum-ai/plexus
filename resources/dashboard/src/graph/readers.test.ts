import { describe, expect, it } from 'vitest'
import type { Field } from '../types'
import { reread } from './readers'

const sortToRank = new Map([['sort', 'rank']])

const field = (key: string, kind: Field['kind']): Field => ({ key, label: key, kind })

const judgeForm: Field[] = [field('feedback_for', 'node'), field('rubric', 'long_text')]

const subflowForm: Field[] = [field('flow', 'choice'), field('input', 'given')]

describe('reread', () => {
  it('rewrites each placeholder that reads the node, and no other byte', () => {
    // Fails without: the placeholders of a text given the new id.
    const config = { prompt: 'A {{ nodes.sort.text }} B {{nodes.sort}} C {{ nodes.sorted.text }}', model: 'm' }

    expect(reread(config, sortToRank)).toEqual({ config: { prompt: 'A {{ nodes.rank.text }} B {{nodes.rank}} C {{ nodes.sorted.text }}', model: 'm' }, changed: 1 })
  })

  it('keeps each placeholder its own spaces and line breaks, so a node renamed and renamed back gives the very text', () => {
    // Fails without: only the path's span written anew inside a placeholder.
    const config = { prompt: 'A {{nodes.sort.text}} B {{\n  nodes.sort.text\n}} C {{  nodes.sort  }}' }
    const there = reread(config, sortToRank).config

    expect(there).toEqual({ prompt: 'A {{nodes.rank.text}} B {{\n  nodes.rank.text\n}} C {{  nodes.rank  }}' })
    expect(reread(there, new Map([['rank', 'sort']])).config).toEqual(config)
  })

  it("counts a tool's arguments that read the node twice as one setting", () => {
    // Fails without: the strings nested in a setting walked.
    const config = { tool: 'search', arguments: { query: '{{ nodes.sort.text }}', limit: '{{ nodes.sort.structured.limit }}', page: '1' } }

    expect(reread(config, sortToRank)).toEqual({
      config: { tool: 'search', arguments: { query: '{{ nodes.rank.text }}', limit: '{{ nodes.rank.structured.limit }}', page: '1' } },
      changed: 1,
    })
  })

  it("rewrites the values a tool's arguments choose, in a group too, and no fixed value", () => {
    // Fails without: a tool's arguments read as the entries they may be.
    const at = (id: string) => ({ tool: 'search', arguments: { query: `{{ nodes.${id}.text }}`, tags: { path: `nodes.${id}.tags` }, placed: { fields: { from: { path: `nodes.${id}.from` }, to: `{{ nodes.${id}.to }}` } }, names: { value: ['{{ nodes.sort.text }}'] } } })

    expect(reread(at('sort'), sortToRank, [{ key: 'arguments', label: 'Arguments', kind: 'arguments' }])).toEqual({ config: at('rank'), changed: 1 })
  })

  it("rewrites a condition's bare case path, in a list and in a keyed map, and leaves the map a map", () => {
    // Fails without: a case's `path` read as a path.
    const listed = { cases: [{ port: 'calm', path: 'nodes.sort.structured.tone', equals: 'calm' }, { port: 'x', path: 'input.tone', equals: 'x' }] }
    const keyed = { cases: { calm: { path: 'nodes.sort.structured.tone', equals: 'calm' } } }

    expect(reread(listed, sortToRank)).toEqual({
      config: { cases: [{ port: 'calm', path: 'nodes.rank.structured.tone', equals: 'calm' }, { port: 'x', path: 'input.tone', equals: 'x' }] },
      changed: 1,
    })
    expect(reread(keyed, sortToRank)).toEqual({ config: { cases: { calm: { path: 'nodes.rank.structured.tone', equals: 'calm' } } }, changed: 1 })
  })

  it("rewrites a case's path alone, and no compared value of a case or a trigger's condition", () => {
    // Fails without: a case's and a trigger's compared values, which the engine compares as they are, left unread.
    const named = { cases: [{ port: 'same', path: 'nodes.sort.label', equals: '{{ nodes.sort.label }}' }] }
    const other = { cases: [{ port: 'one', path: 'input.x', in: ['{{ nodes.sort.label }}'] }] }
    const when = { record: 'order', when: [{ field: 'note', equals: '{{ nodes.sort.text }}' }, { field: 'tag', in: ['{{ nodes.sort }}'] }] }

    expect(reread(named, sortToRank)).toEqual({ config: { cases: [{ port: 'same', path: 'nodes.rank.label', equals: '{{ nodes.sort.label }}' }] }, changed: 1 })
    expect(reread(other, sortToRank)).toEqual({ config: other, changed: 0 })
    expect(reread(when, sortToRank)).toEqual({ config: when, changed: 0 })
  })

  it("rewrites a judge's feedback_for, which its form names as a node, and a node's own state read in a text", () => {
    // Fails without: a top-level field of the kind node given the new id in reread().
    const config = { feedback_for: 'sort', rubric: 'Last time: {{ feedback.sort.reason }}, {{ visits.sort }}' }

    expect(reread(config, sortToRank, judgeForm)).toEqual({ config: { feedback_for: 'rank', rubric: 'Last time: {{ feedback.rank.reason }}, {{ visits.rank }}' }, changed: 2 })
  })

  it('moves no setting by its key without a form, and still rewrites what a text reads', () => {
    // Fails without: a setting moved by its key only where the form names it as a node.
    const config = { feedback_for: 'sort', rubric: '{{ feedback.sort.reason }}' }

    expect(reread(config, sortToRank)).toEqual({ config: { feedback_for: 'sort', rubric: '{{ feedback.rank.reason }}' }, changed: 1 })
  })

  it('moves a field of the kind node at the top, in a group and in each row, and leaves what names no moved node', () => {
    // Fails without: the fields of a group and of each row of rows read by their kind in reread().
    const form: Field[] = [
      field('next', 'node'),
      { ...field('route', 'group'), fields: [field('to', 'node'), field('note', 'text')] },
      { ...field('steps', 'rows'), fields: [field('at', 'node')] },
    ]
    const config = { next: 'sort', route: { note: 'sort', to: 'sort' }, steps: [{ at: 'sort' }, { at: 'other' }, 'sort', { at: 3 }], model: 'sort' }

    expect(reread(config, sortToRank, form)).toEqual({
      config: { next: 'rank', route: { note: 'sort', to: 'rank' }, steps: [{ at: 'rank' }, { at: 'other' }, 'sort', { at: 3 }], model: 'sort' },
      changed: 3,
    })
    expect(Object.keys(reread(config, sortToRank, form).config.route as object)).toEqual(['note', 'to'])
  })

  it('leaves rows that are no list as they are', () => {
    // Fails without: rows read only where they are a list, in reread().
    const form: Field[] = [{ ...field('steps', 'rows'), fields: [field('at', 'node')] }]
    const config = { steps: { at: 'sort' } }

    expect(reread(config, sortToRank, form).config).toBe(config)
  })

  it("leaves a guard's option, which its form does not name, as it is", () => {
    // Fails without: only the keys the form names read by their kind in reread().
    const form: Field[] = [field('use', 'choice'), field('text', 'long_text')]
    const config = { use: 'limit', text: '{{ nodes.sort.text }}', target: 'sort' }

    expect(reread(config, sortToRank, form)).toEqual({ config: { use: 'limit', text: '{{ nodes.rank.text }}', target: 'sort' }, changed: 1 })
  })

  it("follows a renamed node in a sub-flow's input: in a text, in a chosen path and inside a group", () => {
    // Fails without: the bare path of an entry, at any depth, given the new id.
    const input = { note: 'Hi {{ nodes.sort.text }}', order: { path: 'nodes.sort.structured.id' }, notice: { fields: { title: { path: 'nodes.sort.text' }, buyer: { fields: { city: '{{ nodes.sort.city }}', code: { path: 'input.code' } } } } } }

    expect(reread({ flow: 'sort', input }, sortToRank, subflowForm)).toEqual({
      config: { flow: 'sort', input: { note: 'Hi {{ nodes.rank.text }}', order: { path: 'nodes.rank.structured.id' }, notice: { fields: { title: { path: 'nodes.rank.text' }, buyer: { fields: { city: '{{ nodes.rank.city }}', code: { path: 'input.code' } } } } } } },
      changed: 1,
    })
  })

  it("leaves a fixed value of a sub-flow's input as it is, whatever it holds", () => {
    // Fails without: a sub-flow's input read by its entries and not by every text in it.
    const config = { input: { note: { value: '{{ nodes.sort.text }}' }, notice: { fields: { tags: { value: ['{{ nodes.sort.text }}'] } } }, other: { path: 'nodes.sort.text', value: 'nodes.sort.text' } } }

    expect(reread(config, sortToRank, subflowForm).config).toBe(config)
  })

  it.each([['a text', '{{ nodes.sort.text }}'], ['a list', ['{{ nodes.sort.text }}']]])("leaves %s in the place of a sub-flow's input as it is", (_, input) => {
    // Fails without: a kept text, which a box of the input could not send, left as it was typed.
    const config = { input }

    expect(reread(config, sortToRank, subflowForm).config).toBe(config)
  })

  it('answers the same object for a config that reads only other nodes, or names the id in prose', () => {
    // Fails without: the config kept when nothing is rewritten.
    const config = { prompt: 'sort {{ nodes.sorted.text }} {{ input.sort }} {{ not a path }} {{', feedback_for: 'other', cases: [{ path: 'sort' }] }

    expect(reread(config, sortToRank).config).toBe(config)
    expect(reread(config, sortToRank).changed).toBe(0)
  })

  it('gives each id its own new one in one pass, and keeps an id mapped to itself byte for byte', () => {
    // Fails without: one look-up a reading (a rewrite in turn would make lang lang-3), and only a moved placeholder written anew.
    const config = { a: '{{ nodes.lang.text }} {{ nodes.lang-2.text }}', b: '{{nodes.plan}}', c: '{{ nodes.__proto__.text }}' }
    const ids = new Map([['lang', 'lang-2'], ['lang-2', 'lang-3'], ['plan', 'plan']])

    expect(reread(config, ids)).toEqual({ config: { a: '{{ nodes.lang-2.text }} {{ nodes.lang-3.text }}', b: '{{nodes.plan}}', c: '{{ nodes.__proto__.text }}' }, changed: 1 })
  })

  // Fails without: the rows of a shaped setting moved by their entries, a fixed value and a join left as stored.
  it("moves what a Transform's rows read, and no fixed value and no text of a join", () => {
    const values = [
      { name: 'titles', from: { path: 'nodes.sort.items' }, then: [{ join: '{{ nodes.sort }}' }] },
      { name: 'line', from: 'A {{ nodes.sort.text }}' },
      { name: 'pattern', from: { value: '{{ nodes.sort.text }}' } },
    ]

    expect(reread({ values }, sortToRank, [field('values', 'shaped')])).toEqual({
      config: {
        values: [
          { name: 'titles', from: { path: 'nodes.rank.items' }, then: [{ join: '{{ nodes.sort }}' }] },
          { name: 'line', from: 'A {{ nodes.rank.text }}' },
          values[2],
        ],
      },
      changed: 1,
    })
  })

  // Fails without: the bare path of a field that takes one value moved, at the top and in a group.
  it('moves the path of a field that takes one value', () => {
    const form: Field[] = [field('list', 'value'), { ...field('more', 'group'), fields: [field('gives', 'value')] }]
    const config = { list: 'nodes.sort.stories', more: { gives: 'nodes.sort.text' }, note: 'nodes.sort.text' }

    expect(reread(config, sortToRank, form)).toEqual({
      config: { list: 'nodes.rank.stories', more: { gives: 'nodes.rank.text' }, note: 'nodes.sort.text' },
      changed: 2,
    })
  })
})
