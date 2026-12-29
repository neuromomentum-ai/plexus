import { describe, expect, it, vi } from 'vitest'
import { h } from 'vue'
import { mountsApps, settle } from '../../testing'
import PairSwitch from './PairSwitch.vue'

const { mount } = mountsApps()

const SIDES = [{ value: 'good', words: 'A good example' }, { value: 'bad', words: 'A bad example' }] as const

function drawn(props: { side: 'good' | 'bad' | null; invalid?: boolean; describedby?: string }) {
  const turn = vi.fn()
  const { root } = mount({ render: () => h(PairSwitch, { id: 'pair', name: 'What it is', sides: SIDES, onTurn: turn, ...props }) })
  const radios = [...root.querySelectorAll<HTMLButtonElement>('[role="radio"]')]

  return { turn, group: root.querySelector('[role="radiogroup"]')!, radios }
}

describe('PairSwitch', () => {
  // Fails without: a side reads as chosen before either is, or Tab does not reach the group or stops at both.
  it('has neither side on while neither is chosen, and the first one in the order of Tab', () => {
    const { radios } = drawn({ side: null })

    expect(radios.map((one) => [one.textContent?.trim(), one.getAttribute('aria-checked'), one.tabIndex])).toEqual([
      ['A good example', 'false', 0],
      ['A bad example', 'false', -1],
    ])
  })

  // Fails without: an arrow from the first radio with nothing chosen turns to the first itself.
  it('turns to the other side by an arrow and focuses it', async () => {
    const { turn, radios } = drawn({ side: null })
    radios[0]!.dispatchEvent(new KeyboardEvent('keydown', { key: 'ArrowRight' }))
    await settle()

    expect(turn).toHaveBeenCalledExactlyOnceWith('bad')
    expect(document.activeElement).toBe(radios[1])
  })

  // Fails without: a click on the side that is on asks for the move again.
  it('says nothing of a click on the side that is on', () => {
    const { turn, radios } = drawn({ side: 'bad' })
    radios[1]!.click()

    expect(turn).not.toHaveBeenCalled()
  })

  // Fails without: a screen reader hears no sentence of what is wrong with the choice.
  it('marks the group as invalid and names what describes it', () => {
    const { group } = drawn({ side: null, invalid: true, describedby: 'said' })

    expect([group.getAttribute('aria-invalid'), group.getAttribute('aria-describedby'), group.getAttribute('aria-label')]).toEqual(['true', 'said', 'What it is'])
  })

  // Fails without: a switch that may stay as it is reads as required.
  it('is not said to be required unless the caller says so', () => {
    expect(drawn({ side: 'bad' }).group.hasAttribute('aria-required')).toBe(false)
  })
})
