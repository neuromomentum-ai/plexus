import { describe, expect, it } from 'vitest'
import type { RegistryNode } from '../types'
import { NOTHING_FOUND, found, groups, type PaletteGroup } from './palette'

function registered(...types: string[]): { nodes: RegistryNode[] } {
  return { nodes: types.map((type) => ({ type, trigger: type.startsWith('trigger.'), calls_model: false, form: [] })) }
}

/** What the registry of this application answers: the seventeen built-in types, in an order of its own, and two of a host. */
const ALL = registered('trigger.chat', 'acme.state', 'output', 'delay', 'agent', 'tool', 'trigger.manual', 'trigger.schedule', 'trigger.webhook', 'trigger.record', 'trigger.event', 'trigger.flow', 'judge', 'condition', 'acme.ask', 'classify', 'guard', 'approval', 'fail')

/** Each group's name and its types' names, which is what the order is about. */
const names = (list: PaletteGroup[]) => list.map((group) => [group.name, group.types.map((type) => type.type)])

describe('groups', () => {
  it('puts the built-in types in their groups by name, in a fixed order, and a host\'s types last, in the registry\'s order', () => {
    expect(names(groups(ALL))).toEqual([
      ['A model decides', ['agent', 'classify', 'judge']],
      ['Code decides', ['condition', 'guard', 'tool']],
      ['Start and end', ['trigger.chat', 'trigger.manual', 'trigger.schedule', 'trigger.webhook', 'trigger.record', 'trigger.event', 'trigger.flow', 'output', 'fail']],
      ['People and time', ['approval', 'delay']],
      ['From your app', ['acme.state', 'acme.ask']],
    ])
  })

  it('gives each built-in type its words and its line', () => {
    const types = groups(ALL).flatMap((group) => group.types)

    expect(types.filter((type) => type.line !== null).map((type) => [type.type, type.words, type.line])).toEqual([
      ['agent', 'Agent', 'Answers a message'],
      ['classify', 'Classify', 'Picks one label'],
      ['judge', 'Judge', 'Checks a reply'],
      ['condition', 'Condition', "Routes on the run's data"],
      ['guard', 'Guard', 'Checks or rewrites text'],
      ['tool', 'Tool', "Calls your app's tool"],
      ['trigger.chat', 'Chat trigger', 'A message starts a run'],
      ['trigger.manual', 'Manual trigger', 'A run started by hand'],
      ['trigger.schedule', 'Schedule trigger', 'Times set on the flow start a run'],
      ['trigger.webhook', 'Webhook trigger', 'A call from another service starts a run'],
      ['trigger.record', 'Record trigger', "A record's event starts a run"],
      ['trigger.event', 'Event trigger', 'A Laravel event starts a run'],
      ['trigger.flow', 'Flow trigger', "The end of a flow's run starts a run"],
      ['output', 'Output', 'Ends with a reply'],
      ['fail', 'End as failed', 'Ends the run as failed'],
      ['approval', 'Approval', "Waits for a person's yes or no"],
      ['delay', 'Delay', 'Waits a set time'],
    ])
  })

  it('shows a host\'s type by its name alone, with no line', () => {
    expect(groups(registered('acme.ask')).at(-1)!.types).toEqual([{ type: 'acme.ask', words: 'acme.ask', line: null }])
  })

  it('leaves out a group with no type, and a built-in type the registry does not hold', () => {
    expect(names(groups(registered('acme.ask', 'agent', 'output')))).toEqual([
      ['A model decides', ['agent']],
      ['Start and end', ['output']],
      ['From your app', ['acme.ask']],
    ])
    expect(groups(registered())).toEqual([])
    expect(names(groups(registered('trigger.chat', 'trigger.manual', 'output')))).toEqual([['Start and end', ['trigger.chat', 'trigger.manual', 'output']]])
    expect(names(groups(registered('trigger.schedule', 'output')))).toEqual([['Start and end', ['trigger.schedule', 'output']]])
  })

  it('names a type once, though the registry repeats it', () => {
    expect(names(groups(registered('agent', 'agent', 'acme.ask', 'acme.ask')))).toEqual([
      ['A model decides', ['agent']],
      ['From your app', ['acme.ask']],
    ])
  })

  it('takes a type by its name only: a host\'s type that calls a model or starts a run is still from the app', () => {
    const registry = { nodes: [{ type: 'acme.trigger', trigger: true, calls_model: true, form: [] }] }

    expect(names(groups(registry))).toEqual([['From your app', ['acme.trigger']]])
  })
})

describe('found', () => {
  const all = groups(ALL)

  it('finds every type when nothing is typed, or only white space', () => {
    expect(found(all, '')).toEqual(all)
    expect(found(all, '  \t ')).toEqual(all)
  })

  it('finds a type by a word of its line, and drops the groups left with none', () => {
    expect(names(found(all, 'label'))).toEqual([['A model decides', ['classify']]])
  })

  it('finds by its words or its name, whatever the letter case', () => {
    expect(names(found(all, 'TRIGGER'))).toEqual([['Start and end', ['trigger.chat', 'trigger.manual', 'trigger.schedule', 'trigger.webhook', 'trigger.record', 'trigger.event', 'trigger.flow']]])
    expect(names(found(all, 'acme.'))).toEqual([['From your app', ['acme.state', 'acme.ask']]])
    expect(names(found(all, 'Chat'))).toEqual([['Start and end', ['trigger.chat']]])
    expect(names(found(all, 'times'))).toEqual([['Start and end', ['trigger.schedule']]])
    expect(names(found(all, 'service'))).toEqual([['Start and end', ['trigger.webhook']]])
    expect(names(found(all, 'person'))).toEqual([['People and time', ['approval']]])
  })

  it('needs every word typed, each anywhere in the words, the line or the name', () => {
    expect(names(found(all, 'checks reply'))).toEqual([['A model decides', ['judge']]])
    expect(names(found(all, 'checks  text'))).toEqual([['Code decides', ['guard']]])
    expect(names(found(all, 'run hand manual'))).toEqual([['Start and end', ['trigger.manual']]])
  })

  // Fails without: the types of a group put best first, the name before the line, the order given among equals.
  it('puts the types of a group best first: a name starting with the words, a word of it, inside it, then the line alone', () => {
    const group = (...types: [string, string, string | null][]): PaletteGroup[] => [{ name: 'g', types: types.map(([type, words, line]) => ({ type, words, line })) }]
    const list = group(['a.one', 'One', 'tells of a sort'], ['a.two', 'Resort', null], ['a.three', 'A sort', null], ['a.four', 'Sorter', null], ['a.five', 'Sort two', null])

    expect(names(found(list, 'sort'))).toEqual([['g', ['a.four', 'a.five', 'a.three', 'a.two', 'a.one']]])
  })

  it('finds nothing for words no type holds', () => {
    expect(found(all, 'qwxz')).toEqual([])
    expect(found(all, 'agent qwxz')).toEqual([])
  })
})

describe('NOTHING_FOUND', () => {
  it("is the sentence said when a search finds no type, in the list of types and in the canvas's search", () => {
    // Fails without: the constant's text.
    expect(NOTHING_FOUND).toBe('No type is named so.')
  })
})
