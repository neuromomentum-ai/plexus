import { describe, expect, it } from 'vitest'
import { exampleForm, exampleWaits, storedSteps, writeExample } from './examples'
import { graph } from './testing'

const stored: unknown[] = [
  'A plain string.',
  { text: 'Yes.', fixed: false },
  { text: 'Fixed.', fixed: true, ended_at: 'declined', route: ['a', 'b'], earlier: [{ text: 'x' }, {}], host_key: { deep: [1] } },
  { route: ['only'] },
  { text: 'No end', fixed: false, ended_at: null },
  { text: 'Odd fixed', fixed: 'yes' },
  { text: 'Steps', route: [{ node: 'ask', port: 'yes' }, { node: 'plain', port: '' }] },
  { text: 'Held', note: 'a text', count: 5, as_text: '5' },
  { text: 'None earlier', earlier: [] },
  { text: 'Not a list', earlier: 'x', route: 'y' },
]

describe('writeExample', () => {
  // Fails without: an untouched example would be written as a rebuilt copy, not the thing read.
  it('gives back the thing read where nothing changed', () => {
    for (const example of stored) {
      expect(writeExample(exampleForm(example))).toBe(example)
    }
  })

  // Fails without: a key of the host's and a route kept as stored would be dropped once the example is written anew.
  it('keeps a key it does not know and a route of texts through an edit of the text', () => {
    const read = { text: 'a', route: ['a', 'b'], host_key: { deep: [1] } }
    const form = exampleForm(read)

    form.text = 'b'

    expect(writeExample(form)).toEqual({ ...read, text: 'b' })
  })

  // Fails without: an untouched example of a case of one turn would gain an earlier list.
  it('writes no earlier, route or ended_at that was not stored', () => {
    const form = exampleForm({ text: 'a' })

    form.fixed = true

    expect(writeExample(form)).toEqual({ text: 'a', fixed: true })
  })

  // Fails without: a data value of 5 would be turned into the text "5".
  it('keeps a value that is no text under also and a text as a held value', () => {
    const form = exampleForm({ count: 5, as_text: '5' })

    expect(form.also).toEqual({ count: 5 })
    expect(form.holds.map(({ name, value }) => [name, value])).toEqual([['as_text', '5']])
  })

  // Fails without: a route of texts would be opened as steps, or lost.
  it('keeps a route that is no list of steps as stored', () => {
    expect(exampleForm({ route: ['a', 'b'] }).route).toEqual({ stored: ['a', 'b'] })
    expect(exampleForm({ earlier: 'x' }).earlier).toEqual({ stored: 'x' })
  })

  // Fails without: a step added and a port chosen would not reach the stored example.
  it('writes a step added and a port chosen', () => {
    const form = exampleForm({ text: 'a' })

    form.route = [{ node: 'ask', port: 'yes' }]

    expect(writeExample(form)).toEqual({ text: 'a', route: [{ node: 'ask', port: 'yes' }] })
  })

  // Fails without: a value added would not reach the stored example.
  it('writes a value added, and leaves out a value with no name', () => {
    const form = exampleForm({ text: 'a' })

    form.holds = [{ key: 1, name: 'topic', value: 'x' }, { key: 2, name: '', value: 'y' }]

    expect(writeExample(form)).toEqual({ text: 'a', topic: 'x' })
  })

  // Fails without: a text example given a value would stay a text and lose it.
  it('writes a text as a text only while only its text is said', () => {
    const form = exampleForm('hello')

    form.text = 'bye'
    expect(writeExample(form)).toBe('bye')

    form.ended_at = 'declined'
    expect(writeExample(form)).toEqual({ text: 'bye', ended_at: 'declined' })
  })

  // Fails without: an edit of an earlier output's text would not be written, or would be written to the wrong output.
  it('writes the earlier outputs as edited', () => {
    const form = exampleForm({ text: 'a', earlier: [{ text: 'x' }, {}] })

    if (Array.isArray(form.earlier)) {
      form.earlier[1]!.text = 'y'
    }

    expect(writeExample(form)).toEqual({ text: 'a', earlier: [{ text: 'x' }, { text: 'y' }] })
  })

  // Fails without: an earlier answer the person did not touch would lose its stored empty text, null end and key order once the example's text is edited.
  it('writes an earlier output that was not touched as stored', () => {
    const stored = { ended_at: null, text: '', fixed: 'yes' }
    const form = exampleForm({ text: 'a', earlier: [stored] })

    form.text = 'b'

    expect(JSON.stringify(writeExample(form))).toBe(JSON.stringify({ text: 'b', earlier: [stored] }))
  })
})

describe('exampleWaits', () => {
  // Fails without: a step of a node with ports and no port, or a value with no name, would be saved.
  it('names a step with no port where its node has ports, and a value with no name', () => {
    const form = exampleForm({ text: 'a' })

    form.route = [{ node: 'ask', port: '' }, { node: 'plain', port: '' }, { node: 'ask', port: 'no' }]
    form.holds = [{ key: 1, name: '', value: 'y' }]

    expect(exampleWaits(form, graph)).toEqual(['route.0', 'holds.0'])
    expect(exampleWaits(exampleForm({ route: [{ node: 'ask', port: '' }] }), null)).toEqual([])
  })
})

describe('exampleWaits: a step with no node', () => {
  // Fails without: a step added and left at "Not said" would be saved as a step of no node.
  it('names a step whose node is not said', () => {
    const form = exampleForm({ text: 'a' })

    form.route = [{ node: '', port: '' }, { node: 'plain', port: '' }, { node: '', port: '' }]

    expect(exampleWaits(form, graph)).toEqual(['route.0', 'route.2'])
    expect(exampleWaits(form, null)).toEqual(['route.0', 'route.2'])
  })
})

describe('exampleWaits: a step stored with no port', () => {
  // Fails without: an untouched example whose stored step has no port could not be saved.
  it('does not wait on a step equal to one stored, by value and not by place', () => {
    const form = exampleForm({ text: 'a', route: [{ node: 'plain', port: '' }, { node: 'ask', port: '' }] })

    expect(storedSteps(form)).toEqual([{ node: 'plain', port: '' }, { node: 'ask', port: '' }])
    expect(exampleWaits(form, graph, storedSteps(form))).toEqual([])

    form.route = [{ node: 'ask', port: '' }]
    expect(exampleWaits(form, graph, storedSteps(form))).toEqual([])

    form.route = [{ node: 'ask', port: '' }, { node: '', port: '' }]
    expect(exampleWaits(form, graph, storedSteps(form))).toEqual(['route.1'])
  })

  // Fails without: a step with no port added by hand would be let through as if stored.
  it('still waits on a step with no port that is not stored, and on no stored steps from a route of texts', () => {
    const form = exampleForm({ text: 'a', route: [{ node: 'plain', port: '' }] })

    form.route = [{ node: 'plain', port: '' }, { node: 'ask', port: '' }]

    expect(exampleWaits(form, graph, storedSteps(form))).toEqual(['route.1'])
    expect(storedSteps(exampleForm({ route: ['a'] }))).toEqual([])
    expect(storedSteps(exampleForm('text'))).toEqual([])
  })

  // Fails without: a second step of a node with ports and no port would be let through because one equal step is stored.
  it('excuses no more equal steps than are stored', () => {
    const form = exampleForm({ text: 'a', route: [{ node: 'ask', port: '' }] })

    form.route = [{ node: 'ask', port: '' }, { node: 'ask', port: '' }]
    expect(exampleWaits(form, graph, storedSteps(form))).toEqual(['route.1'])

    form.route = [{ node: 'ask', port: '' }]
    expect(exampleWaits(form, graph, storedSteps(form))).toEqual([])
  })
})
