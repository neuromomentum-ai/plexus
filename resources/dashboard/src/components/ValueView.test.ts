import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { h } from 'vue'
import ValueView from './ValueView.vue'
import { buttons, flush, mountsApps, press, settle, words } from '../testing'

const { mount } = mountsApps()

const written = vi.fn(() => Promise.resolve())

beforeEach(() => {
  localStorage.clear()
  written.mockClear()
  vi.stubGlobal('isSecureContext', true)
  vi.stubGlobal('navigator', { clipboard: { writeText: written } })
})

afterEach(() => {
  vi.unstubAllGlobals()
})

type Props = InstanceType<typeof ValueView>['$props']

const view = (props: Props) => h(ValueView, props, { name: ({ label }: { label: string }) => h('h2', label) })
const draw = (value: unknown, props: Partial<Props> = {}) => mount({ render: () => view({ label: 'Asked', ...props, value }) }).root
const names = (root: ParentNode) => [...root.querySelectorAll('dt')].map(words)
/** The paragraph of a plain text; "Copy" stands in one of its own. */
const shownText = (root: ParentNode) => root.querySelector('p.whitespace-pre-wrap')!.textContent!
const lines = Array.from({ length: 26 }, (_, at) => `line ${at + 1}`).join('\n')

const copy = async (root: ParentNode) => {
  await press(root, 'Copy, Asked')
  await flush()
}

describe('ValueView', () => {
  // Fails without: one viewer that shows a text that is JSON by its fields, says so, and copies it as stored.
  it('shows a text that is JSON by its fields, turns to JSON, and copies the stored text from either', async () => {
    const stored = '{"topic": "Winter berths", "id": 12345678901234567890}'
    const root = draw(stored)

    expect(words(root.querySelector('h2')!)).toBe('Asked')
    expect(words(root)).toContain('The text is JSON. Shown by its fields.')
    expect(names(root)).toEqual(['topic', 'id'])
    expect(root.querySelector('[role="radiogroup"]')?.getAttribute('aria-label')).toBe('Asked, shown as')

    await copy(root)
    expect(written).toHaveBeenLastCalledWith(stored)

    await press(root, 'JSON')

    expect(words(root)).toContain('Shown as it is stored, laid out.')
    expect(words(root)).not.toContain('The text is JSON.')
    expect(root.querySelector('pre')?.textContent).toContain('"id": 12345678901234567890')

    await copy(root)

    expect(written).toHaveBeenCalledTimes(2)
    expect(written).toHaveBeenLastCalledWith(stored)
    expect(words(root.querySelector('[role="status"]')!)).toBe('Copied.')
  })

  // Fails without: a plain text standing as a text, with no switch.
  it('shows a plain text with its line breaks, "Copy" and no switch', () => {
    const root = draw('One.\nTwo.')

    expect(root.querySelector('[role="radiogroup"]')).toBeNull()
    expect(shownText(root)).toBe('One.\nTwo.')
    expect(buttons(root, 'Copy, Asked')).toHaveLength(1)
  })

  // Fails without: one choice of view for every value on the page.
  it('turns a second viewer when the first is turned', async () => {
    const root = mount({ render: () => [view({ label: 'Asked', value: { a: 1 } }), view({ label: 'Answered', value: { b: 2 } })] }).root

    await press(root, 'JSON')

    expect(root.querySelectorAll('pre')).toHaveLength(2)
    expect(root.querySelector('dl')).toBeNull()
  })

  // Fails without: a stored object shown by its fields, as the built block of JSON, and copied laid out and uncut.
  it('shows a stored object by its fields or as the block of JSON, and copies it uncut', async () => {
    const value = { a: 'x'.repeat(2_100) }
    const root = draw(value)

    expect(names(root)).toEqual(['a'])

    await press(root, 'JSON')

    expect(words(root.querySelector('pre')!)).toContain('(100 more characters)')

    await copy(root)

    expect(written).toHaveBeenLastCalledWith(JSON.stringify(value, null, 2))
  })

  // Fails without: the line that says which field was a text, in the view by fields alone.
  it('says which field of a stored object holds JSON, in Fields and not in JSON', async () => {
    const root = draw({ prompt: '{"a": 1}' })

    expect(words(root)).toContain('prompt is a text that holds JSON.')

    await press(root, 'JSON')

    expect(words(root)).not.toContain('holds JSON')
    expect(words(root)).not.toContain('Shown as it is stored')
  })

  // Fails without: a long plain answer folded at 20 lines.
  it('shows 20 of 26 lines of a plain text', () => {
    const root = draw(lines)

    expect(shownText(root).split('\n')).toHaveLength(20)
    expect(buttons(root, 'Show all 26 lines')).toHaveLength(1)
  })

  // Fails without: a long text left whole for a box that scrolls it.
  it('shows all 26 lines with no button where whole', () => {
    const root = draw(lines, { whole: true })

    expect(shownText(root).split('\n')).toHaveLength(26)
    expect(buttons(root, 'Show all 26 lines')).toHaveLength(0)
  })

  // Fails without: a sentence in place of a value that holds nothing, and no bar for it.
  it.each([null, undefined, ''])('draws the name and the sentence for %j', (value) => {
    const root = draw(value, { empty: 'Nothing recorded.' })

    expect(words(root)).toBe('AskedNothing recorded.')
    expect(root.querySelector('button')).toBeNull()
  })

  // Fails without: a value with nothing and no sentence drawing its name alone.
  it('draws the name alone for null with no sentence', () => {
    const root = draw(null)

    expect(words(root)).toBe('Asked')
    expect(root.querySelector('button')).toBeNull()
  })

  // Fails without: a number, a yes or no said as words, and copied.
  it.each([
    [true, 'yes', 'true'],
    [12, '12', '12'],
  ])('says %j as %s with no switch', async (value, said, copied) => {
    const root = draw(value)

    expect(words(root.firstElementChild!.firstElementChild!.lastElementChild!)).toBe(said)
    expect(root.querySelector('[role="radiogroup"]')).toBeNull()

    await copy(root)

    expect(written).toHaveBeenLastCalledWith(copied)
  })

  // Fails without: what the server hid staying hidden in both views and in what is copied.
  it('shows and copies a masked text as it is given', async () => {
    const masked = '{"note": "Call [phone] about [email]"}'
    const root = draw(masked)

    expect(words(root.querySelector('dd')!)).toBe('Call [phone] about [email]')

    await press(root, 'JSON')

    expect(root.querySelector('pre')!.textContent).toContain('Call [phone] about [email]')

    await copy(root)

    expect(written).toHaveBeenLastCalledWith(masked)
  })

  // Fails without: the shown paragraph selected where the browser gives no clipboard and it holds the whole text.
  it('selects a whole plain text where there is no clipboard, and nothing of a folded one', async () => {
    vi.stubGlobal('navigator', {})
    const selected: string[] = []
    document.execCommand = () => selected.push(window.getSelection()!.toString()) > 0

    const whole = draw('One.\nTwo.')
    await settle() // The paragraph is handed to "Copy" after the mount.
    await copy(whole)

    expect(selected).toEqual(['One.\nTwo.'])

    const folded = draw(lines)
    await copy(folded)

    expect(selected).toHaveLength(1)
    expect(words(folded.querySelector('[role="status"]')!)).toBe('It could not be copied here: select it and copy it.')
  })

  // Fails without: a bar over a text with no name in a narrow viewer, and beside it from 320 px with its room kept.
  it.each([['One.'], [true]])('puts %j with no name and "Copy" on one row where there is room', (value) => {
    const root = mount({ render: () => h(ValueView, { value, label: 'Turn 1' }) }).root
    const viewer = root.firstElementChild!
    const parts = viewer.firstElementChild!
    const bar = parts.firstElementChild!

    expect(viewer.classList).toContain('@container/value')
    expect(parts.classList).toContain('flex-col')
    expect(parts.classList).toContain('@min-[320px]/value:flex-row')
    expect(parts.children).toHaveLength(2)
    expect([...bar.classList]).toEqual(expect.arrayContaining(['@min-[320px]/value:order-last', '@min-[320px]/value:w-36']))
    expect(parts.lastElementChild!.classList).toContain('@min-[320px]/value:flex-1')
    expect(buttons(bar, 'Copy, Turn 1')).toHaveLength(1)
  })

  // Fails without: a longer text keeping the whole width of a box too narrow for both.
  it('puts a text of over 80 characters beside "Copy" only in a wide box', () => {
    const partsOf = (value: string) => mount({ render: () => h(ValueView, { value, label: 'Turn 1' }) }).root.firstElementChild!.firstElementChild!

    expect(partsOf('a'.repeat(80)).classList).toContain('@min-[320px]/value:flex-row')
    expect(partsOf('a'.repeat(81)).classList).not.toContain('@min-[320px]/value:flex-row')
    expect(partsOf('a'.repeat(81)).classList).toContain('@min-[640px]/value:flex-row')
  })

  // Fails without: the line of an opened text at the left of the bar, and under it in a narrow viewer.
  it('puts the line of fields with no name in the bar\'s row', () => {
    const root = mount({ render: () => h(ValueView, { value: '{"a": 1}', label: 'Turn 1' }) }).root
    const head = root.firstElementChild!.firstElementChild!.firstElementChild!

    expect(words(head.firstElementChild!)).toBe('The text is JSON. Shown by its fields.')
    expect([...head.firstElementChild!.classList]).toEqual(expect.arrayContaining(['@max-[480px]/value:order-last', '@max-[480px]/value:w-full']))
    expect(root.textContent!.split('The text is JSON.')).toHaveLength(2)
  })

  // Fails without: a value too large for rows drawn as the JSON view draws it, with no switch.
  it('draws a text of 2,001 items laid out under its line, with no switch', () => {
    const root = draw(JSON.stringify(Array.from({ length: 2_001 }, () => 1)), { whole: true })

    expect(root.querySelector('[role="radiogroup"]')).toBeNull()
    expect(root.querySelector('dl, ol')).toBeNull()
    expect(words(root)).toContain('Shown as it is stored, laid out.')
    expect(root.querySelector('pre')!.textContent!.split('\n')).toHaveLength(2_003)
  })

  // Fails without: a stored value too large for rows drawn by the block of JSON.
  it('draws a stored value of 2,001 fields as JSON', () => {
    const root = draw(Object.fromEntries(Array.from({ length: 2_001 }, (_, at) => [`f${at}`, at])))

    expect(root.querySelector('[role="radiogroup"]')).toBeNull()
    expect(root.querySelector('dl')).toBeNull()
    expect(root.querySelector('pre')).not.toBeNull()
  })

  // Fails without: nothing to switch between where a value holds nothing.
  it.each([[[]], [{}]])('says %j is empty, with no switch', (value) => {
    const root = draw(value)

    expect(words(root)).toContain('empty')
    expect(root.querySelector('[role="radiogroup"]')).toBeNull()
  })

  // Fails without: a value that holds nothing said to be empty under "JSON" too, where there is no switch to turn back.
  it.each([[[]], [{}]])('says %j is empty where "JSON" is the chosen view', (value) => {
    localStorage.setItem('plexus:value-view', 'json')
    const root = draw(value)

    expect(words(root)).toContain('empty')
    expect(root.querySelector('pre')).toBeNull()
  })

  // Fails without: a text laid out for a box that scrolls it, left whole.
  it('shows a laid out text of more than 20 lines whole where whole', async () => {
    const root = draw(JSON.stringify(Array.from({ length: 30 }, (_, at) => at)), { whole: true })

    await press(root, 'JSON')

    expect(root.querySelector('pre')!.textContent!.split('\n')).toHaveLength(32)
    expect(buttons(root, 'Show all 32 lines')).toHaveLength(0)
  })

  // Fails without: nothing handed to "Copy" to select where the text shown is laid out and not the stored one.
  it('selects nothing of a laid out text where there is no clipboard', async () => {
    vi.stubGlobal('navigator', {})
    const selected: string[] = []
    document.execCommand = () => selected.push(window.getSelection()!.toString()) > 0
    const root = draw('{"a": 1}')

    await press(root, 'JSON')
    await settle()
    await copy(root)

    expect(selected).not.toContain(root.querySelector('pre')!.textContent)
    expect(words(root.querySelector('[role="status"]')!)).toBe('It could not be copied here: select it and copy it.')
  })

  // Fails without: a long name in the line over the fields breaking inside its box.
  it('wraps the line that names a long field', () => {
    const root = draw({ ['x'.repeat(200)]: '{"a": 1}' })

    expect([...root.querySelectorAll('p')].find((line) => words(line).includes('holds JSON'))!.className).toContain('overflow-wrap:anywhere')
  })

  // Fails without: a viewer that reads nothing from the server.
  it('asks the server for nothing', async () => {
    const fetched = vi.fn()
    vi.stubGlobal('fetch', fetched)
    const root = draw({ a: '[1]' })

    await press(root, 'JSON')

    expect(fetched).not.toHaveBeenCalled()
  })
})
