import { describe, expect, it } from 'vitest'
import { edgeKey } from '../graph/shape'
import type { Comparison } from '../types'
import {
  apart,
  componentLine,
  documentLine,
  documentsChanged,
  folded,
  formStatus,
  mapLine,
  marked,
  pair,
  readAlike,
  removedLine,
  settingCount,
  settingNote,
  showAll,
  skillLine,
  summary,
} from './changes'
import { edge } from '../graph/testing'

const one = { id: 11, number: 1 }
const two = { id: 12, number: 2 }
const three = { id: 14, number: 3 }
const ONE = { ...one, calls: [] }
const TWO = { ...two, calls: [] }
const versions = [one, two, three]

/** A comparison of version 1 with version 2 in which nothing differs, to change part by part. */
function compared(more: {
  nodes?: Partial<Comparison['nodes']>
  edges?: Partial<Comparison['edges']>
  knowledge?: Partial<Comparison['knowledge']>
  components?: Comparison['components']
  skills?: Comparison['skills']
} = {}): Comparison {
  return {
    from: { id: 11, number: 1, hash: '1a2b3c4d5e' },
    to: { id: 12, number: 2, hash: '2b3c4d5e6f' },
    flow: { slug: 'support', name: 'Support' },
    identical: false,
    same: false,
    nodes: { added: [], removed: [], changed: [], unchanged: 48, ...more.nodes },
    edges: { added: [], removed: [], unchanged: 64, ...more.edges },
    knowledge: { added: [], removed: [], changed: [], unchanged: 3, ...more.knowledge },
    components: more.components ?? [],
    skills: more.skills ?? [],
  }
}

const skill = (name: string, change: 'added' | 'removed' | 'changed' = 'added', parts: ('text' | 'tools' | 'description')[] = []) => ({
  name,
  change,
  parts,
  before: null,
  after: null,
})

const node = (id: string, type = 'agent') => ({ id, type })
const changedNode = (id: string, type_was: string | null = null) => ({ id, type: 'agent', type_was, settings: [] })
const nodes = (n: number, make: (id: string) => unknown) => Array.from({ length: n }, (_, i) => make(`n${i}`))

describe('pair', () => {
  it('takes the two versions the address names, by number, in the order it names them', () => {
    expect(pair(versions, { from: '3', to: '1' })).toEqual({ from: three, to: one })
    expect(pair(versions, { from: '1', to: '3' })).toEqual({ from: one, to: three })
  })

  it('compares the newest with the one before it when the address names none', () => {
    expect(pair(versions, {})).toEqual({ from: two, to: three })
  })

  it('finds the newest by number, whatever the order of the list', () => {
    expect(pair([two, three, one], {})).toEqual({ from: two, to: three })
  })

  it('falls back to the newest two when the address names a number the flow lacks', () => {
    expect(pair(versions, { from: '1', to: '9' })).toEqual({ from: two, to: three })
    expect(pair(versions, { from: 'x', to: '1' })).toEqual({ from: two, to: three })
    expect(pair(versions, { from: '01', to: '3' })).toEqual({ from: two, to: three })
  })

  it('falls back to the newest two when the address names one version twice, or only one', () => {
    expect(pair(versions, { from: '2', to: '2' })).toEqual({ from: two, to: three })
    expect(pair(versions, { from: '1' })).toEqual({ from: two, to: three })
  })

  it('reads the last of a repeated name, as the runs page does', () => {
    expect(pair(versions, { from: ['3', '1'], to: '2' })).toEqual({ from: one, to: two })
  })

  it('is null when the flow has one version or none', () => {
    expect(pair([one], { from: '1', to: '1' })).toBeNull()
    expect(pair([], {})).toBeNull()
  })
})

describe('summary', () => {
  it('says the mockup\'s own sentence for one changed node', () => {
    expect(summary(compared({ nodes: { changed: [changedNode('decide')], unchanged: 47 } }))).toEqual([
      'One node changed.',
      'The other 47 nodes, all 64 connections and the documents are the same.',
    ])
  })

  it('says nothing differs, naming both versions, only when the two are one content', () => {
    expect(summary({ ...compared(), same: true, identical: true })).toEqual(['Nothing differs between version 1 and version 2.'])
  })

  it('never says nothing differs when the two are not one content, though nothing it reads differs', () => {
    const sentence = 'Nothing this comparison reads differs, yet version 1 and version 2 are not the same content.'

    expect(summary({ ...compared(), same: true, identical: false })).toEqual([sentence])
    expect(summary({ ...compared(), same: false, identical: false })).toEqual([sentence])
    expect(summary({ ...compared(), same: false, identical: true })).toEqual([sentence])
  })

  it('counts a change of a whole base on both sides as one document changed', () => {
    expect(summary(compared({ knowledge: { changed: [{ base: 'site', document: null }], unchanged: 2 } }))).toEqual([
      'One document changed.',
      'All 48 nodes and all 64 connections are the same.',
    ])
  })

  it('counts the skills that changed as it counts documents, after them', () => {
    expect(summary(compared({ skills: [skill('draft-message', 'changed', ['text'])] }))).toEqual([
      'One skill changed.',
      'All 48 nodes, all 64 connections and the documents are the same.',
    ])
    expect(
      summary(compared({ nodes: { changed: [changedNode('answer')], unchanged: 2 }, edges: { unchanged: 2 }, knowledge: { unchanged: 0 }, skills: [skill('a', 'changed', ['text']), skill('b')] })),
    ).toEqual(['One node changed and 2 skills changed.', 'The other 2 nodes and all 2 connections are the same.'])
    expect(summary(compared({ knowledge: { changed: [{ base: 'site', document: null }] }, skills: [skill('a'), skill('b', 'removed'), skill('c')] }))[0]).toBe(
      'One document changed and 3 skills changed.',
    )
  })

  it('says a skill changed beside components that changed version, never that the graphs and documents alone are the same', () => {
    expect(summary(compared({ skills: [skill('a')], components: [{ name: 'node:classify', was: '2', now: '3' }] }))).toEqual([
      'One skill changed.',
      'All 48 nodes, all 64 connections and the documents are the same.',
      'One component of this application changed version.',
    ])
  })

  it('never says nothing differs when a skill does', () => {
    expect(summary({ ...compared({ skills: [skill('a', 'removed')] }), same: false, identical: false })[0]).toBe('One skill changed.')
    expect(summary({ ...compared(), same: true, identical: true })).toEqual(['Nothing differs between version 1 and version 2.'])
  })

  it('says the graphs and documents are the same when only components differ', () => {
    const single = compared({ components: [{ name: 'node:classify', was: '2', now: '3' }] })
    const both = compared({ components: [{ name: 'node:classify', was: '2', now: '3' }, { name: 'node:tool', was: null, now: '1' }] })

    expect(summary(single)).toEqual(['The graphs and the documents are the same; 1 component of this application changed version.'])
    expect(summary(both)).toEqual(['The graphs and the documents are the same; 2 components of this application changed version.'])
  })

  it('lists the parts in order, the noun on the first of each kind, "and" before the last', () => {
    const sentences = summary(
      compared({
        nodes: { added: [node('a'), node('b')], changed: [changedNode('c')], unchanged: 45 },
        edges: { added: [edge('a', 'out', 'b'), edge('b', 'out', 'c'), edge('c', 'out', 'a')], unchanged: 61 },
      }),
    )

    expect(sentences).toEqual([
      '2 nodes added, 1 changed and 3 connections added.',
      'The other 45 nodes, the other 61 connections and the documents are the same.',
    ])
  })

  it('says only connections differ', () => {
    expect(summary(compared({ edges: { added: [edge('a', 'yes', 'b')], removed: [edge('a', 'no', 'b')], unchanged: 63 } }))).toEqual([
      'One connection added and 1 removed.',
      'All 48 nodes, the other 63 connections and the documents are the same.',
    ])
  })

  it('says only a document differs, and leaves the documents out of what is the same', () => {
    expect(summary(compared({ knowledge: { changed: [{ base: 'site', document: 'Services.txt' }], unchanged: 2 } }))).toEqual([
      'One document changed.',
      'All 48 nodes and all 64 connections are the same.',
    ])
  })

  it('says only components differ with nothing else, as the API marks it not the same', () => {
    expect(summary(compared({ components: [{ name: 'node:classify', was: '2', now: '3' }] }))[0]).toBe(
      'The graphs and the documents are the same; 1 component of this application changed version.',
    )
  })

  it('says everything that differs, in three sentences', () => {
    const sentences = summary(
      compared({
        nodes: { added: [node('a')], removed: [node('b'), node('c')], changed: nodes(3, (id) => changedNode(id)) as never, unchanged: 40 },
        edges: { added: [edge('a', 'out', 'd')], removed: [edge('b', 'out', 'd'), edge('c', 'out', 'd')], unchanged: 60 },
        knowledge: { added: [{ base: 'site', document: 'Prices.txt' }], removed: [{ base: 'old', document: null }], unchanged: 1 },
        components: [
          { name: 'node:classify', was: '2', now: '3' },
          { name: 'node:tool', was: '1', now: null },
        ],
      }),
    )

    expect(sentences).toEqual([
      'One node added, 2 removed, 3 changed, 1 connection added, 2 removed and 2 documents changed.',
      'The other 40 nodes and the other 60 connections are the same.',
      '2 components of this application changed version.',
    ])
  })

  it('writes the first number "One" and keeps a later 1 a figure, with its noun singular', () => {
    expect(summary(compared({ nodes: { removed: [node('a')], changed: [changedNode('b')], unchanged: 46 } }))[0]).toBe('One node removed and 1 changed.')
    expect(summary(compared({ nodes: { added: [node('a'), node('b')] }, edges: { added: [edge('a', 'out', 'b')] } }))[0]).toBe(
      '2 nodes added and 1 connection added.',
    )
    expect(summary(compared({ edges: { removed: [edge('a', 'out', 'b'), edge('b', 'out', 'c')] }, knowledge: { removed: [{ base: 'site', document: 'A.txt' }] } }))[0]).toBe(
      '2 connections removed and 1 document changed.',
    )
  })

  it('says one component in a sentence of its own with "One"', () => {
    const sentences = summary(compared({ nodes: { changed: [changedNode('decide')], unchanged: 47 }, components: [{ name: 'node:classify', was: '2', now: '3' }] }))

    expect(sentences[2]).toBe('One component of this application changed version.')
  })

  it('writes thousands with separators', () => {
    expect(summary(compared({ nodes: { added: nodes(1200, node) as never, unchanged: 3400 } }))).toEqual([
      '1,200 nodes added.',
      'The other 3,400 nodes, all 64 connections and the documents are the same.',
    ])
  })

  it('words one node or connection left the same in the singular', () => {
    expect(summary(compared({ nodes: { changed: [changedNode('a')], unchanged: 1 }, edges: { removed: [edge('a', 'out', 'b')], unchanged: 1 }, knowledge: { unchanged: 0 } }))[1]).toBe(
      'The other node and the other connection are the same.',
    )
    expect(summary(compared({ nodes: { unchanged: 1 }, edges: { added: [edge('a', 'out', 'a')], unchanged: 0 }, knowledge: { unchanged: 0 } }))[1]).toBe(
      'The one node is the same.',
    )
  })

  it('leaves out what has nothing left the same, and the documents of a flow that has none', () => {
    expect(summary(compared({ nodes: { changed: [changedNode('a'), changedNode('b')], unchanged: 0 }, edges: { unchanged: 0 }, knowledge: { unchanged: 0 } }))).toEqual([
'2 nodes changed.'])
  })
})

describe('documentsChanged', () => {
  it('counts each document added, removed and changed', () => {
    expect(
      documentsChanged({
        added: [{ base: 'site', document: 'Prices.txt' }],
        removed: [{ base: 'site', document: 'Old.txt' }],
        changed: [{ base: 'site', document: 'Services.txt' }],
        unchanged: 0,
      }),
    ).toBe(3)
  })

  it('counts a change of a base on both sides as one, beside the documents of it that changed', () => {
    expect(
      documentsChanged({
        added: [{ base: 'site', document: 'Prices.txt' }],
        removed: [],
        changed: [
          { base: 'faq', document: null },
          { base: 'site', document: null },
          { base: 'site', document: 'Services.txt' },
          { base: 'site', document: 'Services.txt' },
        ],
        unchanged: 0,
      }),
    ).toBe(5)
  })

  it('counts a whole base by its documents, and a base with no documents as one', () => {
    expect(
      documentsChanged({
        added: [
          { base: 'faq', document: null },
          { base: 'faq', document: 'A.txt' },
          { base: 'faq', document: 'B.txt' },
        ],
        removed: [{ base: 'empty', document: null }],
        changed: [],
        unchanged: 0,
      }),
    ).toBe(3)
  })
})

describe('settingCount', () => {
  it('counts the settings changed, singular for one', () => {
    expect(settingCount(1)).toBe('1 setting changed')
    expect(settingCount(3)).toBe('3 settings changed')
    expect(settingCount(1500)).toBe('1,500 settings changed')
  })

  it('says only the type changed when no setting did', () => {
    expect(settingCount(0)).toBe('No setting changed: its type did.')
  })
})

describe('marked', () => {
  it('marks the changed and added nodes and the added connections, by the edge key', () => {
    const lit = marked(
      compared({
        nodes: { added: [node('money')], removed: [node('old')], changed: [changedNode('decide')] },
        edges: { added: [edge('route', 'money', 'money')], removed: [edge('route', 'old', 'old')] },
      }),
    )

    expect([...lit.nodes].sort()).toEqual(['decide', 'money'])
    expect([...lit.edges]).toEqual([edgeKey(edge('route', 'money', 'money'))])
  })

  it('marks nothing when only documents differ', () => {
    const lit = marked(compared({ knowledge: { changed: [{ base: 'site', document: 'A.txt' }] } }))

    expect(lit.nodes.size).toBe(0)
    expect(lit.edges.size).toBe(0)
  })
})

describe('the lines of the lists', () => {
  it('says a skill and what happened to it, each part of a change that changed', () => {
    expect(skillLine(skill('draft-message'))).toBe('draft-message: added')
    expect(skillLine(skill('draft-message', 'removed'))).toBe('draft-message: removed')
    expect(skillLine(skill('draft-message', 'changed', ['text']))).toBe('draft-message: its text changed')
    expect(skillLine(skill('draft-message', 'changed', ['tools']))).toBe('draft-message: its tools changed')
    expect(skillLine(skill('draft-message', 'changed', ['description']))).toBe('draft-message: its description changed')
    expect(skillLine(skill('draft-message', 'changed', ['text', 'tools', 'description']))).toBe(
      'draft-message: its text changed, its tools changed, its description changed',
    )
    expect(skillLine(skill('draft-message', 'changed', []))).toBe('draft-message: changed')
  })

  it('says a document, or a whole base, and what happened to it', () => {
    expect(documentLine({ base: 'site', document: 'Prices.txt' }, 'added')).toBe('Prices.txt in site: added')
    expect(documentLine({ base: 'site', document: 'Services.txt' }, 'changed')).toBe('Services.txt in site: changed')
    expect(documentLine({ base: 'old', document: null }, 'removed')).toBe('old: removed')
    expect(documentLine({ base: 'site', document: null }, 'changed')).toBe('site: changed')
  })

  it('says a component\'s version on each side, or that a side declares none', () => {
    expect(componentLine({ name: 'node:classify', was: '2', now: '3' }, ONE, TWO)).toBe('node:classify: version 2 in version 1, 3 in version 2')
    expect(componentLine({ name: 'node:tool', was: null, now: '2' }, ONE, TWO)).toBe('node:tool: none declared in version 1, version 2 in version 2')
    expect(componentLine({ name: 'node:tool', was: '4', now: null }, ONE, TWO)).toBe('node:tool: version 4 in version 1, none declared in version 2')
  })

  // Fails without: a called flow told from a component, by the numbers of the versions called and not by their hashes.
  it('says of a called flow which of its versions each side calls', () => {
    const called = { name: 'flow:order-help', was: 'aaa', now: 'bbb' }
    const calling = (number: number, version: number | null) => ({
      number,
      calls: [{ node: 'ask', flow: { slug: 'order-help', name: 'Order help' }, version: version === null ? null : { number: version, hash: 'h' }, active: null, behind: false }],
    })

    expect(componentLine(called, calling(1, 3), calling(2, 4))).toBe('It calls order-help, version 3, in version 1, and version 4 in version 2.')
    expect(componentLine(called, calling(1, null), calling(2, 4))).toBe('It calls order-help, a version that is no longer stored, in version 1, and version 4 in version 2.')
    expect(componentLine({ ...called, was: null }, ONE, calling(2, 4))).toBe('It calls order-help, version 4, in version 2, and not in version 1.')
    expect(componentLine({ ...called, now: null }, calling(1, 3), TWO)).toBe('It calls order-help, version 3, in version 1, and not in version 2.')
  })

  // Fails without: the calls of the two versions asked whether they name the flow, and an answer that carries none read as none.
  it("says a host's own component whose name begins as a called flow's does as any other", () => {
    const own = { name: 'flow:night', was: '1', now: '2' }

    expect(componentLine(own, ONE, TWO)).toBe('flow:night: version 1 in version 1, 2 in version 2')
    expect(componentLine(own, { number: 1 }, { number: 2 })).toBe('flow:night: version 1 in version 1, 2 in version 2')
  })

  it('says which version the map shows', () => {
    expect(mapLine(3)).toBe('The map shows version 3.')
    expect(mapLine(1)).toBe('The map shows version 1.')
  })

  it('says how many removed nodes the map leaves out', () => {
    expect(removedLine(1)).toBe('1 removed node is not on it.')
    expect(removedLine(2)).toBe('2 removed nodes are not on it.')
    expect(removedLine(1200)).toBe('1,200 removed nodes are not on it.')
  })
})

describe('folding a long value', () => {
  it('folds a string longer than 200 characters', () => {
    expect(folded('a'.repeat(200))).toBe(false)
    expect(folded('a'.repeat(201))).toBe(true)
  })

  it('offers all of its characters, with thousands separated', () => {
    expect(showAll('a'.repeat(5400))).toBe('Show all 5,400 characters')
  })
})

describe('readAlike', () => {
  it('is true for two values the API told apart that read as one here, as 1 and 1.0 do once parsed', () => {
    expect(readAlike(JSON.parse('1'), JSON.parse('1.0'))).toBe(true)
    expect(readAlike({ a: 1, b: [1, { c: 2, d: 3 }] }, { b: [1, { d: 3, c: 2 }], a: 1 })).toBe(true)
    expect(readAlike(null, null)).toBe(true)
  })

  it('is false for values that differ as read', () => {
    expect(readAlike('1', 1)).toBe(false)
    expect(readAlike([1, 2], [2, 1])).toBe(false)
    expect(readAlike({ a: 1 }, { a: 1, b: 2 })).toBe(false)
    expect(readAlike({ a: null }, {})).toBe(false)
    expect(readAlike([], {})).toBe(false)
    expect(readAlike(null, 0)).toBe(false)
  })
})

describe('settingNote', () => {
  const setting = (was: unknown, now: unknown, was_set = true, now_set = true) => ({ path: ['k'], was, was_set, now, now_set })

  it('says two values read alike were stored in another form', () => {
    expect(settingNote(setting(JSON.parse('1'), JSON.parse('1.0')), 1, 2)).toBe('Stored in another form (such as 1 and 1.0); read as the same value.')
  })

  it('says which kind each side is stored as when a text and a number or true or false print alike', () => {
    expect(settingNote(setting('1', 1), 1, 2)).toBe('Stored as text in version 1 and as a number in version 2.')
    expect(settingNote(setting(1, '1'), 3, 2)).toBe('Stored as a number in version 3 and as text in version 2.')
    expect(settingNote(setting('true', true), 1, 2)).toBe('Stored as text in version 1 and as true or false in version 2.')
    expect(settingNote(setting(false, 'false'), 1, 2)).toBe('Stored as true or false in version 1 and as text in version 2.')
    expect(settingNote(setting(JSON.parse('1.0'), '1'), 1, 2)).toBe('Stored as a number in version 1 and as text in version 2.')
  })

  it('says nothing of values that print differently, of nothing against the text "null", or of a side not set', () => {
    expect(settingNote(setting('1', 2), 1, 2)).toBeNull()
    expect(settingNote(setting('1.0', 1), 1, 2)).toBeNull()
    expect(settingNote(setting(null, 'null'), 1, 2)).toBeNull()
    expect(settingNote(setting('null', null), 1, 2)).toBeNull()
    expect(settingNote(setting(1, true), 1, 2)).toBeNull()
    expect(settingNote(setting(['1'], [1]), 1, 2)).toBeNull()
    expect(settingNote(setting(null, '1', false, true), 1, 2)).toBeNull()
    expect(settingNote(setting('1', null, true, false), 1, 2)).toBeNull()
    expect(settingNote(setting('a', 'b'), 1, 2)).toBeNull()
  })
})

describe('formStatus', () => {
  const sentences = ['One node changed.', 'The other 47 nodes are the same.']

  it('shows a refusal of the form to the eye', () => {
    expect(formStatus('Choose two different versions.', 'ready', sentences)).toEqual({ text: 'Choose two different versions.', hidden: false })
    expect(formStatus('Choose two different versions.', 'loading', [])).toEqual({ text: 'Choose two different versions.', hidden: false })
  })

  it('says the first sentence for a screen reader only, since the panel shows it', () => {
    expect(formStatus('', 'ready', sentences)).toEqual({ text: 'One node changed.', hidden: true })
  })

  it('says "Reading…" for a screen reader only, since the panel shows it too', () => {
    expect(formStatus('', 'loading', sentences)).toEqual({ text: 'Reading…', hidden: true })
  })

  it('says nothing, hidden, when there is nothing to say', () => {
    expect(formStatus('', 'ready', [])).toEqual({ text: '', hidden: true })
    expect(formStatus('', 'failed', [])).toEqual({ text: '', hidden: true })
  })
})

describe('the flows a version calls, apart from the components of the application', () => {
  const calling = (number: number, called: Record<string, number>) => ({
    number,
    calls: Object.entries(called).map(([slug, version]) => ({ node: slug, flow: { slug, name: slug }, version: { number: version, hash: 'h' }, active: null, behind: false })),
  })
  const called = (slug: string, was: string | null = 'a', now: string | null = 'b') => ({ name: `flow:${slug}`, was, now })
  const component = { name: 'node:classify', was: '2', now: '3' }
  const from = calling(1, { note: 1, stock: 1 })
  const to = calling(2, { note: 2, stock: 3 })
  const said = (more: Parameters<typeof compared>[0]) => summary(compared(more), from, to)

  // Fails without: the called flows told apart from the components, a host's own component of such a name left among them.
  it('tells them apart', () => {
    const own = { name: 'flow:night', was: '1', now: '2' }

    expect(apart([component, called('note'), own], from, to)).toEqual({ flows: [called('note')], components: [component, own] })
  })

  // Fails without: the called flows counted in words of their own, after the components'.
  it('counts them apart where the graphs and the documents are the same', () => {
    expect(said({ components: [called('note')] })).toEqual(['The graphs and the documents are the same. 1 flow it calls is called in another version.'])
    expect(said({ components: [called('note'), called('stock')] })).toEqual(['The graphs and the documents are the same. 2 flows it calls are called in another version.'])
    expect(said({ components: [called('note'), component] })).toEqual([
      'The graphs and the documents are the same; 1 component of this application changed version. 1 flow it calls is called in another version.',
    ])
  })

  // Fails without: a sentence of their own at the end, where something else differs.
  it('counts them in a sentence of their own at the end', () => {
    const nodes = { changed: [changedNode('decide')], unchanged: 47 }

    expect(said({ nodes, components: [called('note'), component] }).slice(-2)).toEqual(['One component of this application changed version.', 'One flow it calls is called in another version.'])
    expect(said({ nodes, components: [called('note'), called('stock')] }).at(-1)).toBe('2 flows it calls are called in another version.')
  })

  // Fails without: a flow called on one side alone left out of the count, and no sentence that nothing differs beside its line.
  it('does not count one called on one side alone, and never says then that nothing differs', () => {
    expect(said({ nodes: { added: [node('note', 'subflow')] }, components: [called('note', null)] })).toEqual(['One node added.', 'The other 48 nodes, all 64 connections and the documents are the same.'])
    expect(said({ components: [called('note', null)] })).toEqual(['The graphs and the documents are the same.'])
  })
})
