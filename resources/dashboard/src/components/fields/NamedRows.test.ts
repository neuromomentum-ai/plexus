import { describe, expect, it } from 'vitest'
import { h, nextTick } from 'vue'
import { mountsApps, press } from '../../testing'
import NamedRows from './NamedRows.vue'

const { mount } = mountsApps()

async function drawn(
  names: string[],
  problems: string[] = [],
  key = 'data',
): Promise<{ root: HTMLElement; sent: unknown[] }> {
  const rows = names.map((name, index) => ({ key: index + 1, name }))
  const sent: unknown[] = []
  const { root } = mount({
    render: () =>
      h(
        NamedRows,
        {
          field: { key, label: 'Data' },
          id: 'data',
          rows,
          problems,
          describedBy: '',
          onName: (key: number, name: string) => sent.push(['name', key, name]),
          onRemove: (index: number) => sent.push(['remove', index]),
          onAdd: () => sent.push(['add']),
        },
        { default: ({ row }: { row: { name: string } }) => h('span', `value of ${row.name}`) },
      ),
  })
  await nextTick()

  return { root, sent }
}

const boxes = (root: HTMLElement): HTMLElement[] => [...root.querySelectorAll('fieldset')]
const lines = (box: HTMLElement): string[] =>
  [...box.querySelectorAll('[role=alert]')].map((line) => line.textContent!.trim())

describe('NamedRows', () => {
  // Fails without: a box a row under its name, or New value, holding the slot's content for that row.
  it('draws each row under its name with its value', async () => {
    const { root } = await drawn(['order', ''])

    expect(boxes(root).map((box) => box.querySelector('legend')!.textContent!.trim())).toEqual(['order', 'New value'])
    expect(boxes(root)[0]!.textContent).toContain('value of order')
    expect(boxes(root).map((box) => box.querySelector('input')!.value)).toEqual(['order', ''])
  })

  // Fails without: a name twice said under the later row, and the server's sentence of the name at the first row alone.
  it('says under a row its name twice and its problems', async () => {
    const problems = ['data.order is bad', 'data.orders is bad', 'data. is bad']
    const { root } = await drawn(['order', 'order', 'tags', ''], problems)

    const later = ['Two values are named order.']
    const invalid = boxes(root).map((box) => box.querySelector('input')!.getAttribute('aria-invalid'))

    expect(boxes(root).map(lines)).toEqual([['data.order is bad'], later, [], []])
    expect(invalid).toEqual(['true', 'true', null, null])
  })

  // Fails without: a problem given to the longest name it starts with, not to a name that name begins with.
  it('says a problem under the row it names and not under one whose name it only begins with', async () => {
    const problem = 'values.my title is not a name of a letter or _ and then letters, digits or _'
    const { root } = await drawn(['my', 'my title'], [problem], 'values')

    const invalid = boxes(root).map((box) => box.querySelector('input')!.getAttribute('aria-invalid'))

    expect(boxes(root).map(lines)).toEqual([[], [problem]])
    expect(invalid).toEqual([null, 'true'])
  })

  // Fails without: the typed name, the removed row and a new one told to the field that owns the rows.
  it('tells of a typed name, of Remove and of Add a value', async () => {
    const { root, sent } = await drawn(['order', 'tags'])
    const box = boxes(root)[1]!.querySelector('input')!

    box.value = 'item'
    box.dispatchEvent(new Event('input'))
    await press(boxes(root)[1]!, 'Remove')
    await press(root, 'Add a value')

    expect(sent).toEqual([['name', 2, 'item'], ['remove', 1], ['add']])
  })
})
