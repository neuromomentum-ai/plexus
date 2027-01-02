import { describe, expect, it } from 'vitest'
import {
  failureFieldsOf,
  fieldsOf,
  knowledgeNamedByAnother,
  namedByAnother,
  optionsOf,
  saysOf,
  sectionsOf,
  startingConfig,
} from './registry'
import type { Field, GraphNode, Registry } from './types'
import { startSource } from './components/fields/registered'
import { MAIL_FIELDS } from './components/fields/testing'
import { REGISTRY } from './components/testing'
import { triggerNode } from './graph/testing'

const form: Field[] = [{ key: 'instructions', label: 'Instructions', kind: 'long_text' }]

const registry: Registry = {
  nodes: [
    { type: 'agent', trigger: false, calls_model: true, form },
    { type: 'output', trigger: false, calls_model: false, form: [] },
  ],
  tools: ['lookup', 'search'],
  guards: ['pii'],
  histories: ['last_ten', 'summary'],
  sources: ['site'],
  models: ['claude-a', 'claude-b'],
  default_model: null,
  skills: [
    { name: 'draft-message', description: 'Drafts a message.', tools: ['send_message'] },
    { name: 'plain-words', description: 'Says it plainly.', tools: [] },
  ],
  tool_details: [
    { name: 'lookup', description: 'Looks a word up.', brought_by: [], arguments: [{ name: 'q', description: null, type: 'string', required: false }], limits: null },
    { name: 'search', description: null, brought_by: [], arguments: null, limits: null },
  ],
}

function node(id: string, config: Record<string, unknown>): GraphNode {
  return { id, type: 'agent', known: true, trigger: false, calls_model: true, ports: ['out'], config }
}

const graph = { nodes: [node('a', { model: 'claude-b' }), node('b', { model: 'custom' }), node('c', {}), node('d', { model: 5 })], edges: [] }
const context = { registry, knowledge: ['site', 'faq'], skills: [] as string[], graph }
const choice = (options: Field['options'], also?: Field['also']): Field => ({ key: 'k', label: 'K', kind: 'choice', options, also })

describe('the mailboxes', () => {
  // Fails without: the answer's mailboxes not read, so a chosen one names no field.
  it('holds the fields of a mailbox the registry answer hands', () => {
    const held = { ...registry, mailboxes: [{ name: 'support', fields: MAIL_FIELDS }] }

    expect(startSource(triggerNode('trigger.mail', { mailbox: 'support' }), [{ key: 'mailbox', label: 'Mailbox', kind: 'choice', options: 'mailboxes' }], held)).toEqual({ kind: 'mail', name: 'support', named: MAIL_FIELDS, on: [] })
  })
})

describe('failureFieldsOf', () => {
  // Fails without: the registry's `failure` of a type read, and none for a type it does not hold.
  it('gives the settings of a failure a type shows, and none for a type the registry does not hold', () => {
    const shown: Field[] = [{ key: 'on_failure', label: 'Then', kind: 'choice', options: { end: 'End the run as failed' }, default: 'end' }]
    const held: Registry = { ...registry, nodes: [{ type: 'guard', trigger: false, calls_model: false, form: [], failure: shown }] }

    expect(failureFieldsOf(held, 'guard')).toBe(shown)
    expect(failureFieldsOf(held, 'host.thing')).toEqual([])
  })
})

describe('fieldsOf', () => {
  it('gives the form of a type', () => {
    expect(fieldsOf(registry, 'agent')).toBe(form)
  })

  it('gives no field to a type with no form', () => {
    expect(fieldsOf(registry, 'output')).toEqual([])
  })

  it('gives no field to a type the registry does not hold', () => {
    expect(fieldsOf(registry, 'host.thing')).toEqual([])
  })

  it('gives no field before the registry is there', () => {
    expect(fieldsOf(null, 'agent')).toEqual([])
  })
})

describe('startingConfig', () => {
  const model: Field = { key: 'model', label: 'Model', kind: 'choice', options: 'models' }
  const chosen: Registry = {
    ...registry,
    nodes: [
      { type: 'agent', trigger: false, calls_model: true, form: [{ key: 'instructions', label: 'Instructions', kind: 'long_text' }, model] },
      { type: 'host.thing', trigger: false, calls_model: true, form: [model] },
      { type: 'host.called', trigger: false, calls_model: true, form: [{ key: 'model', label: 'Model', kind: 'text' }] },
      { type: 'output', trigger: false, calls_model: false, form: [] },
    ],
    default_model: 'claude-b',
  }

  it('gives the default model to a type whose form has the Model field, a host type too', () => {
    // Fails without: the `{ model: model }` answer of startingConfig().
    expect(startingConfig(chosen, 'agent')).toEqual({ model: 'claude-b' })
    expect(startingConfig(chosen, 'host.thing')).toEqual({ model: 'claude-b' })
  })

  it('gives no setting while no default model is chosen', () => {
    // Fails without: the `model === null` check of startingConfig().
    expect(startingConfig({ ...chosen, default_model: null }, 'agent')).toEqual({})
  })

  it('gives no setting to a type without the Model field, even one that calls a model', () => {
    // Fails without: the `options === 'models'` check of startingConfig().
    expect(startingConfig(chosen, 'host.called')).toEqual({})
    expect(startingConfig(chosen, 'output')).toEqual({})
  })

  it('gives no setting to a type the registry does not hold, nor before the registry is there', () => {
    expect(startingConfig(chosen, 'host.unknown')).toEqual({})
    expect(startingConfig(null, 'agent')).toEqual({})
  })

  // Guards against a shared constant later: both answers are fresh literals today, so no line of startingConfig() fails it now.
  it('answers a new object each time, so one node\'s settings are never another\'s', () => {
    expect(startingConfig(chosen, 'agent')).not.toBe(startingConfig(chosen, 'agent'))
    expect(startingConfig(chosen, 'output')).not.toBe(startingConfig(chosen, 'output'))
  })
})

describe('optionsOf', () => {
  it('gives nothing to a field with no options', () => {
    expect(optionsOf({ key: 'k', label: 'K', kind: 'text' }, context)).toEqual([])
  })

  // Fails without: the models of Settings offered alone, none that another node of the graph names.
  it('offers the models of Settings alone, none that the graph names', () => {
    expect(optionsOf(choice('models'), context)).toEqual([
      { value: 'claude-a', label: 'claude-a' },
      { value: 'claude-b', label: 'claude-b' },
    ])
  })

  // Fails without: the `providers` case of namesOf().
  it('offers the providers of the registry, and none when it sends none', () => {
    expect(optionsOf(choice('providers'), { ...context, registry: { ...registry, providers: ['anthropic', 'openai'] } }).map((o) => o.value)).toEqual(['anthropic', 'openai'])
    expect(optionsOf(choice('providers'), context)).toEqual([])
  })

  // Fails without: the `flows` case of namesOf().
  it('offers the flows of the registry by their slugs, and none when it sends none', () => {
    expect(optionsOf(choice('flows'), { ...context, registry: { ...registry, flows: [{ slug: 'order-follow-up', name: 'Order follow-up' }, { slug: 'restock', name: 'Restock' }] } })).toEqual([
      { value: 'order-follow-up', label: 'order-follow-up' },
      { value: 'restock', label: 'restock' },
    ])
    expect(optionsOf(choice('flows'), context)).toEqual([])
  })

  it('offers the names of a source from the registry', () => {
    expect(optionsOf(choice('tools'), context).map((o) => o.value)).toEqual(['lookup', 'search'])
    expect(optionsOf(choice('guards'), context).map((o) => o.value)).toEqual(['pii'])
    expect(optionsOf(choice('histories'), context).map((o) => o.value)).toEqual(['last_ten', 'summary'])
  })

  // Fails without: the `records` and `events` cases of namesOf().
  it("offers the registered records' and events' names, and none when the registry sends neither", () => {
    const registered = { ...registry, records: [{ name: 'orders', fields: ['total'], typed: [{ name: 'total', type: 'any' as const, list: false }] }, { name: 'users', fields: [], typed: [] }], events: ['order-paid'] }

    expect(optionsOf(choice('records'), { ...context, registry: registered }).map((o) => o.value)).toEqual(['orders', 'users'])
    expect(optionsOf(choice('events'), { ...context, registry: registered }).map((o) => o.value)).toEqual(['order-paid'])
    expect(optionsOf(choice('records'), context)).toEqual([])
    expect(optionsOf(choice('events'), { ...context, registry: null })).toEqual([])
  })

  // Fails without: the `classes` case of namesOf(), which reads the node's own classes as the form holds them.
  it("offers the names of the node's own classes in their order, and none where they are no object", () => {
    expect(optionsOf(choice('classes'), { ...context, config: { classes: { topic: { labels: {} }, language: { labels: {} } } } }).map((o) => o.value)).toEqual(['topic', 'language'])
    expect(optionsOf(choice('classes'), { ...context, config: { classes: [{ labels: {} }] } })).toEqual([])
    expect(optionsOf(choice('classes'), context)).toEqual([])
  })

  it('offers the knowledge names it is given', () => {
    expect(optionsOf(choice('knowledge'), context)).toEqual([
      { value: 'site', label: 'site' },
      { value: 'faq', label: 'faq' },
    ])
  })

  describe('the knowledge of the library', () => {
    const library = [
      { name: 'faq', description: null, documents: 1, bytes: 10 },
      { name: 'prices', description: 'What things cost.', documents: 2, bytes: 3000 },
      { name: 'rules', description: null, documents: 1, bytes: 10 },
    ]
    const withLibrary = { ...registry, knowledge: library }
    const held = (name: string, state: 'same' | 'behind' | 'gone' | null) => ({ name, documents: 1, bytes: 10, library: state })
    const offered = (names: string[], heldKnowledge: ReturnType<typeof held>[], registryOf: Registry | null = withLibrary) =>
      optionsOf(choice('knowledge'), { ...context, registry: registryOf, knowledge: names, heldKnowledge })

    it("offers the version's names as given, then the library's the version does not hold, in the registry's order", () => {
      expect(offered(['site', 'faq'], [held('site', null), held('faq', 'same')])).toEqual([
        { value: 'site', label: 'site' },
        { value: 'faq', label: 'faq (from the library)' },
        { value: 'prices', label: 'prices (from the library)' },
        { value: 'rules', label: 'rules (from the library)' },
      ])
    })

    it('says a copy that is behind the library is from it, and one the library no longer has is not', () => {
      expect(offered(['gone', 'prices'], [held('gone', 'gone'), held('prices', 'behind')]).map((option) => option.label)).toEqual([
        'gone (no longer in the library)',
        'prices (from the library)',
        'faq (from the library)',
        'rules (from the library)',
      ])
    })

    it("does not offer the library's base of a name the version holds as its own a second time, nor mark the held one", () => {
      expect(offered(['faq'], [held('faq', null)])).toEqual([
        { value: 'faq', label: 'faq' },
        { value: 'prices', label: 'prices (from the library)' },
        { value: 'rules', label: 'rules (from the library)' },
      ])
    })

    it('offers the held names with their labels before the registry has arrived, and the library after them alone once it has', () => {
      expect(offered(['site', 'faq'], [held('site', null), held('faq', 'same')], null)).toEqual([
        { value: 'site', label: 'site' },
        { value: 'faq', label: 'faq (from the library)' },
      ])
    })

    it('offers the names given as they are when the version answers no held knowledge, and the library after them', () => {
      expect(optionsOf(choice('knowledge'), { ...context, registry: withLibrary }).map((option) => option.label)).toEqual([
        'site',
        'faq',
        'prices (from the library)',
        'rules (from the library)',
      ])
      expect(optionsOf(choice('knowledge'), context).map((option) => option.label)).toEqual(['site', 'faq'])
    })
  })

  it("offers the names of the library's skills, and no knowledge or tool by them", () => {
    expect(optionsOf(choice('skills'), context)).toEqual([
      { value: 'draft-message', label: 'draft-message' },
      { value: 'plain-words', label: 'plain-words' },
    ])
  })

  it("offers the library's skills and those the version holds, each once and sorted, saying which the library has not", () => {
    expect(optionsOf(choice('skills'), { ...context, skills: ['old-notes', 'draft-message', 'aside'] })).toEqual([
      { value: 'aside', label: 'aside (not in the library)' },
      { value: 'draft-message', label: 'draft-message' },
      { value: 'old-notes', label: 'old-notes (not in the library)' },
      { value: 'plain-words', label: 'plain-words' },
    ])
  })

  it('puts the values offered beside a source before its names, as a map with labels', () => {
    expect(optionsOf(choice('histories', { none: 'None' }), context)).toEqual([
      { value: 'none', label: 'None' },
      { value: 'last_ten', label: 'last_ten' },
      { value: 'summary', label: 'summary' },
    ])
  })

  it('puts the values offered beside a source before its names, as a list', () => {
    expect(optionsOf(choice('guards', ['none']), context).map((o) => o.value)).toEqual(['none', 'pii'])
  })

  it('offers a value once when a value offered beside a source is also one of its names, the offered one winning', () => {
    expect(optionsOf(choice('histories', { summary: 'Summary of it' }), context)).toEqual([
      { value: 'summary', label: 'Summary of it' },
      { value: 'last_ten', label: 'last_ten' },
    ])
  })

  it('gives a fixed list its values as their own labels', () => {
    expect(optionsOf(choice(['low', 'high']), context)).toEqual([
      { value: 'low', label: 'low' },
      { value: 'high', label: 'high' },
    ])
  })

  it('gives a map its values with their labels, in its order', () => {
    expect(optionsOf(choice({ b: 'Beta', a: 'Alpha' }), context)).toEqual([
      { value: 'b', label: 'Beta' },
      { value: 'a', label: 'Alpha' },
    ])
  })

  it('offers no names before the registry is there', () => {
    expect(optionsOf(choice('tools'), { ...context, registry: null })).toEqual([])
    expect(optionsOf(choice('skills'), { ...context, registry: null })).toEqual([])
  })

  it("offers the version's skills before the registry is there, without saying the library has not them", () => {
    expect(optionsOf(choice('skills'), { ...context, registry: null, skills: ['old-notes', 'aside'] })).toEqual([
      { value: 'aside', label: 'aside' },
      { value: 'old-notes', label: 'old-notes' },
    ])
    expect(optionsOf(choice('models'), { ...context, registry: null })).toEqual([])
  })
})

describe('namedByAnother', () => {
  it("tells whether an agent other than the one open names the skill in its skills, as a save counts the nodes that name it", () => {
    const nodes = [
      node('answer', { skills: ['old-pricing'] }),
      node('second', { skills: ['draft-message', 'old-pricing'] }),
      { ...node('note', { skills: ['lonely'] }), type: 'output' },
      node('odd', { skills: ['odd', 3] }),
      node('text', { skills: 'plain' }),
    ]

    expect(namedByAnother(nodes, 'answer', 'old-pricing')).toBe(true)
    expect(namedByAnother(nodes, 'second', 'draft-message')).toBe(false)
    // Only an agent's skills count, and only a list of names, as a save reads them.
    expect(namedByAnother(nodes, 'answer', 'lonely')).toBe(false)
    expect(namedByAnother(nodes, 'answer', 'odd')).toBe(false)
    expect(namedByAnother(nodes, 'answer', 'plain')).toBe(false)
  })
})

describe('knowledgeNamedByAnother', () => {
  it('tells whether a node other than the one open lists the base in its knowledge, of whatever type, as a save counts the nodes that name it', () => {
    const nodes = [
      node('answer', { knowledge: ['faq'] }),
      node('second', { knowledge: ['prices', 'faq'] }),
      { ...node('note', { knowledge: ['lonely'] }), type: 'host.thing' },
      node('odd', { knowledge: ['odd', 3] }),
      node('text', { knowledge: 'plain' }),
    ]

    expect(knowledgeNamedByAnother(nodes, 'answer', 'faq')).toBe(true)
    expect(knowledgeNamedByAnother(nodes, 'second', 'prices')).toBe(false)
    expect(knowledgeNamedByAnother(nodes, 'answer', 'lonely')).toBe(true)
    // A name of a list with an item that is no name is still named, as a save reads each item; a value that is no list names none.
    expect(knowledgeNamedByAnother(nodes, 'answer', 'odd')).toBe(true)
    expect(knowledgeNamedByAnother(nodes, 'answer', 'plain')).toBe(false)
  })

  it('reads the string values of a map as a save does, and of a list, and none of a string or null', () => {
    const named = (knowledge: unknown) => knowledgeNamedByAnother([node('answer', {}), node('other', { knowledge })], 'answer', 'faq')

    expect(named(['faq'])).toBe(true)
    expect(named({ a: 'faq' })).toBe(true)
    expect(named({ a: 3, b: 'prices' })).toBe(false)
    expect(named('faq')).toBe(false)
    expect(named(null)).toBe(false)
  })
})

describe('optionsOf, of a skill the version holds', () => {
  it('says of one the library lists and cannot use that it cannot be used from the library, and of one it lacks that it is not in it', () => {
    const skills: Field = { key: 'skills', label: 'Skills', kind: 'names', options: 'skills' }
    const held = [
      { name: 'broken', tools: [], library: 'unusable' as const },
      { name: 'gone', tools: [], library: 'missing' as const },
    ]

    expect(optionsOf(skills, { ...context, skills: ['broken', 'gone'], heldSkills: held })).toEqual([
      { value: 'broken', label: 'broken (cannot be used from the library)' },
      { value: 'draft-message', label: 'draft-message' },
      { value: 'gone', label: 'gone (not in the library)' },
      { value: 'plain-words', label: 'plain-words' },
    ])
  })
})

describe('what a type says of itself', () => {
  // Fails without: saysOf and sectionsOf, with an answer for a type the registry lacks and for an older server.
  it('gives the sentence and the groups of a type, and none where the registry does not say', () => {
    expect(saysOf(REGISTRY, 'agent')).toMatch(/^Asks a model one question/)
    const names = sectionsOf(REGISTRY, 'agent').map((one) => one.name)

    expect(names).toEqual(['asked', 'model', 'sources', 'turns', 'answer'])
    expect(sectionsOf(REGISTRY, 'delay')).toEqual([])
    expect(saysOf(null, 'agent')).toBeNull()
    expect(sectionsOf(null, 'agent')).toEqual([])
    expect(saysOf(registry, 'agent')).toBeNull()
    expect(sectionsOf(registry, 'agent')).toEqual([])
  })
})
