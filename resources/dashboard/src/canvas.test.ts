import { describe, expect, it } from 'vitest'
import {
  afterSave,
  anyInvalid,
  editedSinceWords,
  checkProblems,
  checkSentence,
  firstSelected,
  graphSentence,
  markInvalid,
  modelCard,
  nextNumber,
  noteAfterSave,
  opensAsList,
  formUnread,
  readsRegistry,
  panelFoot,
  panelHolder,
  refusalShown,
  saveReason,
  settingRows,
  shownVersion,
  standing,
  versionOption,
  waitsHint,
  withProblems,
} from './canvas'
import type { Field, GraphEdge, GraphNode } from './types'
import { link, nodeWith } from './graph/testing'
import { heldSkill } from './skills/testing'

describe('standing', () => {
  it('says this version is the active one', () => {
    expect(standing({ id: 4, flow: { active_version: { id: 4, number: 2 } } })).toBe('This is the active version.')
  })

  it('names the active version when it is another', () => {
    expect(standing({ id: 5, flow: { active_version: { id: 4, number: 2 } } })).toBe('Version 2 is active.')
  })

  it('says when no version is active', () => {
    expect(standing({ id: 5, flow: { active_version: null } })).toBe('No version is active yet.')
  })
})

describe('graphSentence', () => {
  const graph = {
    nodes: [
      nodeWith('start', { type: 'trigger.chat', trigger: true }),
      nodeWith('decide', { calls_model: true }),
      nodeWith('judge', { calls_model: true }),
      nodeWith('out', { ports: [] }),
    ],
    edges: [link('start', 'decide'), link('decide', 'judge'), link('judge', 'out')],
  }

  it('says a readable graph is valid, with its counts', () => {
    expect(graphSentence(true, graph)).toBe('The graph is valid: 4 nodes, 3 connections, 2 nodes call a model.')
  })

  it('words a single node, connection and model call in the singular', () => {
    expect(graphSentence(true, { nodes: [nodeWith('a', { calls_model: true }), nodeWith('b', { ports: [] })], edges: [link('a', 'b')] })).toBe(
      'The graph is valid: 2 nodes, 1 connection, 1 node calls a model.',
    )
    expect(graphSentence(true, { nodes: [nodeWith('a', { ports: [] })], edges: [] })).toBe(
      'The graph is valid: 1 node, 0 connections, no node calls a model.',
    )
  })

  it('counts the connections as drawn: one to a missing node and an exact repeat are not drawn', () => {
    expect(
      graphSentence(true, { nodes: [nodeWith('a'), nodeWith('b', { ports: [] })], edges: [link('a', 'b'), link('a', 'b'), link('a', 'gone')] }),
    ).toBe('The graph is valid: 2 nodes, 1 connection, no node calls a model.')
  })

  it('says a graph that is not readable is shown as stored, without the model calls', () => {
    expect(graphSentence(false, graph)).toBe('Shown as stored: 4 nodes, 3 connections.')
    expect(graphSentence(false, { nodes: [nodeWith('a')], edges: [link('a', 'a')] })).toBe('Shown as stored: 1 node, 1 connection.')
  })
})

describe('opensAsList', () => {
  const media = (narrow: boolean) => (query: string) => ({ matches: query === '(max-width: 767.98px)' ? narrow : !narrow })

  it('opens as a list below 768 px of width', () => {
    expect(opensAsList(media(true))).toBe(true)
  })

  it('opens as a drawing at 768 px and wider', () => {
    expect(opensAsList(media(false))).toBe(false)
  })

  it('opens as a drawing when the width cannot be asked', () => {
    expect(opensAsList(undefined)).toBe(false)
  })
})

describe('firstSelected', () => {
  it('is the trigger, the first by id of several', () => {
    expect(firstSelected([nodeWith('b'), nodeWith('t2', { trigger: true }), nodeWith('a'), nodeWith('t1', { trigger: true })])).toBe('t1')
  })

  it('is the first node by id when none is a known trigger', () => {
    expect(firstSelected([nodeWith('b'), nodeWith('a', { known: false, trigger: null }), nodeWith('c')])).toBe('a')
  })

  it('is none for an empty graph', () => {
    expect(firstSelected([])).toBeNull()
  })
})

describe('versionOption', () => {
  const hash = '1a2b3c4d5e6f7a8b9c0d1e2f3a4b5c6d7e8f9a0b1c2d3e4f5a6b7c8d9e0f1a2b'

  it('names a version with the first eight characters of its hash and its state in lower case', () => {
    expect(versionOption({ number: 2, state: 'draft', hash })).toBe('Version 2 (1a2b3c4d), draft')
    expect(versionOption({ number: 1, state: 'active', hash })).toBe('Version 1 (1a2b3c4d), active')
  })

  it('names a version without a hash as it was named before', () => {
    expect(versionOption({ number: 2, state: 'draft', hash: '' })).toBe('Version 2, draft')
  })

  it('names a state it does not know as stored, and an empty one as unknown', () => {
    expect(versionOption({ number: 3, state: 'Archived', hash })).toBe('Version 3 (1a2b3c4d), archived')
    expect(versionOption({ number: 4, state: '', hash: '' })).toBe('Version 4, unknown')
  })
})

describe('shownVersion', () => {
  const list = (slug: string) => ({ flow: { slug }, versions: [{ id: 7, number: 1 }, { id: 9, number: 2 }] })

  it('is the version of the number in the address, from the list of the slug in the address once it is ready', () => {
    expect(shownVersion('ready', list('decide'), 'decide', '2')).toEqual({ id: 9, number: 2 })
    expect(shownVersion('ready', list('decide'), 'decide', '1')).toEqual({ id: 7, number: 1 })
  })

  it('is none while the list is not ready, though it still holds the list read before', () => {
    for (const state of ['loading', 'forbidden', 'missing', 'failed'] as const) {
      expect(shownVersion(state, list('decide'), 'decide', '1'), state).toBeNull()
    }
  })

  it('is none when the list in hand is another flow\'s, as while the next slug\'s list loads', () => {
    expect(shownVersion('ready', list('sketch'), 'decide', '1')).toBeNull()
  })

  it('is none without a list, and for a number the list does not hold', () => {
    expect(shownVersion('ready', null, 'decide', '1')).toBeNull()
    expect(shownVersion('ready', list('decide'), 'decide', '3')).toBeNull()
    expect(shownVersion('ready', list('decide'), 'decide', '01')).toBeNull()
    expect(shownVersion('ready', list('decide'), 'decide', '')).toBeNull()
  })
})

describe('settingRows', () => {
  // Fails without: the keys the group of a failed step draws for the type gathered into one row, last, and no other key.
  it('gathers the stored settings of a failed step that the type shows into one group, last', () => {
    const then: Field = { key: 'on_failure', label: 'Then', kind: 'choice', options: { end: 'End the run as failed', error: 'Leave by the port error' }, default: 'end' }
    const rows = settingRows({ on_failure: 'error', try_again: 2, text: 'Hello.' }, [], null, 'agent', [then])

    expect(rows.map((row) => row.key)).toEqual(['try_again', 'text', 'When this step fails'])
    expect(rows.at(-1)!.items![0]!.words!.map((word) => `${word.label}: ${word.text}`)).toEqual(['Then: Leave by the port error'])
  })

  // Fails without: the group saying beside a value that is none of the choices what the form's choice says of it.
  it('says a stored setting of a failed step that is none of the choices as the form does', () => {
    const again: Field = { key: 'try_again', label: 'Try again', kind: 'choice', options: { never: 'Never', once: 'Once', twice: 'Twice', three: 'Three times' }, default: 'never' }
    const then: Field = { key: 'on_failure', label: 'Then', kind: 'choice', options: { end: 'End the run as failed', error: 'Leave by the port error' }, default: 'end' }
    const rows = settingRows({ try_again: true, on_failure: 'end' }, [], null, 'agent', [again, then])

    expect(rows[0]!.items![0]!.words!.map((word) => word.text)).toEqual(['true (not one of the choices)', '"end" (not one of the choices)'])
  })

  it('shows a short string, a number and a bool as text, in the order stored', () => {
    expect(settingRows({ text: 'Hello.', max: 900, strict: false }, [])).toEqual([
      { key: 'text', as: 'text', text: 'Hello.', value: 'Hello.' },
      { key: 'max', as: 'text', text: '900', value: 900 },
      { key: 'strict', as: 'text', text: 'false', value: false },
    ])
  })

  it('reads a string longer than 200 characters in a block of its own', () => {
    const long = 'x'.repeat(201)

    expect(settingRows({ a: 'x'.repeat(200), b: long }, []).map((row) => row.as)).toEqual(['text', 'long'])
  })

  it('shows an empty string as two quotes, so it is not a blank line', () => {
    expect(settingRows({ voice: '' }, [])).toEqual([{ key: 'voice', as: 'empty', text: '""', value: '' }])
  })

  it('shows anything else as JSON', () => {
    expect(settingRows({ cases: [{ port: 'a' }], none: null }, []).map((row) => row.as)).toEqual(['json', 'json'])
  })

  // Fails without: a field of the kind schema read as an answer, so the panel can say it in words and not as JSON.
  it('reads a field of the kind schema as an answer', () => {
    const output = { type: 'object', properties: { text: { type: 'string' } }, required: ['text'] }

    expect(settingRows({ output }, [{ key: 'output', label: 'Structured answer', kind: 'schema' }])).toEqual([{ key: 'output', as: 'answer', text: '', value: output }])
  })

  const FORM: Field[] = [
    { key: 'phrases', label: 'Phrases', kind: 'list' },
    { key: 'reply', label: 'Reply', kind: 'group', fields: [{ key: 'text', label: 'Text', kind: 'text' }, { key: 'tags', label: 'Tags', kind: 'list' }] },
    { key: 'steps', label: 'Steps', kind: 'rows', fields: [{ key: 'to', label: 'To', kind: 'text' }, { key: 'most', label: 'Most', kind: 'number' }] },
  ]

  // Fails without: a list of texts read by its field as its lines, an empty one too.
  it('reads a list by its field as its lines', () => {
    expect(settingRows({ phrases: ['refund', 'chargeback'] }, FORM)).toEqual([{ key: 'phrases', as: 'lines', text: '', value: ['refund', 'chargeback'], lines: ['refund', 'chargeback'] }])
    expect(settingRows({ phrases: [] }, FORM)[0]).toMatchObject({ as: 'lines', lines: [] })
    expect(settingRows({ fields: ['order.id'] }, [{ key: 'fields', label: 'Fields', kind: 'returns' }])[0]).toMatchObject({ as: 'lines', lines: ['order.id'] })
  })

  /** A word of a field the group names, said as text. */
  const word = (label: string, text: string) => ({ label, named: true, as: 'text', text })

  // Fails without: a group and rows read by their fields' labels, an item each, every field in the order of the fields.
  it('reads a group and rows by the labels of their fields', () => {
    expect(settingRows({ reply: { tags: ['a', 'b'], text: 'Hi.' } }, FORM)[0]).toMatchObject({ as: 'words', items: [{ words: [word('Text', 'Hi.'), word('Tags', 'a\nb')] }] })
    expect(settingRows({ steps: [{ to: 'a' }, { to: 'b', most: 2 }] }, FORM)[0]).toMatchObject({
      as: 'words',
      items: [{ words: [word('To', 'a'), word('Most', 'Not set')] }, { words: [word('To', 'b'), word('Most', '2')] }],
    })
  })

  it.each<[string, Record<string, unknown>, unknown]>([
    // Fails without: rows with no items read as words, which the panel says as an empty list.
    ['rows with no items', { steps: [] }, { as: 'words', items: [] }],
    // Fails without: an empty group drawing its fields as not set.
    ['an empty group', { reply: {} }, { as: 'words', items: [{ words: [word('Text', 'Not set'), word('Tags', 'Not set')] }] }],
    // Fails without: an empty list inside a group said as an empty list.
    ['an empty list in a group', { reply: { tags: [] } }, { as: 'words', items: [{ words: [word('Text', 'Not set'), word('Tags', 'An empty list.')] }] }],
    // Fails without: a key no field names drawn as its own row, never the group as JSON.
    ['a key no field names', { reply: { text: 'Hi.', extra: 1 } }, { as: 'words', items: [{ words: [word('Text', 'Hi.'), word('Tags', 'Not set'), { label: 'extra', named: false, as: 'text', text: '1' }] }] }],
    // Fails without: a value of no words shown as stored in its own row.
    ['a value of no words', { reply: { text: { a: 1 } } }, { as: 'words', items: [{ words: [{ label: 'Text', as: 'json', value: { a: 1 } }, word('Tags', 'Not set')] }] }],
    // Fails without: an item that is no object shown as stored on its own, the others as words.
    ['an item that is no object', { steps: [{ to: 'a' }, []] }, { as: 'words', items: [{ words: [word('To', 'a'), word('Most', 'Not set')] }, { words: null, value: [] }] }],
  ])('reads %s by its fields', (_, config, read) => {
    expect(settingRows(config, FORM)[0]).toMatchObject(read as object)
  })

  // Fails without: what is not of its field's shape read as stored: a group that is no object, rows that are no list, a list that holds no text, a key the form does not name.
  it.each<[Record<string, unknown>]>([[{ reply: [] }], [{ steps: { to: 'a' } }], [{ phrases: ['a', 2] }], [{ other: ['a'] }]])('reads %j as JSON', (config) => {
    expect(settingRows(config, FORM)[0]!.as).toBe('json')
  })

  const MODEL_FORM: Field[] = [{ key: 'model', label: 'Model', kind: 'choice', options: 'models' }]
  const MODELS = {
    model_efforts: [{ model: 'gpt-5.2', provider: 'openai', path: ['reasoning', 'effort'], values: ['low', 'high'] }],
    model_settings: [{ key: 'verbosity', label: 'Verbosity', kind: 'choice' as const, options: ['low', 'high'], path: ['text', 'verbosity'], models: ['gpt-5.2'] }, { key: 'seed', label: 'Seed', kind: 'number' as const, path: ['seed'], models: ['gpt-5.2'] }],
  }

  // Fails without: a model's options read as the words of its block: the effort and each named setting stored, then each other key by its path.
  it("reads a model's options as the effort, the settings stored and the other keys by their path", () => {
    const config = { model: 'gpt-5.2', temperature: 3, options: { thinking: { type: 'enabled' }, text: { verbosity: 'low', format: 'json' }, reasoning: { effort: 'high' } } }

    expect(settingRows(config, MODEL_FORM, MODELS).map((row) => [row.key, row.as, row.text])).toEqual([['model', 'text', 'gpt-5.2'], ['temperature', 'text', '3'], ['options', 'words', '']])
    expect(settingRows(config, MODEL_FORM, MODELS)[2]).toMatchObject({
      items: [{ words: [word('Effort', 'high'), word('Verbosity', 'low'), { label: 'thinking', named: false, as: 'json', value: { type: 'enabled' } }, { label: 'text › format', named: false, as: 'text', text: 'json' }] }],
    })
  })

  // Fails without: a temperature stored with no model chosen said beside its number with the sentence that it is not sent.
  it('says a temperature with no model chosen is not sent, and of one sent only its number', () => {
    const listed = { ...MODELS, model_details: [{ model: 'gpt-4o', provider: 'openai', temperature: 1, by_sdk: false, off: false }] }

    expect(settingRows({ temperature: 0.7 }, MODEL_FORM, listed, 'agent')[0]).toEqual({ key: 'temperature', as: 'text', text: '0.7', value: 0.7, note: 'No model is chosen, so it is not sent.' })
    expect(settingRows({ model: 'gpt-4o', temperature: 0.7 }, MODEL_FORM, listed, 'agent')[1]).toEqual({ key: 'temperature', as: 'text', text: '0.7', value: 0.7 })
  })

  // Fails without: the model's keys read as one card of lines in their order, the options by their labels or paths, an object as JSON on one line, a note kept.
  it("reads the model's keys as the lines of one card, and nothing for a form with no model's block", () => {
    const config = { instructions: 'Hi.', model: 'gpt-5.2', provider: 'openai', max_tokens: 3000, temperature: 0.7, options: { thinking: { type: 'enabled' }, reasoning: { effort: 'high' } }, knowledge: ['site'] }
    const rows = settingRows(config, MODEL_FORM, MODELS)

    expect(modelCard(rows, MODEL_FORM)).toEqual([
      { key: 'model', text: 'gpt-5.2', json: false },
      { key: 'provider', text: 'openai', json: false },
      { key: 'max_tokens', text: '3000', json: false },
      { key: 'temperature', text: '0.7', json: false },
      { key: 'Effort', text: 'high', json: false },
      { key: 'options › thinking', text: '{"type":"enabled"}', json: true },
    ])
    expect(modelCard(settingRows({ temperature: 0.7 }, MODEL_FORM, MODELS, 'agent'), MODEL_FORM)).toEqual([{ key: 'temperature', text: '0.7', json: false, note: 'No model is chosen, so it is not sent.' }])
    expect(modelCard(settingRows(config, [], MODELS), [])).toBeNull()
  })

  // Fails without: an empty options object stored beside the model kept as a line of the card.
  it("keeps empty options as a line of the model's card", () => {
    expect(modelCard(settingRows({ model: 'gpt-5.2', options: {} }, MODEL_FORM, MODELS), MODEL_FORM)).toEqual([
      { key: 'model', text: 'gpt-5.2', json: false },
      { key: 'options', text: '{}', json: true },
    ])
  })

  // Fails without: the options of a node with no model's field, or that are no object, read as stored.
  it.each<[Record<string, unknown>, Field[]]>([[{ options: { a: 1 } }, []], [{ model: 'gpt-5.2', options: [1] }, MODEL_FORM]])('reads the options of %j as JSON', (config, form) => {
    expect(settingRows(config, form, MODELS).at(-1)!.as).toBe('json')
  })
})

describe('checkSentence', () => {
  const graph = { nodes: [nodeWith('a', { calls_model: true }), nodeWith('b', { ports: [] })], edges: [link('a', 'b')] }
  const unedited = { edited: false, readable: true, state: 'idle' as const, problemCount: 0, valid: false, sentence: null }

  it('says what the stored graph says when the page is not edited', () => {
    expect(checkSentence(unedited, graph)).toBe(graphSentence(true, graph))
    expect(checkSentence({ ...unedited, readable: false }, graph)).toBe(graphSentence(false, graph))
  })

  it('says it is checking, from the first edit until the answer', () => {
    expect(checkSentence({ ...unedited, edited: true, state: 'checking' }, graph)).toBe('Checking…')
  })

  it('says the edited graph is valid with the counts of the graph as checked', () => {
    expect(checkSentence({ ...unedited, edited: true, state: 'checked', valid: true }, graph)).toBe(
      'The graph is valid: 2 nodes, 1 connection, 1 node calls a model.',
    )
    expect(checkSentence({ ...unedited, edited: true, state: 'checked', valid: true }, { nodes: [nodeWith('a', { ports: [] })], edges: [] })).toBe(
      'The graph is valid: 1 node, 0 connections, no node calls a model.',
    )
  })

  it('counts the problems, one in the singular', () => {
    const problems = { ...unedited, edited: true, state: 'checked' as const }

    expect(checkSentence({ ...problems, problemCount: 1 }, graph)).toBe('1 problem')
    expect(checkSentence({ ...problems, problemCount: 3 }, graph)).toBe('3 problems')
  })

  it('says a graph is not valid when the answer says so and names no problem it draws', () => {
    expect(checkSentence({ ...unedited, edited: true, state: 'checked', valid: false }, graph)).toBe('The graph is not valid.')
  })

  it('says the session ended, the person may not check, and that the check failed, with the server sentence when it gave one', () => {
    const edited = { ...unedited, edited: true }

    expect(checkSentence({ ...edited, state: 'ended' }, graph)).toBe('Your session has ended: reload the page to go on editing.')
    expect(checkSentence({ ...edited, state: 'refused' }, graph)).toBe('You may not check a graph.')
    expect(checkSentence({ ...edited, state: 'failed' }, graph)).toBe('The graph could not be checked.')
    expect(checkSentence({ ...edited, state: 'failed', sentence: 'A number in the graph is not finite.' }, graph)).toBe(
      'A number in the graph is not finite.',
    )
  })
})

describe('checkProblems', () => {
  const UNREACHED = 'no connection reaches this node from the trigger'
  const graph = (nodes: GraphNode[], edges: GraphEdge[] = []) => ({ nodes, edges })
  /** Each line with the node it leads to. */
  const lines = (...given: Parameters<typeof checkProblems>) =>
    checkProblems(...given).map(({ node, text }) => ({ node, text }))

  // Fails without: a problem that carries its own sentence, and none for what is said of the graph or of several nodes.
  it('gives a problem of a node its own sentence', () => {
    const four = ['a', 'b', 'c', 'd']
    const sentence = 'timeout must be a whole number of seconds from 1 to 600'
    const others = four.slice(1).map((id): [string, string[]] => [id, [UNREACHED]])
    const byNode = new Map([['a', [sentence, UNREACHED]], ...others])

    expect(checkProblems(graph(four.map((id) => nodeWith(id))), byNode, ['loose'])).toEqual([
      { node: 'a', text: expect.stringContaining('4 nodes are not reached'), sentence: null },
      { node: 'a', text: `a: ${sentence}`, sentence },
      { node: null, text: 'loose', sentence: null },
    ])
  })

  it('lists a node problem for each, in the order of the graph, then the graph own; a line names its node', () => {
    const nodes = [nodeWith('b'), nodeWith('a'), nodeWith('c')]

    expect(lines(graph(nodes), new Map([['a', ['one', 'two']], ['b', ['three']], ['gone', ['x']]]), ['loose'])).toEqual([
      { node: 'b', text: 'b: three' },
      { node: 'a', text: 'a: one' },
      { node: 'a', text: 'a: two' },
      { node: null, text: 'loose' },
    ])
  })

  it.each(['__proto__', 'constructor', 'toString'])('lists the problems of a node named %s', (id) => {
    expect(lines(graph([nodeWith(id)]), new Map([[id, ['bad']]]), [])).toEqual([{ node: id, text: `${id}: bad` }])
  })

  it('is empty when nothing is wrong', () => {
    expect(lines(graph([nodeWith('a')]), new Map(), [])).toEqual([])
  })

  it('keeps a line for each node that is not reached while they are three or fewer', () => {
    const nodes = [nodeWith('a'), nodeWith('b'), nodeWith('c'), nodeWith('start')]

    expect(lines(graph(nodes), new Map([['a', [UNREACHED]], ['b', ['bad', UNREACHED]], ['c', [UNREACHED]]]), [])).toEqual([
      { node: 'a', text: `a: ${UNREACHED}` },
      { node: 'b', text: 'b: bad' },
      { node: 'b', text: `b: ${UNREACHED}` },
      { node: 'c', text: `c: ${UNREACHED}` },
    ])
  })

  it('says more than three in one line, first, with the node no connection leads to; the rest follow as they were', () => {
    const nodes = [nodeWith('a'), nodeWith('b'), nodeWith('c'), nodeWith('d'), nodeWith('start')]
    const edges = [link('b', 'c'), link('c', 'd'), link('d', 'a'), link('b', 'b')]
    const byNode = new Map([['a', [UNREACHED]], ['b', [UNREACHED, 'bad']], ['c', ['reads nodes.x, and the graph has no node x', UNREACHED]], ['d', [UNREACHED]]])

    expect(lines(graph(nodes, edges), byNode, ['loose'])).toEqual([
      { node: 'b', text: '4 nodes are not reached from the trigger: no connection leads to b.' },
      { node: 'b', text: 'b: bad' },
      { node: 'c', text: 'c: reads nodes.x, and the graph has no node x' },
      { node: null, text: 'loose' },
    ])
  })

  it('names two such nodes, and counts those past two', () => {
    const four = [nodeWith('a'), nodeWith('b'), nodeWith('c'), nodeWith('d')]
    const all = new Map(four.map((one) => [one.id, [UNREACHED]]))

    expect(lines(graph(four, [link('a', 'c'), link('b', 'd')]), all, [])).toEqual([
      { node: 'a', text: '4 nodes are not reached from the trigger: no connection leads to a or b.' },
    ])
    expect(lines(graph(four, [link('d', 'd')]), all, [])).toEqual([
      { node: 'a', text: '4 nodes are not reached from the trigger: no connection leads to a, b or 2 more of them.' },
    ])
  })

  it('does not take a connection from a node the graph lacks as one that leads to a node', () => {
    const four = [nodeWith('a'), nodeWith('b'), nodeWith('c'), nodeWith('d')]
    const all = new Map(four.map((one) => [one.id, [UNREACHED]]))

    expect(lines(graph(four, [link('ghost', 'a'), link('a', 'b'), link('b', 'c'), link('c', 'd')]), all, [])).toEqual([
      { node: 'a', text: '4 nodes are not reached from the trigger: no connection leads to a.' },
    ])
  })

  it('names the first by id when a connection leads to each of them: they go round', () => {
    const four = [nodeWith('d'), nodeWith('c'), nodeWith('b'), nodeWith('a')]
    const all = new Map(four.map((one) => [one.id, [UNREACHED]]))

    expect(lines(graph(four, [link('a', 'b'), link('b', 'c'), link('c', 'd'), link('d', 'a')]), all, [])).toEqual([
      { node: 'a', text: '4 nodes are not reached from the trigger: the first is a.' },
    ])
  })
})

describe('standing, edited', () => {
  it('puts the edit in front of where the flow stands, and leaves the unedited line as it is', () => {
    const version = { id: 5, flow: { active_version: { id: 4, number: 2 } } }

    expect(standing(version)).toBe('Version 2 is active.')
    expect(standing(version, false)).toBe('Version 2 is active.')
    expect(standing(version, true)).toBe('Edited, not saved. Version 2 is active.')
    expect(standing({ id: 4, flow: { active_version: { id: 4, number: 2 } } }, true)).toBe('Edited, not saved. This is the active version.')
  })
})

describe('standing, of the active version whose evaluation did not pass', () => {
  const SAID = 'This is the active version. It answers now, though its latest evaluation did not pass: once retired it needs a new pass.'
  const flow = (status: string | null) => ({ active_version: { id: 4, number: 2, evaluation: status === null ? null : { id: 9, status } } })

  it('says it answers though its evaluation failed, on its own canvas', () => {
    expect(standing({ id: 4, flow: flow('failed') })).toBe(SAID)
  })

  it('keeps the edit in front of it', () => {
    expect(standing({ id: 4, flow: flow('failed') }, true)).toBe(`Edited, not saved. ${SAID}`)
  })

  it('says it of the active version on the canvas of another version too, where the flow\'s card leads', () => {
    const OTHER = 'Version 2 is active. It answers now, though its latest evaluation did not pass: once retired it needs a new pass.'

    expect(standing({ id: 5, flow: flow('failed') })).toBe(OTHER)
    expect(standing({ id: 5, flow: flow('failed') }, true)).toBe(`Edited, not saved. ${OTHER}`)
  })

  it('says the shown version\'s own pass with its overrules after it, as this version\'s', () => {
    expect(standing({ id: 5, flow: flow('failed'), evaluation: { status: 'passed', overruled: 1 } })).toBe(
      "Version 2 is active. It answers now, though its latest evaluation did not pass: once retired it needs a new pass. This version's evaluation passed, with 1 play overruled.",
    )
  })

  it('adds nothing when its evaluation passed, is of another status, or there is none', () => {
    expect(standing({ id: 4, flow: flow('passed') })).toBe('This is the active version.')
    expect(standing({ id: 4, flow: flow('error') })).toBe('This is the active version.')
    expect(standing({ id: 4, flow: flow(null) })).toBe('This is the active version.')
    expect(standing({ id: 5, flow: flow('passed') })).toBe('Version 2 is active.')
    expect(standing({ id: 5, flow: flow('error') })).toBe('Version 2 is active.')
    expect(standing({ id: 5, flow: flow(null) })).toBe('Version 2 is active.')
  })
})

describe('standing, of a pass with plays overruled', () => {
  const active = { active_version: { id: 4, number: 2 } }
  const shown = (status: string, overruled: number) => ({ id: 4, flow: active, evaluation: { status, overruled } })

  it('says the plays overruled after where the flow stands, as this version\'s, whichever version is active', () => {
    expect(standing(shown('passed', 2))).toBe("This is the active version. This version's evaluation passed, with 2 plays overruled.")
    expect(standing(shown('passed', 1))).toBe("This is the active version. This version's evaluation passed, with 1 play overruled.")
    expect(standing({ ...shown('passed', 2), id: 5 })).toBe("Version 2 is active. This version's evaluation passed, with 2 plays overruled.")
    expect(standing({ id: 5, flow: { active_version: null }, evaluation: { status: 'passed', overruled: 1 } })).toBe(
      "No version is active yet. This version's evaluation passed, with 1 play overruled.",
    )
  })

  it('says nothing more of a pass without overrules, an evaluation that did not pass or is played, or none', () => {
    expect(standing(shown('passed', 0))).toBe('This is the active version.')
    expect(standing(shown('failed', 2))).toBe('This is the active version.')
    expect(standing(shown('running', 2))).toBe('This is the active version.')
    expect(standing({ id: 4, flow: active, evaluation: null })).toBe('This is the active version.')
  })

  it('keeps the edit in front', () => {
    expect(standing(shown('passed', 2), true)).toBe("Edited, not saved. This is the active version. This version's evaluation passed, with 2 plays overruled.")
  })
})

describe('afterSave', () => {
  const sent = {}
  const base = { created: true, sent, current: sent, here: true }

  it('goes to the new version when a version was made and nothing was edited since', () => {
    expect(afterSave(base)).toBe('go')
  })

  it('stays, with the link, when the graph was edited after it was sent', () => {
    expect(afterSave({ ...base, current: {} })).toBe('stay')
    expect(afterSave({ ...base, current: null })).toBe('stay')
  })

  it('does nothing when no version was made, or the reader has left the page', () => {
    expect(afterSave({ ...base, created: false })).toBe('none')
    expect(afterSave({ ...base, here: false })).toBe('none')
    expect(afterSave({ ...base, here: false, current: {} })).toBe('none')
  })
})

describe('noteAfterSave', () => {
  it.each(['go', 'stay'] as const)('clears it on %s only if it still says what was sent, and keeps a note typed since', (next) => {
    // Fails without: `now === sent` in noteAfterSave().
    expect(noteAfterSave(next, 'Softer decline.', 'Softer decline.')).toBe('')
    expect(noteAfterSave(next, 'Softer decline.', 'Softer decline, and shorter.')).toBe('Softer decline, and shorter.')
  })

  it('keeps it when no version was made', () => {
    // Fails without: the `none` arm of noteAfterSave() answering `now`.
    expect(noteAfterSave('none', 'Softer decline.', 'Softer decline.')).toBe('Softer decline.')
  })
})

describe('editedSinceWords', () => {
  it('says which version was made and that the later edits are not in it', () => {
    expect(editedSinceWords(5)).toBe('Saved as version 5. You have edited since: those edits are not in it.')
  })
})

describe('nextNumber', () => {
  it('is the highest number plus one, whatever the order, and 1 for a flow with none', () => {
    expect(nextNumber([])).toBe(1)
    expect(nextNumber([{ number: 1 }, { number: 3 }, { number: 2 }])).toBe(4)
    expect(nextNumber([{ number: 7 }])).toBe(8)
  })
})

describe('saveReason', () => {
  const nodes = [{ id: 'Classify' }, { id: 'Reply' }]
  const ok = { edited: true, saving: false, unsendable: false, unsent: new Map<string, string>(), nodes, problems: false, unread: false }

  it('is null when the graph can be saved', () => {
    expect(saveReason(ok)).toBeNull()
  })

  it('says why not, one reason at a time', () => {
    expect(saveReason({ ...ok, edited: false })).toBe('Nothing is edited.')
    expect(saveReason({ ...ok, problems: true })).toBe("Mend the graph's problems to save.")
    expect(saveReason({ ...ok, unsendable: true })).toBe('A field holds what cannot be sent: mend it to save.')
    expect(saveReason({ ...ok, saving: true })).toBe('Saving…')
  })

  it('names the saving first, then the field, then the problems, then that nothing is edited', () => {
    expect(saveReason({ ...ok, edited: false, saving: true, unsendable: true, problems: true, unread: true })).toBe('Saving…')
    // Text that does not parse is not an edit: the field is what the person must hear of.
    expect(saveReason({ ...ok, edited: false, saving: false, unsendable: true, problems: true, unread: false })).toBe('A field holds what cannot be sent: mend it to save.')
    expect(saveReason({ ...ok, edited: true, saving: false, unsendable: true, problems: true, unread: false })).toBe('A field holds what cannot be sent: mend it to save.')
    expect(saveReason({ ...ok, edited: false, saving: false, unsendable: false, problems: true, unread: false })).toBe("Mend the graph's problems to save.")
    expect(saveReason({ ...ok, edited: false, saving: false, unsendable: false, problems: false, unread: false })).toBe('Nothing is edited.')
  })

  // Fails without: a text left in another node's box not stopping the save, or the sentence naming no node, or a wrong one.
  it('names the first node in the order of the graph that holds what cannot be sent', () => {
    const unsent = new Map([['Reply extra', '{'], ['Classify max_tokens', '9']])

    expect(saveReason({ ...ok, unsent })).toBe('A field of "Classify" holds what cannot be sent: mend it to save.')
    expect(saveReason({ ...ok, edited: false, problems: true, unsent })).toBe('A field of "Classify" holds what cannot be sent: mend it to save.')
    expect(saveReason({ ...ok, unsent, unsendable: true })).toBe('A field holds what cannot be sent: mend it to save.')
    expect(saveReason({ ...ok, unsent: new Map([['Gone extra', '{']]) })).toBeNull()
  })
})

describe('saveReason when the form could not be read', () => {
  it('says so, in place of saying that nothing is edited, after what is being saved', () => {
    const base = { edited: false, saving: false, unsendable: false, unsent: new Map<string, string>(), nodes: [], problems: false, unread: true }

    expect(saveReason(base)).toBe('The form could not be read.')
    expect(saveReason({ ...base, saving: true })).toBe('Saving…')
  })
})

describe('formUnread', () => {
  it('is said of one who may edit when the registry failed or was refused', () => {
    expect(formUnread(true, 'failed')).toBe('The form for these settings could not be read: they are shown as stored.')
    expect(formUnread(true, 'forbidden')).toBe('The form for these settings could not be read: they are shown as stored.')
  })

  it('says nothing while the registry is loading, once it is read, or of one who may not edit', () => {
    expect(formUnread(true, 'loading')).toBeNull()
    expect(formUnread(true, 'ready')).toBeNull()
    expect(formUnread(false, 'failed')).toBeNull()
    expect(formUnread(false, 'forbidden')).toBeNull()
  })
})

describe('refusalShown', () => {
  const graph = { nodes: [], edges: [] }
  const refusal = { problems: ['p'], nodes: new Map<string, string[]>(), of: graph }

  it('holds only while the graph is the one that was refused', () => {
    expect(refusalShown(refusal, graph)).toBe(refusal)
    expect(refusalShown(refusal, { nodes: [], edges: [] })).toBeNull()
    expect(refusalShown(refusal, null)).toBeNull()
    expect(refusalShown(null, graph)).toBeNull()
  })
})

describe('withProblems', () => {
  it("puts the refusal's problems on the nodes, and none on the nodes it does not name", () => {
    const graph = { nodes: [nodeWith('a', { problems: ['old'] }), nodeWith('__proto__'), nodeWith('c', { problems: ['gone'] })], edges: [link('a', 'c')] }
    const shown = withProblems(graph, new Map([['__proto__', ['bad']], ['a', ['worse']]]))

    expect(shown.nodes.map((one) => one.problems)).toEqual([['worse'], ['bad'], []])
    expect(shown.edges).toBe(graph.edges)
    expect(graph.nodes[0]!.problems).toEqual(['old'])
  })
})

describe('panelFoot', () => {
  it('says what a save makes, and what it leaves', () => {
    expect(panelFoot({ next: 4, number: 3, knowledge: [] })).toBe(
      'Saving makes version 4 and leaves version 3 as it is. A version that calls a model can be activated once its evaluation has passed.',
    )
  })

  it('adds the documents a version keeps when it holds knowledge', () => {
    expect(panelFoot({ next: 4, number: 3, knowledge: ['faq'] })).toBe(
      "Saving makes version 4 and leaves version 3 as it is. It keeps version 3's documents, but for the library's bases: one is copied in when a node first names it, and left out when none does. A version that calls a model can be activated once its evaluation has passed.",
    )
  })
})

describe('markInvalid', () => {
  it('keeps the keys that cannot be sent, per node, without changing the map it was given', () => {
    const none = new Map<string, ReadonlySet<string>>()
    const one = markInvalid(none, 'a', 'k', true)
    const two = markInvalid(one, 'b', 'k', true)

    expect(none.size).toBe(0)
    expect(anyInvalid(one)).toBe(true)
    expect(anyInvalid(two)).toBe(true)
    expect(anyInvalid(markInvalid(two, 'a', 'k', false))).toBe(true)
    expect(anyInvalid(markInvalid(markInvalid(two, 'a', 'k', false), 'b', 'k', false))).toBe(false)
  })

  it('holds a node until each of its keys is mended, and takes no key twice', () => {
    let held = markInvalid(new Map(), '__proto__', 'x', true)
    held = markInvalid(held, '__proto__', 'x', true)
    held = markInvalid(held, '__proto__', 'y', true)
    held = markInvalid(held, '__proto__', 'x', false)

    expect(anyInvalid(held)).toBe(true)
    expect(held.get('__proto__')?.size).toBe(1)
    expect(anyInvalid(markInvalid(held, '__proto__', 'y', false))).toBe(false)
    expect(anyInvalid(markInvalid(new Map(), 'a', 'k', false))).toBe(false)
  })
})

describe('standing, of documents behind their source', () => {
  const BEHIND = 'The documents of "documents" have changed at their source since this version was made.'
  const UNREADABLE = 'The source of "kept" cannot be read here, so it cannot be told whether its documents have changed.'
  const flow = { active_version: { id: 4, number: 2, evaluation: { id: 9, status: 'failed' } } }

  it('says what is behind, then what cannot be read, after everything said before', () => {
    expect(standing({ id: 5, flow, evaluation: { status: 'passed', overruled: 1 }, documents: { behind: ['documents'], unreadable: ['kept'] } }, true)).toBe(
      "Edited, not saved. Version 2 is active. It answers now, though its latest evaluation did not pass: once retired it needs a new pass. This version's evaluation passed, with 1 play overruled. " +
        `${BEHIND} ${UNREADABLE}`,
    )
  })

  it('says each alone after where the flow stands', () => {
    expect(standing({ id: 4, flow: { active_version: { id: 4, number: 2 } }, documents: { behind: ['documents'], unreadable: [] } })).toBe(`This is the active version. ${BEHIND}`)
    expect(standing({ id: 5, flow: { active_version: null }, documents: { behind: [], unreadable: ['kept'] } })).toBe(`No version is active yet. ${UNREADABLE}`)
  })

  it('adds nothing when both lists are empty or none were answered', () => {
    expect(standing({ id: 4, flow: { active_version: { id: 4, number: 2 } }, documents: { behind: [], unreadable: [] } })).toBe('This is the active version.')
    expect(standing({ id: 4, flow: { active_version: { id: 4, number: 2 } } })).toBe('This is the active version.')
  })
})

describe('standing, of the skills the version holds', () => {
  const BEHIND = 'The documents of "documents" have changed at their source since this version was made.'
  const flow = { active_version: { id: 4, number: 2, evaluation: { id: 9, status: 'failed' } } }

  it('says what the library lists and cannot use after what has changed and before what it no longer has', () => {
    expect(
      standing({ id: 4, flow: { active_version: { id: 4, number: 2 } }, held_skills: [heldSkill('a', 'missing'), heldSkill('b', 'unusable'), heldSkill('c', 'changed')] }),
    ).toBe('This is the active version. Holds 3 skills: a, b and c. c has changed in the library since. b cannot be used from the library now. a is no longer in the library.')
  })

  it('says what it holds, then what has changed in the library since, then what the library no longer has, after everything said before', () => {
    expect(
      standing(
        {
          id: 5,
          flow,
          evaluation: { status: 'passed', overruled: 1 },
          documents: { behind: ['documents'], unreadable: [] },
          held_skills: [heldSkill('draft-message', 'changed'), heldSkill('old-pricing', 'missing')],
        },
        true,
      ),
    ).toBe(
      "Edited, not saved. Version 2 is active. It answers now, though its latest evaluation did not pass: once retired it needs a new pass. This version's evaluation passed, with 1 play overruled. " +
        `${BEHIND} Holds 2 skills: draft-message and old-pricing. draft-message has changed in the library since. old-pricing is no longer in the library.`,
    )
  })

  it('says only what it holds when every copy is the library\'s', () => {
    expect(standing({ id: 4, flow: { active_version: { id: 4, number: 2 } }, held_skills: [heldSkill('draft-message', 'same')] })).toBe(
      'This is the active version. Holds 1 skill: draft-message.',
    )
  })

  it('adds nothing for a version that holds none, or an answer without the key', () => {
    expect(standing({ id: 4, flow: { active_version: { id: 4, number: 2 } }, held_skills: [] })).toBe('This is the active version.')
    expect(standing({ id: 4, flow: { active_version: { id: 4, number: 2 } } })).toBe('This is the active version.')
  })
})

describe('waitsHint', () => {
  // Fails without: the hint that a node that waits cannot stand beside a chat trigger.
  it('says that a flow with a chat trigger may hold no node that waits, when a node of the graph waits', () => {
    expect(waitsHint([{ type: 'trigger.manual' }, { type: 'delay' }])).toBe('A flow with a chat trigger may hold no node that waits.')
    expect(waitsHint([{ type: 'approval' }])).toBe('A flow with a chat trigger may hold no node that waits.')
  })

  // Fails without: the hint left to the graphs that hold a node that waits.
  it('says nothing of a graph without one, nor of a host\'s type that is named alike', () => {
    expect(waitsHint([{ type: 'trigger.chat' }, { type: 'agent' }])).toBeNull()
    expect(waitsHint([{ type: 'acme.approval' }])).toBeNull()
    expect(waitsHint([])).toBeNull()
  })
})

describe('readsRegistry', () => {
  // Fails without: the registry read for one who may only view, whose panel draws pieces and what a run is given, and
  // still not for one who may arrange and not edit, nor for a version this application cannot run.
  it('is read by one who may edit or only view a version this application can run, and not by one who arranges', () => {
    expect(readsRegistry({ can: { edit: true, change: true }, readable: true })).toBe(true)
    expect(readsRegistry({ can: { edit: false, change: false }, readable: true })).toBe(true)
    expect(readsRegistry({ can: { edit: false, change: true }, readable: true })).toBe(false)
    expect(readsRegistry({ can: { edit: false, change: false }, readable: false })).toBe(false)
    expect(readsRegistry(null)).toBe(false)
  })
})

describe('panelHolder', () => {
  // Fails without: the holder kept while one node's panel stays open, and made anew when the panel closes or another node is opened.
  it('gives the same holder while a node stays open, and a new one once it closes or another opens', () => {
    const of = panelHolder(() => ({ followed: false }))
    const first = of('answer')
    first.followed = true

    expect(of('answer')).toBe(first)
    expect(of('review').followed).toBe(false)
    expect(of('answer')).not.toBe(first)
    const again = of('answer')
    of(null)
    expect(of('answer')).not.toBe(again)
  })
})
