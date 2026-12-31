import { afterEach, describe, expect, it, vi } from 'vitest'
import { ApiError } from './api'
import { eventFields, type FlowSource, formOfTakes, givenLines, keptFields, recordFields, startForm, startOf, withSource } from './startFields'
import type { InputTakes, TypedName } from './types'
import { MAIL_FIELDS, ORDER } from './components/fields/testing'
import { fieldsToStore } from './components/fields/inputFields'
import shared from './startForms.fixture.json'

const { get } = vi.hoisted(() => ({ get: vi.fn() }))

vi.mock('./api', async (original) => ({ ...(await original<typeof import('./api')>()), get }))

afterEach(() => {
  get.mockReset()
})

const field = (name: string, more: Record<string, unknown> = {}) => ({ name, type: 'string', list: false, required: false, values: [], fields: [], ...more })

const takes = (more: Partial<InputTakes>): InputTakes => ({ version: 4, trigger: 'trigger.manual', source: null, on: [], named: [], fields: null, ...more })

describe('recordFields', () => {
  // Fails without: the form of what a record gives: its event among the trigger's, its key, its fields by type and its changed as ticks.
  it("is the form for an order that is listened to when created and updated", () => {
    expect(recordFields(ORDER, ['created', 'updated'])).toEqual([
      field('event', { values: ['created', 'updated'] }),
      field('key'),
      field('fields', { type: 'group', fields: [field('id', { type: 'integer' }), field('status'), field('total', { type: 'any' })] }),
      field('changed', { list: true, values: ['id', 'status', 'total'] }),
    ])
  })
})

describe('eventFields', () => {
  const kept: TypedName[] = [{ name: 'order', type: 'integer', list: false }]

  // Fails without: an event nobody names the fields of, and that was never caught, drawn as a form of nothing.
  it('is null where neither the registration nor a kept start names a field', () => {
    expect(eventFields([], [])).toBeNull()
  })

  // Fails without: what the application names read second to what a start happened to hold.
  it('is the fields the registration names where it names any, else those of the kept start, inside `fields`', () => {
    expect(eventFields([{ name: 'total', type: 'number', list: false }], kept)).toEqual([field('fields', { type: 'group', fields: [field('total', { type: 'number' })] })])
    expect(eventFields([], kept)).toEqual([field('fields', { type: 'group', fields: [field('order', { type: 'integer' })] })])
  })
})

describe('startOf and startForm', () => {
  // Fails without: a record's or an event's flow read as one whose trigger names a list, and given a text box.
  it("reads a record's and an event's trigger from what the version takes, and no other", () => {
    const record = startOf(takes({ trigger: 'trigger.record', source: 'orders', on: ['updated'], named: ORDER }))!
    const event = startOf(takes({ trigger: 'trigger.event', source: 'order-paid' }))!

    expect(record).toEqual({ kind: 'record', name: 'orders', named: ORDER, on: ['updated'] })
    expect(startForm(record, [])).toEqual(recordFields(ORDER, ['updated']))
    expect(startForm(event, [])).toBeNull()
    expect(startForm(event, ORDER)).toEqual(eventFields([], ORDER))
    expect([startOf(takes({})), startOf(takes({ trigger: 'trigger.record' })), startOf(null)]).toEqual([null, null, null])
  })

  // Fails without: a flow trigger read as no start, whose run would be given a text; and a path of the output drawn as one name, not nested as a firing holds it.
  it("reads a flow trigger, whose form asks for the run, how it ended and the ticked fields, a path as groups", () => {
    const named: TypedName[] = [
      { name: 'order.id', type: 'integer', list: false },
      { name: 'summary', type: 'string', list: false },
      { name: 'order.tags', type: 'string', list: true },
    ]
    const flow = startOf(takes({ trigger: 'trigger.flow', source: 'order-follow-up', on: ['done', 'failed'], named }))!

    expect(flow).toEqual({ kind: 'flow', name: 'order-follow-up', named, on: ['done', 'failed'] })
    expect(startForm(flow, [])).toEqual([
      field('run', { type: 'integer' }),
      field('status', { values: ['done', 'failed'] }),
      field('failure'),
      field('fields', {
        type: 'group',
        fields: [field('order', { type: 'group', fields: [field('id', { type: 'integer' }), field('tags', { list: true })] }), field('summary')],
      }),
    ])
    expect(withSource(flow, { run: 3 })).toEqual({ flow: 'order-follow-up', run: 3 })
  })

  // Fails without: the record's or the event's name left out of what is given, or a name the form holds put in its place.
  it("writes the record's or the event's name first, over one the input holds", () => {
    expect(withSource({ kind: 'record', name: 'orders', named: [], on: [] }, { key: '1042', record: 'carts' })).toEqual({ record: 'orders', key: '1042' })
    expect(Object.keys(withSource({ kind: 'event', name: 'order-paid', named: [], on: [] }, { fields: {} }))).toEqual(['event', 'fields'])
  })
})

describe("a mail trigger's start", () => {
  const mail = () => startOf(takes({ trigger: 'trigger.mail', source: 'support', named: MAIL_FIELDS }))!

  // Fails without: a mail trigger read as no start, so Run now and a case are given a text box.
  it("gives a mail trigger's start the four text fields in order", () => {
    expect(startForm(mail(), [])).toEqual([field('fields', { type: 'group', fields: ['from', 'to', 'subject', 'text'].map((name) => field(name)) })])
  })

  // Fails without: the mailbox written under the kind's word, which the input does not hold.
  it("writes a mail trigger's mailbox under its own key", () => {
    expect(withSource(mail(), { fields: {} })).toEqual({ mailbox: 'support', fields: {} })
  })

  // Fails without: the panel names the source `mail`, or says the fields are named where an event is registered.
  it('names the mailbox first among what a run is given', () => {
    const { note, lines } = givenLines({ kind: 'mail', name: 'support', named: MAIL_FIELDS, on: [] }, [])

    expect(note).toBeUndefined()
    expect(lines.map((line) => line.path)).toEqual(['mailbox', 'fields › from', 'fields › to', 'fields › subject', 'fields › text'])
    expect(lines[0]!.words).toBe('Text, always support')
  })
})

describe('givenLines', () => {
  const flow: FlowSource = {
    kind: 'flow',
    name: 'order-follow-up',
    named: [
      { name: 'order', type: 'group', list: false },
      { name: 'order.id', type: 'integer', list: false },
      { name: 'gone', type: 'any', list: false },
    ],
    on: ['done', 'failed'],
    reading: false,
  }

  // Fails without: what the end of a flow's run gives, its fields by their whole path, and no note.
  it('says what a run started at the end of a flow is given', () => {
    expect(givenLines(flow, null)).toEqual({
      note: undefined,
      lines: [
        { path: 'flow', words: 'Text, always order-follow-up' },
        { path: 'run', words: 'Whole number' },
        { path: 'status', words: 'Text, one of done, failed' },
        { path: 'failure', words: 'Text' },
        { path: 'fields › order', words: 'Group of fields' },
        { path: 'fields › order › id', words: 'Whole number' },
        { path: 'fields › gone', words: 'any value: its type is not named' },
      ],
    })
  })

  // Fails without: the ticked fields left out while their types are not read yet.
  it('names no ticked field while the flow is read', () => {
    expect(givenLines({ ...flow, reading: true }, null).lines.map((line) => line.path)).toEqual(['flow', 'run', 'status', 'failure'])
  })
})

describe('keptFields', () => {
  // Fails without: the one read of the fields of the newest kept start of an event, by flow and by event.
  it('reads the fields of the newest start the flow kept of the event, and none where the read is refused', async () => {
    get.mockResolvedValueOnce({ fields: [{ name: 'order', type: 'integer', list: false }] })

    expect(await keptFields('thanks note', 'order.paid')).toEqual([{ name: 'order', type: 'integer', list: false }])
    expect(get).toHaveBeenCalledWith('flows/thanks%20note/event-fields/order.paid')

    get.mockRejectedValueOnce(new ApiError(403))

    expect(await keptFields('thanks-note', 'order-paid')).toEqual([])
  })

  // Fails without: only a refusal or a missing flow read as nothing kept, so a failed read is not said as none caught.
  it('reads a missing flow as nothing kept and another failure as unread', async () => {
    get.mockRejectedValueOnce(new ApiError(404))
    expect(await keptFields('thanks-note', 'order-paid')).toEqual([])
    get.mockRejectedValueOnce(new ApiError(500))
    expect(await keptFields('thanks-note', 'order-paid')).toBe('unread')
    get.mockRejectedValueOnce(new TypeError('Failed to fetch'))
    expect(await keptFields('thanks-note', 'order-paid')).toBe('unread')
  })
})

describe('formOfTakes', () => {
  // Fails without: a case's turn of a record's flow drawn by the list a record trigger never has, so as a text box.
  it("is the form of what a record or an event gives, with its source, and else the form of the trigger's list", () => {
    const record = takes({ trigger: 'trigger.record', source: 'orders', on: ['updated'], named: ORDER })
    const listed = takes({ fields: [{ name: 'order', type: 'integer' }] })

    expect(formOfTakes(record, [])).toEqual({ fields: recordFields(ORDER, ['updated']), source: startOf(record) })
    expect(formOfTakes(listed, [])).toEqual({ fields: [field('order', { type: 'integer' })], source: null })
    expect(formOfTakes(null, [])).toEqual({ fields: null, source: null })
  })
})

describe('the cases the server shapes a start by too', () => {
  // Fails without: the form of Run now drawn with other fields than the server says a run of the version takes.
  it.each(shared.cases)('draws $name', (held) => {
    const { fields } = formOfTakes(held.takes as InputTakes, [])

    expect(fieldsToStore(fields ?? [])).toEqual(held.rows)
  })
})
