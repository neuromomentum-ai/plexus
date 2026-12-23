import { describe, expect, it } from 'vitest'
import { h, nextTick } from 'vue'
import ErrorLine from './ErrorLine.vue'
import { mountsApps, words } from '../testing'

const { mount } = mountsApps()

async function shown(props: Record<string, string | boolean>): Promise<HTMLElement> {
  const { root } = mount({ render: () => h(ErrorLine, props, () => 'Choose a flow file.') })
  await nextTick()

  return root
}

describe('ErrorLine', () => {
  // Fails without: the words drawn beside the triangle, with the id and the role the place gives it.
  it('draws the words with the id and the role it is given', async () => {
    const line = (await shown({ id: 'the-error', role: 'alert' })).querySelector('p')!

    expect(words(line)).toBe('Choose a flow file.')
    expect(line.id).toBe('the-error')
    expect(line.getAttribute('role')).toBe('alert')
    expect(line.querySelector('svg')?.getAttribute('aria-hidden')).toBe('true')
  })

  // Fails without: a line drawn with no role and no id says neither.
  it('says no role and no id when it has none', async () => {
    const line = (await shown({})).querySelector('p')!

    expect(line.hasAttribute('role')).toBe(false)
    expect(line.hasAttribute('id')).toBe(false)
  })

  // Fails without: the sentence is drawn with a mark when `bare`, or the id and role the place gives it do not reach the line.
  it('draws the words with no mark and the id and role it is given when bare', async () => {
    const line = (await shown({ id: 'x-problem', role: 'alert', bare: true })).querySelector('p')!

    expect(words(line)).toBe('Choose a flow file.')
    expect(line.id).toBe('x-problem')
    expect(line.getAttribute('role')).toBe('alert')
    expect(line.querySelector('svg')).toBeNull()
  })
})
