import { effectScope, nextTick, ref } from 'vue'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { ApiError, get } from './api'
import { wordsOf } from './lineParts'
import { noReturnsHeld, NOTHING_SAID, pathsToStore, returnedRows, useReturns, versionWords, type Returns, type ReturnsRead } from './returns'
import { UNREAD } from './startFields'
import { flush, settle } from './testing'
import type { ReturnedField } from './types'

vi.mock('./api', async (original) => ({ ...(await original<typeof import('./api')>()), get: vi.fn() }))

const returned = (path: string, more: Partial<ReturnedField> = {}): ReturnedField => ({ path, type: 'string', list: false, ends: null, refused: null, ...more })
const answer = (more: Partial<Returns> = {}): Returns => ({ version: 5, active: 5, endings: [{ node: 'reply', type: 'output', says: true }], rows: [returned('order_id')], ...more })

describe('useReturns', () => {
  beforeEach(() => {
    vi.mocked(get).mockReset()
  })

  function reader(chosen: string | null, version = 2, held = noReturnsHeld()) {
    const flow = ref(chosen)
    const number = ref(version)
    const { read, again } = effectScope().run(() => useReturns(() => flow.value, () => 'restock', () => number.value, held))!

    return { flow, number, read, again }
  }

  // Fails without: a missing flow and a flow with no version told apart from a read that failed, and an answer that is none taken for nothing said.
  it.each<[string, () => Promise<unknown>, ReturnsRead]>([
    ['the version and its rows', () => Promise.resolve(answer()), answer()],
    ['a flow with no version', () => Promise.resolve({ version: null, active: null, endings: [], rows: [] }), NOTHING_SAID],
    ['a flow that is gone', () => Promise.reject(new ApiError(404, 'gone', {})), NOTHING_SAID],
    ['an answer of another shape', () => Promise.resolve({ fields: [] }), NOTHING_SAID],
    ['a refusal', () => Promise.reject(new ApiError(403, 'no', {})), UNREAD],
    ['no answer', () => Promise.reject(new TypeError('network')), UNREAD],
  ])('says %s', async (_, answers, said) => {
    vi.mocked(get).mockImplementation(answers)
    const { read } = reader('order follow')

    expect(read.value).toBeNull()
    await flush()
    expect(read.value).toEqual(said)
    expect(vi.mocked(get)).toHaveBeenCalledExactlyOnceWith('flows/order%20follow/returns')
  })

  // Fails without: no read while no flow is chosen, and the answer of the flow chosen before dropped.
  it('asks nothing with no flow chosen, and drops the answer for the flow chosen before', async () => {
    const late: Record<string, (said: unknown) => void> = {}
    vi.mocked(get).mockImplementation((path) => new Promise((resolve) => (late[path] = resolve)))
    const { flow, read } = reader(null)
    await settle()
    expect(get).not.toHaveBeenCalled()

    flow.value = 'first'
    await nextTick()
    flow.value = 'second'
    await nextTick()
    late['flows/second/returns']!(answer({ version: 2 }))
    await flush()
    late['flows/first/returns']!(answer({ version: 1 }))
    await flush()

    expect(read.value).toMatchObject({ version: 2 })
  })

  // Fails without: a held answer let go once no flow is chosen, so a read that failed can be tried once more.
  it('asks once more for a flow that is chosen again', async () => {
    vi.mocked(get).mockRejectedValueOnce(new TypeError('network')).mockResolvedValue(answer())
    const { flow, read } = reader('restock')
    await flush()
    expect(read.value).toBe(UNREAD)

    flow.value = null
    await nextTick()
    flow.value = 'restock'
    await flush()

    expect(read.value).toEqual(answer())
  })

  // Fails without: the same flow read once more on demand, and a late answer of the first read dropped.
  it('reads the same flow again, and keeps the answer of the newest read', async () => {
    const answers: ((said: unknown) => void)[] = []
    vi.mocked(get).mockImplementation(() => new Promise((resolve) => answers.push(resolve)))
    const { read, again } = reader('restock')
    await nextTick()

    again()
    await nextTick()
    answers[1]!(answer({ version: 2 }))
    await flush()
    answers[0]!(answer({ version: 1 }))
    await flush()

    expect(answers).toHaveLength(2)
    expect(read.value).toMatchObject({ version: 2 })
  })

  // Fails without: a read that failed not held, so a form drawn again reads the flow, and one that answered held still.
  it('holds an answer for a form drawn again, and no read that failed', async () => {
    vi.mocked(get).mockRejectedValueOnce(new TypeError('network')).mockResolvedValue(answer())
    const held = noReturnsHeld()
    reader('restock', 2, held)
    await flush()

    const second = reader('restock', 2, held).read
    await flush()
    const third = reader('restock', 2, held).read
    await flush()

    expect([second.value, third.value]).toEqual([answer(), answer()])
    expect(get).toHaveBeenCalledTimes(2)
  })

  // Fails without: the number of the page's version in what is asked of its own flow alone.
  it("reads the page's own flow once more when a save gives it a newer version, and another flow not", async () => {
    vi.mocked(get).mockResolvedValue(answer())
    const own = reader('restock')
    const other = reader('order-follow-up')
    await flush()
    own.number.value = 3
    other.number.value = 3
    await flush()

    expect(vi.mocked(get).mock.calls.map(([path]) => path)).toEqual(['flows/restock/returns', 'flows/order-follow-up/returns', 'flows/restock/returns'])
  })
})

describe('returnedRows', () => {
  // Fails without: a group's field told by its last name under the group, at every depth, and a name with a dot told whole beside a text of the name before it.
  it('names a field of a group by its last name, as deep as its groups go', () => {
    const rows = returnedRows([], answer({ rows: [returned('order', { type: 'group' }), returned('order.buyer', { type: 'group' }), returned('order.buyer.id', { type: 'integer' }), returned('note'), returned('note.text', { refused: 'name' })] }))

    expect(rows.map((row) => [row.name, row.depth, row.type])).toEqual([
      ['order', 0, 'Group of fields'],
      ['buyer', 1, 'Group of fields'],
      ['id', 2, 'Whole number'],
      ['note', 0, 'Text'],
      ['note.text', 0, 'Text'],
    ])
  })

  // Fails without: the endings that give a field, said once for a group and the fields that end with it, and said where a field of it differs.
  it('says at which endings a field is given, not again under a group that says the same', () => {
    const rows = returnedRows([], answer({ rows: [returned('structured', { type: 'group', ends: ['apology', 'reply'] }), returned('structured.tone', { ends: ['apology', 'reply'] }), returned('structured.turns', { ends: ['reply'] }), returned('text')] }))

    expect(rows.map((row) => row.notes.map((note) => wordsOf(note.parts)))).toEqual([['Only where the run ends at apology, reply.'], [], ['Only where the run ends at reply.'], []])
    expect(rows[0]!.notes[0]!.parts.filter((part) => typeof part !== 'string')).toEqual([{ code: 'apology' }, { code: 'reply' }])
  })

  // Fails without: a ticked path no row holds, after the rows and once, with the version that lacks it; nothing said of it where no version was read.
  it('keeps a ticked path the version does not return, after the rows', () => {
    const rows = returnedRows(['category', 'order_id', 'category'], answer())

    expect(rows.map((row) => [row.path, row.ticked, row.type, row.notes.map((note) => [wordsOf(note.parts), note.warn])])).toEqual([
      ['order_id', true, 'Text', []],
      ['category', true, null, [['Version 5 does not return it.', true]]],
    ])
    expect(returnedRows(['order.id'], null)).toMatchObject([{ path: 'order.id', name: 'order.id', type: null, notes: [] }])
  })
})

describe('versionWords', () => {
  // Fails without: the active version said where it is another one, and only there.
  it('says the newest version, and the active one where it is another', () => {
    const newest = 'The fields are those version 5 returns, the newest version of the flow.'

    expect(versionWords(answer({ active: 5 }))).toBe(newest)
    expect(versionWords(answer({ active: null }))).toBe(newest)
    expect(versionWords(answer({ active: 4 }))).toBe(`${newest} Version 4, the active one, runs now.`)
  })
})

describe('pathsToStore', () => {
  // Fails without: the ticked paths in the order of the rows, one not returned after them, each once, and no key for none.
  it('writes the paths in the order of the rows', () => {
    const read = answer({ rows: [returned('order_id'), returned('summary')] })

    expect(pathsToStore(['gone', 'summary', 'gone'], read, 'order_id', true)).toEqual(['order_id', 'summary', 'gone'])
    expect(pathsToStore(['order_id'], read, 'order_id', false)).toBeUndefined()
    expect(pathsToStore(['b', 'a', 'c'], null, 'a', false)).toEqual(['b', 'c'])
  })
})
