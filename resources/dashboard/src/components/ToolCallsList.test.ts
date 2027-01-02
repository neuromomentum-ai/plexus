// @vitest-environment jsdom
import { describe, expect, it } from 'vitest'
import { h } from 'vue'
import { mountsApps, words } from '../testing'
import type { StepToolCall } from '../tools/types'
import ToolCallsList from './ToolCallsList.vue'

const { mount } = mountsApps()
const call = (more: Partial<StepToolCall> = {}): StepToolCall => ({ name: 'look_up', arguments: { topic: 'a' }, result: 'Found.', failed: false, refused: null, cost_usd: null, duration_ms: 1310, most_calls: null, ...more })
const drawn = (calls: StepToolCall[]): HTMLElement => mount({ render: () => h(ToolCallsList, { calls }) }).root

describe('ToolCallsList', () => {
  // Fails without: each call in its order under the heading, with its number, its name, its arguments and what it gave.
  it('lists the calls in the order made', () => {
    const root = drawn([call({ cost_usd: '0.002000' }), call({ name: 'find_orders', arguments: null, result: null })])

    expect(words(root.querySelector('h3')!)).toBe('Tools it called')
    expect([...root.querySelectorAll('li')].map(words)).toEqual(['1 look_up 1.31 s · counted as 0.002 USD topic: a Found.', '2 find_orders 1.31 s'])
  })

  // Fails without: a failed and a refused call marked, and the text an evaluation gave after its sentence.
  it('says of a call that failed or was not made', () => {
    const [failed, refused, answered] = [...drawn([call({ failed: true, result: null }), call({ refused: 'limit', most_calls: 1, result: null }), call({ refused: 'evaluation', result: 'The message was sent.' })]).querySelectorAll('li')]

    expect(words(failed)).toContain('The tool failed. The model was told so and went on.')
    expect(failed!.querySelector('svg')).not.toBeNull()
    expect(failed!.querySelector('svg path')).not.toBeNull()
    expect(words(refused)).toContain('look_up not called')
    expect(words(refused)).toContain('Not called: this tool may be called at most once in a run.')
    expect(refused!.querySelector('svg')).not.toBeNull()
    expect(words(answered)).toMatch(/The step was given this text instead: The message was sent\.$/)
    expect(answered!.querySelector('svg')).toBeNull()
  })

  // Fails without: the triangle every warning in a list's row has, and no dot, which marks what changed since a version.
  it('warns with the triangle of a row, never with the dot', () => {
    const root = drawn([call({ failed: true, result: null }), call({ refused: 'limit', most_calls: 2, result: null }), call({ result: null, duration_ms: null }), call({ refused: 'unread', result: null })])

    expect(root.querySelectorAll('svg path')).toHaveLength(4)
    expect(root.querySelector('svg circle')).toBeNull()
  })

  // Fails without: the calls in one frame with a line between them, and the time of a call kept whole where it goes under the name.
  it('frames the calls, a line between them, and keeps the time of a call in one piece', () => {
    const root = drawn([call({ cost_usd: '0.002000' }), call()])
    const rows = [...root.querySelectorAll('li')]

    expect(root.querySelector('ol')!.className).toContain('rounded-lg border border-solid border-line')
    expect(rows.map((row) => /border-t border-line .*first:border-t-0/.test(row.className))).toEqual([true, true])
    expect(rows[0]!.querySelector('code + span')!.className).toContain('inline-block')
  })

  // Fails without: the mark on a call the model asked for and no turn was left to run.
  it('marks a call with no result of which nothing else is known', () => {
    const row = drawn([call({ result: null, duration_ms: null })]).querySelector('li')!

    expect(words(row)).toBe('1 look_up topic: a It gave no result: the tool was not run, or it failed.')
    expect(row.querySelector('svg')).not.toBeNull()
  })
})
