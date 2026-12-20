import { describe, expect, it } from 'vitest'
import { reread } from './readers'

const sortToRank = new Map([['sort', 'rank']])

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

  it("rewrites a judge's feedback_for and a node's own state read in a text", () => {
    // Fails without: `feedback_for` and the state keys given the new id.
    const config = { feedback_for: 'sort', rubric: 'Last time: {{ feedback.sort.reason }}, {{ visits.sort }}' }

    expect(reread(config, sortToRank)).toEqual({ config: { feedback_for: 'rank', rubric: 'Last time: {{ feedback.rank.reason }}, {{ visits.rank }}' }, changed: 2 })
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
})
