import { describe, expect, it } from 'vitest'
import { h, nextTick } from 'vue'
import WarningNote from './WarningNote.vue'
import { words, mountsApps } from '../testing'

const { mount } = mountsApps()

async function shown(props: { max?: '70ch' | '80ch' }): Promise<HTMLElement> {
  const { root } = mount({ render: () => h(WarningNote, props, () => 'No document yet.') })
  await nextTick()

  return root
}

describe('WarningNote', () => {
  // Fails without: the words drawn beside the 16 px triangle, the line stopping at the width it is given.
  it('draws the words and stops at the width it is given', async () => {
    const line = (await shown({ max: '70ch' })).querySelector('p')!

    expect(words(line)).toBe('No document yet.')
    expect(line.querySelector('svg')?.getAttribute('width')).toBe('16')
    expect(line.classList.contains('max-w-[70ch]')).toBe(true)
  })

  // Fails without: a line given no width carries no width class.
  it('stops at no width when it is given none', async () => {
    const line = (await shown({})).querySelector('p')!

    expect([...line.classList].some((one) => one.startsWith('max-w-'))).toBe(false)
  })
})
