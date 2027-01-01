import { beforeEach, describe, expect, it, vi } from 'vitest'
import { h, nextTick } from 'vue'
import { ApiError } from '../api'
import type { StartSource } from '../startFields'
import type { FlowStart } from '../types'
import FillFromStart from './FillFromStart.vue'
import { mountsApps } from '../testing'

const { get } = vi.hoisted(() => ({ get: vi.fn() }))

vi.mock('../api', async (original) => ({ ...(await original<typeof import('../api')>()), get }))

const START: FlowStart = { at: '2026-12-16T09:12:00Z', by: 'manual', version: 5, source: null, event: null, subject: null, input: { order: 1042, tone: 'warm' } }

beforeEach(() => {
  get.mockReset()
})

const { mount, unmount } = mountsApps()

/** The choice drawn once the read has answered, with each fill it emitted. */
async function drawn(starts: FlowStart[] | Error, kind: 'firing' | 'run' = 'run', source: StartSource | null = null): Promise<{ root: HTMLElement; filled: Record<string, unknown>[] }> {
  if (starts instanceof Error) {
    get.mockRejectedValue(starts)
  } else {
    get.mockResolvedValue({ starts })
  }

  const filled: Record<string, unknown>[] = []
  const { root } = mount({ render: () => h(FillFromStart, { id: 'fill', slug: 'order-note', kind, source, onFill: (input: Record<string, unknown>) => filled.push(input) }) })
  await vi.waitFor(() => expect(get).toHaveBeenCalled())
  await nextTick()
  await nextTick()

  return { root, filled }
}

const choiceOf = (root: HTMLElement): HTMLSelectElement | null => root.querySelector('select')

describe('FillFromStart', () => {
  // Fails without: the read of the flow's starts and the words of each, by how it started.
  it("names each run by its time, how it started and its version, under its label and help", async () => {
    const { root } = await drawn([START, { ...START, at: '2026-12-16T07:00:00Z', by: 'schedule' }, { ...START, at: '2026-12-15T18:40:00Z', by: 'webhook', version: 4 }])
    const choice = choiceOf(root)!

    expect(get).toHaveBeenCalledWith('flows/order-note/starts')
    expect(root.querySelector(`label[for="${choice.id}"]`)?.textContent).toBe('Fill it from an earlier run')
    expect([...choice.options].filter((option) => option.value !== '').map((option) => option.textContent)).toEqual([
      '16 Dec 09:12, by hand, version 5',
      '16 Dec 07:00, at a time, version 5',
      '15 Dec 18:40, by a webhook, version 4',
    ])
    expect(document.getElementById(choice.getAttribute('aria-describedby')!)?.textContent).toBe(
      "This flow's runs that kept what they were given, newest first. The fields below take what it was given.",
    )
  })

  // Fails without: `draft` in HOW.
  it("names a draft's run as one from the editor", async () => {
    const { root } = await drawn([{ ...START, by: 'draft', version: 7 }])

    expect(choiceOf(root)!.options[1]!.textContent).toBe('16 Dec 09:12, from the editor, version 7')
  })

  // Fails without: `mcp` in HOW.
  it('names a run that an outside agent started', async () => {
    const { root } = await drawn([{ ...START, by: 'mcp' }])

    expect(choiceOf(root)!.options[1]!.textContent).toBe('16 Dec 09:12, by an outside agent, version 5')
  })

  // Fails without: the words of an outside agent in a firing's line, which holds no source, event or subject.
  it("says of an outside agent's start in a firing that an agent made it", async () => {
    const { root } = await drawn([{ ...START, by: 'mcp' }], 'firing')

    expect(choiceOf(root)!.options[1]!.textContent).toBe('by an outside agent, 16 Dec 09:12')
  })

  // Fails without: the words of a run that another flow called, with the flow's slug and without it.
  it('names a run that a flow called by that flow, and as a call where the flow is not known', async () => {
    const called = { ...START, by: 'subflow', source: 'order-checker', version: 4 }
    const { root } = await drawn([called, { ...called, source: null, version: 3 }])

    expect([...choiceOf(root)!.options].slice(1).map((option) => option.textContent)).toEqual(['16 Dec 09:12, called by order-checker, version 4', '16 Dec 09:12, by a call, version 3'])
  })

  // Fails without: a choice emitting the chosen start's input.
  it('fills with what the chosen run was given', async () => {
    const { root, filled } = await drawn([START, { ...START, input: { order: 7 } }])
    const choice = choiceOf(root)!

    choice.value = '1'
    choice.dispatchEvent(new Event('change'))

    expect(filled).toEqual([{ order: 7 }])
  })

  // Fails without: a firing named by what the trigger caught, the parts it does not have left out, and its choice filling the form.
  it('names each firing by its event, its record and key, and its time, and fills with what it held', async () => {
    const record = { at: '2026-12-15T14:20:00Z', by: 'record', version: 4, source: 'order', event: 'updated', subject: '1042', input: { record: 'order', event: 'updated', key: '1042' } }
    const event = { at: '2026-12-15T09:05:00Z', by: 'event', version: null, source: 'order-paid', event: null, subject: null, input: { event: 'order-paid', fields: { order: 7 } } }
    const { root, filled } = await drawn([record, event], 'firing')
    const choice = choiceOf(root)!

    expect(root.querySelector(`label[for="${choice.id}"]`)?.textContent).toBe('Fill it from a firing')
    expect([...choice.options].filter((option) => option.value !== '').map((option) => option.textContent)).toEqual(['updated, order 1042, 15 Dec 14:20', 'order-paid, 15 Dec 09:05'])
    expect(document.getElementById(choice.getAttribute('aria-describedby')!)?.textContent).toBe("What this flow's trigger caught, newest first. The fields below take what it held.")

    choice.value = '1'
    choice.dispatchEvent(new Event('change'))

    expect(filled).toEqual([{ event: 'order-paid', fields: { order: 7 } }])
  })

  // Fails without: the end of a flow's run named by its run and how it ended, and by its flow where the trigger does not listen to that flow.
  it("names the end of a flow's run by the run, its flow where it is another than the trigger's, how it ended and its time", async () => {
    const start = { at: '2026-12-15T14:20:00Z', by: 'flow', version: null, source: 'order-follow-up', event: 'done', subject: '3', input: { flow: 'order-follow-up', run: 3 } }
    const { root } = await drawn([start, { ...start, source: 'digest', subject: '2' }], 'firing', { kind: 'flow', name: 'order-follow-up', named: [], on: ['done'] })

    expect([...choiceOf(root)!.options].slice(1).map((option) => option.textContent)).toEqual(['Run 3 ended done, 15 Dec 14:20', 'Run 2 of digest ended done, 15 Dec 14:20'])
  })

  // Fails without: nothing drawn where the read answers no start or is refused.
  it('draws nothing for an empty answer, nor for a refused read', async () => {
    expect((await drawn([], 'firing')).root.textContent).toBe('')
    unmount()
    document.body.innerHTML = ''

    expect((await drawn([])).root.textContent).toBe('')
    unmount()
    document.body.innerHTML = ''

    const refused = await drawn(new ApiError(403))

    expect(refused.root.textContent).toBe('')
    expect(choiceOf(refused.root)).toBeNull()
  })

  // Fails without: a read that failed otherwise than by a refusal said as a failure, not drawn as nothing kept.
  it('says that the runs or the firings could not be read where the read fails', async () => {
    expect((await drawn(new ApiError(500))).root.textContent).toBe('The earlier runs could not be read. Fill the fields by hand, or reload the page.')
    unmount()
    document.body.innerHTML = ''

    const firing = await drawn(new TypeError('Failed to fetch'), 'firing')

    expect(firing.root.textContent).toBe("What this flow's trigger caught could not be read. Fill the fields by hand, or reload the page.")
    expect(choiceOf(firing.root)).toBeNull()
  })
})
