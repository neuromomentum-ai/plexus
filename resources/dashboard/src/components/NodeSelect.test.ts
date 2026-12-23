import { describe, expect, it } from 'vitest'
import { h, nextTick } from 'vue'
import NodeSelect from './NodeSelect.vue'
import { choose, mountsApps } from '../testing'

const { mount } = mountsApps()

async function drawn(props: { value: string; nodes: { outputs: string[]; others: string[] } | string[]; disabled?: boolean; bare?: boolean }): Promise<{ select: HTMLSelectElement; sent: string[] }> {
  const sent: string[] = []
  const { root } = mount({
    render: () => h(NodeSelect, { id: 'node', none: 'Nobody', stored: 'Stored in this node', lacking: 'not a node of this graph', ...props, onUpdate: (id: string) => sent.push(id) }),
  })
  await nextTick()

  return { select: root.querySelector('select')!, sent }
}

/** Each option's words, under the heading it stands under, if any. */
const options = (select: HTMLSelectElement): string[] =>
  [...select.options].map((option) => [option.parentElement instanceof HTMLOptGroupElement ? option.parentElement.label : null, option.textContent?.trim()].filter((part) => part !== null).join(': '))

describe('NodeSelect', () => {
  // Fails without: the words of choosing none first, then the nodes in the order given, each sent by its id.
  it('offers none first, then the nodes, and sends what is chosen', async () => {
    const { select, sent } = await drawn({ value: 'draft', nodes: ['draft', 'review'] })

    expect(options(select)).toEqual(['Nobody', 'draft', 'review'])
    expect(select.value).toBe('draft')

    await choose(select, 'review')
    await choose(select, '')
    expect(sent).toEqual(['review', ''])
  })

  // Fails without: the two headings, the output nodes under the first.
  it('sets the nodes under their headings where they are given in two lists', async () => {
    const { select } = await drawn({ value: '', nodes: { outputs: ['reply'], others: ['draft', 'review'] } })

    expect(options(select)).toEqual(['Nobody', 'Output nodes: reply', 'Other nodes: draft', 'Other nodes: review'])
    expect(select.value).toBe('')
  })

  // Fails without: a stored id that is none of the nodes kept chosen under its heading, with the words of what it lacks.
  it('keeps a stored id the nodes do not hold, said so, and sends nothing for it', async () => {
    const { select, sent } = await drawn({ value: 'gone', nodes: ['draft'] })

    expect(options(select)).toEqual(['Nobody', 'draft', 'Stored in this node: gone (not a node of this graph)'])
    expect(select.value).toBe('gone')
    expect(sent).toEqual([])
  })

  // Fails without: a caller that says the stored id elsewhere still gets the words of what it lacks inside the option.
  it('keeps a stored id bare when it is asked to', async () => {
    const { select } = await drawn({ value: 'gone', nodes: ['draft'], bare: true })

    expect(options(select)).toEqual(['Nobody', 'draft', 'Stored in this node: gone'])
  })

  // Fails without: a choice that may not be changed turned off.
  it('is off when it is disabled', async () => {
    const { select } = await drawn({ value: '', nodes: ['draft'], disabled: true })

    expect(select.disabled).toBe(true)
  })
})
