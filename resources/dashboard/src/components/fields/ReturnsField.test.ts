import { describe, expect, it } from 'vitest'
import { h, nextTick, reactive } from 'vue'
import { NOTHING_SAID, RETURNS, type Returns, type ReturnsRead } from '../../returns'
import { UNREAD } from '../../startFields'
import { boxes, button, buttons, describing, mountsApps, press, settle, words } from '../../testing'
import type { Field, ReturnedField } from '../../types'
import ReturnsField from './ReturnsField.vue'

const FIELDS: Field = { key: 'fields', label: 'Fields of its output that may go', kind: 'returns', of: 'flow', help: 'At most 20.' }
const NEWEST = 'The fields are those version 5 returns, the newest version of the flow.'

const returned = (path: string, more: Partial<ReturnedField> = {}): ReturnedField => ({ path, type: 'string', list: false, ends: null, refused: null, ...more })
const returns = (rows: ReturnedField[], more: Partial<Returns> = {}): Returns => ({ version: 5, active: null, endings: [{ node: 'reply', type: 'output', says: true }], rows, ...more })
const texts = (count: number): string[] => Array.from({ length: count }, (_, at) => `field_${at + 1}`)

const { mount } = mountsApps()

interface Given {
  read?: ReturnsRead | null
  chosen?: boolean
  on?: string[]
  readOnly?: boolean
}

async function drawn(value: unknown, more: Given = {}) {
  const held = reactive<{ value: unknown }>({ value })
  const sent: unknown[] = []
  const asked = { again: 0 }
  const { root } = mount({
    render: () =>
      h(ReturnsField, {
        field: FIELDS,
        value: held.value,
        id: 'fields',
        describedBy: 'fields-help',
        help: FIELDS.help!,
        read: more.read === undefined ? returns([returned('order_id'), returned('summary'), returned('category')]) : more.read,
        chosen: more.chosen ?? true,
        on: more.on ?? ['done'],
        problems: [],
        readOnly: more.readOnly,
        onAgain: () => asked.again++,
        onUpdate: (next: unknown) => {
          sent.push(next)
          held.value = next
        },
      }),
  })
  await nextTick()

  return { root, sent, asked }
}

const boxOf = (root: ParentNode, path: string): HTMLInputElement => boxes(root).find((box) => box.getAttribute('aria-label') === path)!
const tick = async (root: ParentNode, path: string): Promise<void> => {
  boxOf(root, path).click()
  await settle()
}
/** The rows as they are read: each with its name, its type and its notes. */
const rowsOf = (root: ParentNode): string[] => [...root.querySelectorAll('[data-returned]')].map((row) => [...row.querySelectorAll(':scope > div > *')].map(words).join(' '))
/** The lines under the rows. */
const linesUnder = (root: ParentNode): string[] => [...root.querySelectorAll('fieldset > p')].map(words).filter((line) => line !== '')

describe('ReturnsField', () => {
  // Fails without: a row's type and notes, each box named by its whole path and described by its note, and the line of an ending that does not say.
  it('draws the fields with their types, a group with its own under it, and where only some endings give them', async () => {
    const rows = [returned('text'), returned('order', { type: 'group', ends: ['reply'] }), returned('order.id', { type: 'integer', ends: ['reply'] }), returned('tags', { list: true })]
    const { root } = await drawn(['text'], { read: returns(rows, { endings: [{ node: 'escalate', type: 'acme.escalate', says: false }, { node: 'reply', type: 'output', says: true }] }) })

    expect(rowsOf(root)).toEqual(['text Text', 'order Group of fields Only where the run ends at reply.', 'id Whole number', 'tags List of texts'])
    expect(boxes(root).map((box) => [box.getAttribute('aria-label'), box.checked])).toEqual([['text', true], ['order', false], ['order.id', false], ['tags', false]])
    expect(describing(root, boxOf(root, 'order'))).toBe('Only where the run ends at reply.')
    expect(linesUnder(root)).toEqual(['escalate does not say what it gives, so its fields are not listed.', NEWEST, 'At most 20.'])
  })

  // Fails without: one more read asked for where the read failed, and there alone, in the form and in the list that is only read.
  it.each([false, true])('offers one more read where the read failed, read only: %s', async (readOnly) => {
    const failed = await drawn(['order_id'], { read: UNREAD, readOnly })
    await press(failed.root, RETURNS.again)
    expect(failed.asked.again).toBe(1)

    for (const read of [NOTHING_SAID, returns([returned('order_id')])] as const) {
      expect(buttons((await drawn(['order_id'], { read, readOnly })).root, RETURNS.again)).toEqual([])
    }
  })

  // Fails without: the ticked paths written in the order of the rows, and the key taken away with the last of them.
  it('writes the ticked fields in the order of the rows, and nothing once none is ticked', async () => {
    const { root, sent } = await drawn(undefined)

    await tick(root, 'summary')
    await tick(root, 'order_id')
    await tick(root, 'summary')
    await tick(root, 'order_id')

    expect(sent).toEqual([['summary'], ['order_id', 'summary'], ['order_id'], undefined])
  })

  // Fails without: the boxes shut at the bound and past it, those ticked left open, and the line that says why at the bound.
  it.each([
    [19, 21, false],
    [20, 20, true],
    [21, 21, false],
  ])('with %i ticked leaves %i boxes open', async (ticked, open, said) => {
    const { root } = await drawn(texts(ticked), { read: returns(texts(21).map((path) => returned(path))) })

    expect(boxes(root).filter((box) => !box.disabled)).toHaveLength(open)
    expect(linesUnder(root).includes(RETURNS.full(20))).toBe(said)
  })

  // Fails without: the line of the bound in a live region that stands there before it, and named by the boxes it shuts alone.
  it('tells a screen reader of the bound as it is reached, and at each box it shuts', async () => {
    const { root } = await drawn(texts(19), { read: returns([...texts(21).map((path) => returned(path)), returned('a b', { refused: 'name' })]) })
    const status = root.querySelector('[role="status"][id$="-full"]')!
    expect([words(status), describing(root, boxOf(root, 'field_20'))]).toEqual(['', ''])

    await tick(root, 'field_20')

    expect(words(status)).toBe(RETURNS.full(20))
    expect(['field_20', 'field_21', 'a b'].map((path) => describing(root, boxOf(root, path)))).toEqual(['', RETURNS.full(20), RETURNS.refused.name])
  })

  // Fails without: the bound counted anew from what is ticked.
  it('opens the boxes again once one of the twenty is unticked', async () => {
    const { root } = await drawn(texts(20), { read: returns(texts(21).map((path) => returned(path))) })
    expect(boxOf(root, 'field_21').disabled).toBe(true)

    await tick(root, 'field_1')

    expect(boxOf(root, 'field_21').disabled).toBe(false)
  })

  // Fails without: a field that cannot go shut with its reason, and one that is stored all the same left open, to be unticked.
  it('shuts a field that cannot go and says why, unless it is ticked', async () => {
    const long = 'a'.repeat(191)
    const { root } = await drawn(['a b'], { read: returns([returned('order ref', { refused: 'name' }), returned(long, { refused: 'length' }), returned('a b', { refused: 'name' })]) })

    expect(boxes(root).map((box) => box.disabled)).toEqual([true, true, false])
    expect(describing(root, boxOf(root, 'order ref'))).toBe('It cannot go: its name holds a character other than a letter, a digit, _ or -.')
    expect(describing(root, boxOf(root, long))).toBe('It cannot go: its path is longer than 190 characters.')
  })

  // Fails without: a stored path the version lacks drawn ticked with its note, and the focus kept in the ticks when its row goes.
  it('keeps a ticked field the version does not return until it is unticked', async () => {
    const { root, sent } = await drawn(['category', 'order_id'], { read: returns([returned('order_id')]) })
    expect(rowsOf(root)).toEqual(['order_id Text', 'category Version 5 does not return it.'])
    expect(boxOf(root, 'category').checked).toBe(true)

    boxOf(root, 'category').focus()
    await tick(root, 'category')

    expect(sent).toEqual([['order_id']])
    expect(rowsOf(root)).toEqual(['order_id Text'])
    expect(document.activeElement).toBe(boxOf(root, 'order_id'))
  })

  describe('with nothing to tick among', () => {
    // Fails without: each state's own sentence, and the help left out while no flow is chosen, where the sentence stands in its place.
    it.each<[string, Given, string[]]>([
      ['no flow is chosen', { chosen: false, read: null }, [RETURNS.choose]],
      ['the flow is being read', { read: null }, ['At most 20.']],
      ['nothing says what it returns', { read: NOTHING_SAID }, [RETURNS.nothing, 'At most 20.']],
      ['the read failed', { read: UNREAD }, [RETURNS.unread, 'At most 20.']],
      ['the flow returns nothing', { read: returns([]) }, [NEWEST, 'At most 20.']],
    ])('says what stands where %s', async (_, more, lines) => {
      const { root } = await drawn(undefined, more)

      expect(linesUnder(root)).toEqual(lines)
      expect(root.querySelector('[data-returned]')).toBeNull()
    })

    // Fails without: the stored paths as rows without a box in each state that lists nothing, and only the sentence of its own under them.
    it.each<[string, Given, string]>([
      ['no flow is chosen', { chosen: false, read: null }, RETURNS.choose],
      ['nothing says what it returns', { read: NOTHING_SAID }, RETURNS.stored],
      ['the read failed', { read: UNREAD }, RETURNS.unread],
    ])('keeps the stored fields where %s', async (_, more, line) => {
      const { root, sent } = await drawn(['summary', 'order.id'], more)

      expect(boxes(root)).toEqual([])
      expect(buttons(root, 'Remove order.id')).toHaveLength(1)
      expect(linesUnder(root)[0]).toBe(line)

      button(root, 'Remove summary').focus()
      await press(root, 'Remove summary')
      expect(document.activeElement).toBe(button(root, 'Remove order.id'))
      await press(root, 'Remove order.id')
      expect(sent).toEqual([['order.id'], undefined])
      expect(document.activeElement).toBe(root.querySelector('fieldset'))
    })
  })

  // Fails without: a line for each of the two endings, each on its own ending alone.
  it.each([
    ['failed', 'A failed run holds no output, so no field goes with it, and with a condition it starts nothing.'],
    ['refused', "A refused run holds only text, the refusal's words."],
  ])('says what a run that ended %s holds', async (ending, line) => {
    const { root } = await drawn(undefined, { on: ['done', ending] })

    expect(linesUnder(root)).toEqual([NEWEST, 'At most 20.', line])
  })

  // Fails without: a value that is no list of texts shown as it is stored, never drawn as no field ticked.
  it('shows as stored a value that is no list of texts, and empties it when asked', async () => {
    const { root, sent } = await drawn({ order: 'id' })
    expect(root.querySelector('pre')!.textContent).toContain('"order": "id"')

    await press(root, 'Start with rows')

    expect(sent).toEqual([undefined])
    expect(boxes(root)).toHaveLength(3)
  })

  // Fails without: the endings said at a ticked field whose group says the same and is not ticked, so not in the list that is only read.
  it('says read only where the run ends for a field whose group is not listed', async () => {
    const read = returns([returned('structured', { type: 'group', ends: ['apology'] }), returned('structured.tone', { ends: ['apology'] })])

    expect(rowsOf((await drawn(['structured.tone'], { readOnly: true, read })).root)).toEqual(['structured.tone Text Only where the run ends at apology.'])
    expect(rowsOf((await drawn(['structured', 'structured.tone'], { readOnly: true, read })).root)).toEqual(['structured Group of fields Only where the run ends at apology.', 'structured.tone Text'])
  })

  // Fails without: the ticked fields alone, with their types and notes and no control, and the sentence where nothing says them.
  it('lists the ticked fields read only', async () => {
    const { root } = await drawn(['category', 'order.id'], { readOnly: true, read: returns([returned('order', { type: 'group' }), returned('order.id', { type: 'integer', ends: ['reply'] }), returned('text')]) })
    expect(rowsOf(root)).toEqual(['order.id Whole number Only where the run ends at reply.', 'category Version 5 does not return it.'])
    expect(root.querySelector('input, button')).toBeNull()

    const gone = await drawn(['category'], { readOnly: true, read: NOTHING_SAID })
    expect(rowsOf(gone.root)).toEqual(['category'])
    expect(words(gone.root.querySelector('p'))).toBe(RETURNS.stored)
  })
})
