import { describe, expect, it } from 'vitest'
import { h } from 'vue'
import type { Compared } from '../../values/cases'
import { boxes, choose, mountsApps, settle, type } from '../../testing'
import ComparedValue from './ComparedValue.vue'

const { mount } = mountsApps()

async function drawn(value: Compared): Promise<{ root: HTMLElement; sent: unknown[] }> {
  const sent: unknown[] = []
  const { root } = mount({
    render: () =>
      h(ComparedValue, {
        id: 'value',
        label: 'Value',
        value,
        kinds: [
          { value: 'string', label: 'Text' },
          { value: 'number', label: 'Number' },
        ],
        fixed: null,
        emptyText: true,
        onUpdate: (next: unknown) => sent.push(next),
        onInvalid: (invalid: boolean) => sent.push({ invalid }),
      }),
  })
  await settle()

  return { root, sent }
}

describe('ComparedValue where an empty text is a value', () => {
  // Fails without: the empty text given and nothing said when another kind with nothing typed is turned to Text.
  it('gives the empty text for the kind Text with nothing typed', async () => {
    const { root, sent } = await drawn(7)

    await type(boxes(root)[0]!, '')
    await choose(root.querySelector('select')!, 'string')

    expect(sent).toEqual([{ invalid: true }, { invalid: false }, ''])
    expect(root.querySelector('[role=alert]')).toBeNull()
  })
})
