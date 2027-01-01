import { describe, expect, it } from 'vitest'
import { h } from 'vue'
import ValueRows from './ValueRows.vue'
import { readValue } from '../output'
import { button, mountsApps, press, words } from '../testing'

const { mount } = mountsApps()

const draw = (value: unknown) => mount({ render: () => h(ValueRows, { read: readValue(value), label: 'Asked' }) }).root
const names = (root: ParentNode) => [...root.querySelectorAll('dt')].map(words)

describe('ValueRows', () => {
  // Fails without: a value's fields as rows, a key named twice among them, and a text that stays text.
  it('draws a row for each field, two for a key named twice, and never markup', () => {
    const read = readValue('{"a": "<b>x</b>", "a": 2}')
    const { root } = mount({ render: () => h(ValueRows, { read, label: 'Asked' }) })

    expect(names(root)).toEqual(['a', 'a'])
    expect([...root.querySelectorAll('dd')].map(words)).toEqual(['<b>x</b>', '2'])
    expect(root.querySelector('b')).toBeNull()
  })

  // Fails without: a text with nothing in it to see said in quotes, its line break too.
  it('draws an empty text and one of white space in quotes', () => {
    expect([...draw({ none: '', room: '  ', line: '\n' }).querySelectorAll('dd')].map((value) => value.textContent)).toEqual(['""', '"  "', '"\\n"'])
  })

  // Fails without: a list said by its length, its items numbered, each shown as any value is.
  it('says how many items a list has and numbers them', () => {
    const root = draw([{ title: 'One' }, { title: 'Two' }])
    const items = [...root.querySelectorAll('li')]

    expect(words(root)).toContain('2 items')
    expect(items.map((item) => words(item.firstElementChild!))).toEqual(['1', '2'])
    expect(items.map(names)).toEqual([['title'], ['title']])
    expect(items[1]!.querySelector('dd')!.textContent).toContain('Two')
  })

  // Fails without: fields under a name drawn as rows of their own, to any depth.
  it('draws fields under a name inside its value, three levels deep', () => {
    const root = draw({ a: { b: { c: 'deep' } } })

    expect(words(root.querySelector('dl > div > dd > dl > div > dd > dl > div > dd')!)).toBe('deep')
  })

  // Fails without: a long text among fields folded, its region named for the field and the value.
  it('folds a text of 942 characters and names its region', async () => {
    const root = draw({ body: 'b'.repeat(942) })

    await press(root, 'Show all 942 characters')

    expect(root.querySelector('[role="group"]')?.getAttribute('aria-label')).toBe('body, Asked')
  })

  // Fails without: the fields under a name standing in from it where a name stands over its value.
  it('indents the fields under a name, and no other value, in a narrow box', () => {
    const [nested, plain] = [...draw({ a: { b: 1 }, c: 2 }).querySelector('dl')!.querySelectorAll(':scope > div > dd')]

    expect(nested!.classList).toContain('@max-[480px]/value:pl-3')
    expect(plain!.classList).not.toContain('@max-[480px]/value:pl-3')
  })

  // Fails without: a long text in a list of fields named with the item it is in.
  it('names the region of a text in an item by its field, the item and the value', async () => {
    const root = draw({ sources: [{ body: 'b'.repeat(942) }] })

    await press(root, 'Show all 942 characters')

    expect(root.querySelector('[role="group"]')?.getAttribute('aria-label')).toBe('body, sources 1, Asked')
  })

  // Fails without: a field with no name said by two quotes.
  it('says a field named by nothing as two quotes', () => {
    expect(names(draw({ '': 1 }))).toEqual(['""'])
  })

  // Fails without: a text's line breaks kept.
  it('keeps the line breaks of a text', () => {
    const text = draw({ notes: 'One.\nTwo.' }).querySelector('dd p')!

    expect(text.textContent).toBe('One.\nTwo.')
    expect(text.className).toContain('whitespace-pre-wrap')
  })

  // Fails without: nothing to show said in words, so a row is never bare.
  it('says an empty list and object are empty, an empty text two quotes and null a muted "nothing"', () => {
    const root = draw({ list: [], object: {}, text: '', none: null })
    const values = [...root.querySelectorAll('dd')]

    expect(values.map(words)).toEqual(['empty', 'empty', '""', 'nothing'])
    expect(values[3]!.querySelector('.text-muted')).not.toBeNull()
  })

  // Fails without: a very long list held back past its first 50 items.
  it('shows 50 of 51 items until the rest are asked for', async () => {
    const root = draw(Array.from({ length: 51 }, (_, at) => `item ${at + 1}`))

    expect(root.querySelectorAll('li')).toHaveLength(50)

    await press(root, 'Show all 51 items')

    expect(root.querySelectorAll('li')).toHaveLength(51)
    expect(words(root.querySelectorAll('li')[50]!)).toContain('item 51')
    expect(button(root, 'Show less').getAttribute('aria-expanded')).toBe('true')
  })
})
