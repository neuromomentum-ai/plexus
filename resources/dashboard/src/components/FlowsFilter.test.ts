import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { h, ref } from 'vue'
import FlowsFilter from './FlowsFilter.vue'
import type { FlowsAsked } from '../flows/listed'
import { button, mountsApps, settle, type, words } from '../testing'

const { mount, unmount } = mountsApps()

const COUNTS = { all: 53, active: 32, inactive: 21, failed: 6 }

/** The row over an address that the test moves by hand, as late as it likes. */
function drawn(start: Partial<FlowsAsked> = {}) {
  const asked = ref<FlowsAsked>({ typed: '', of: 'all', rows: 20, ...start })
  const sent: FlowsAsked[] = []
  const { root } = mount({ render: () => h(FlowsFilter, { asked: asked.value, counts: COUNTS, found: 6, all: 53, onAsk: (one: FlowsAsked) => sent.push(one) }) })
  const field = root.querySelector<HTMLInputElement>('input[type="search"]')!
  const arrives = async (typed: string): Promise<void> => {
    asked.value = { ...asked.value, typed }
    await settle()
  }

  const typedIn = async (...texts: string[]): Promise<void> => {
    for (const text of texts) {
      await type(field, text)
    }
  }

  return { root, field, sent, arrives, typedIn }
}

/** Lets the time between two asks of typed keys pass. */
const pause = (): Promise<unknown> => vi.advanceTimersByTimeAsync(350)

describe('FlowsFilter', () => {
  beforeEach(() => {
    vi.useFakeTimers()
  })

  afterEach(() => {
    vi.useRealTimers()
  })

  // Fails without: the four buttons with what each holds, the chosen one pressed, and how many are listed.
  it('says what each button holds, presses the chosen one and says how many are listed', () => {
    const { root } = drawn({ of: 'active' })
    const all = [...root.querySelectorAll('[role="group"][aria-label="Which flows are listed"] button')]

    expect(all.map(words)).toEqual(['All 53', 'Active 32', 'No active version 21', 'With failed runs 6'])
    expect(all.map((one) => one.getAttribute('aria-pressed'))).toEqual(['false', 'true', 'false', 'false'])
    expect(words(root.querySelector('[role="status"]'))).toBe('6 of 53 flows')
  })

  // Fails without: another button asked for with the text of the field and twenty rows again.
  it('asks for another button with what the field holds and twenty rows', async () => {
    const { root, field, sent } = drawn({ rows: 40 })

    await type(field, 'news')
    button(root, 'Active 32').click()

    expect(sent).toEqual([
      { typed: 'news', of: 'all', rows: 20 },
      { typed: 'news', of: 'active', rows: 20 },
    ])

    button(root, 'All 53').click()

    expect(sent).toHaveLength(2)
  })

  // Fails without: one ask in 350 ms while one types, and the last text asked for at the end of that time.
  it('asks at once for a first key and once more for the keys of the 350 ms after it', async () => {
    const { typedIn, sent } = drawn()
    const asked = () => sent.map((one) => one.typed)

    await typedIn('n', 'ne', 'new')
    await vi.advanceTimersByTimeAsync(349)

    expect(asked()).toEqual(['n'])

    await vi.advanceTimersByTimeAsync(1)

    expect(asked()).toEqual(['n', 'new'])

    await typedIn('news')
    await pause()

    expect(asked()).toEqual(['n', 'new', 'news'])

    await pause()
    await typedIn('new')

    expect(asked()).toEqual(['n', 'new', 'news', 'new'])
  })

  // Fails without: a press of a button that asks with the field's text and drops the ask that waits.
  it('drops the waiting ask when a button is pressed', async () => {
    const { root, typedIn, sent } = drawn()

    await typedIn('n', 'ne')
    button(root, 'Active 32').click()
    await pause()

    expect(sent).toEqual([
      { typed: 'n', of: 'all', rows: 20 },
      { typed: 'ne', of: 'active', rows: 20 },
    ])
  })

  // Fails without: the pause's timer cleared with the row, so that none runs on for a page that was left.
  it('leaves no timer running once the page is left', async () => {
    const { typedIn } = drawn()

    await typedIn('n', 'ne')
    expect(vi.getTimerCount()).toBe(1)
    unmount()

    expect(vi.getTimerCount()).toBe(0)
  })

  // Fails without: an address that arrives after a later key leaving the field as typed.
  it('keeps what was typed when the address of an earlier key arrives late', async () => {
    const { field, arrives, typedIn } = drawn()

    await typedIn('n', 'ne')
    await pause()
    await typedIn('new')
    await arrives('n')

    expect(field.value).toBe('new')

    await arrives('ne')

    expect(field.value).toBe('new')
  })

  // Fails without: the text a button asked for known as the field's own when its address arrives.
  it('keeps what was typed after a press when the address of the press arrives', async () => {
    const { root, field, arrives, typedIn } = drawn()

    await typedIn('n', 'ne')
    button(root, 'Active 32').click()
    await typedIn('new')
    await arrives('ne')

    expect(field.value).toBe('new')
  })

  // Fails without: a text that was not sent from here, from Back or a link, taken into the field with no ask after it.
  it('takes a text of the address that the field did not send, and drops the waiting ask', async () => {
    const { field, sent, arrives, typedIn } = drawn({ typed: 'news' })

    expect(field.value).toBe('news')

    await typedIn('a', 'ab')
    await arrives('')
    await pause()

    expect(field.value).toBe('')
    expect(sent).toHaveLength(1)
  })

  // Fails without: a key taken back before its address came leaving nothing to wait for.
  it('waits for no address once the field is back at what the address holds', async () => {
    const { field, arrives, typedIn } = drawn()

    await typedIn('x', '')
    await pause()
    await arrives('x')

    expect(field.value).toBe('x')
  })
})
