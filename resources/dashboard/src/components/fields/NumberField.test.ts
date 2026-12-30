import { describe, expect, it } from 'vitest'
import { h } from 'vue'
import { boxes, invalidSentences, mountsApps, settle, type } from '../../testing'
import NumberField from './NumberField.vue'

const { mount } = mountsApps()

describe('NumberField that takes whole numbers', () => {
  // Fails without: a number that is not whole, one no page can hold exactly and an emptied box refused, not sent.
  it('refuses what is no whole number and sends one that is', async () => {
    const sent: unknown[] = []
    const { root } = mount({
      render: () =>
        h(NumberField, {
          field: { key: 'first', label: 'How many', kind: 'number' },
          value: 10,
          id: 'first',
          describedBy: '',
          min: 1,
          whole: true,
          onUpdate: (next: unknown) => sent.push(next),
        }),
    })
    await settle()
    const box = boxes(root)[0]!
    const said: unknown[] = []

    for (const text of ['2.5', '1e21', '', '0.5', '3']) {
      await type(box, text)
      said.push(invalidSentences(root))
    }

    const refused = ['This is not a whole number.']

    expect(said).toEqual([refused, refused, refused, ['This is not a number of 1 or more.'], []])
    expect(sent).toEqual([3])
  })
})
