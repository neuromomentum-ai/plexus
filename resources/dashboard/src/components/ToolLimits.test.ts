import { beforeEach, describe, expect, it, vi } from 'vitest'
import { h, nextTick, ref } from 'vue'
import { ApiError } from '../api'
import { boxes, control, describing, labelled, mountsApps, press, settleTimers, type, words } from '../testing'
import type { ToolShown } from '../tools/types'
import ToolLimits from './ToolLimits.vue'

const { put } = vi.hoisted(() => ({ put: vi.fn() }))

vi.mock('../api', async (original) => ({ ...(await original<typeof import('../api')>()), put }))

const CALLS = 'The most calls in one run'
const USD = 'A call counts as, USD'
const INSTEAD = 'The text its step is given instead'
const SAVE = 'Save the limits'

const tool = (limits: Partial<NonNullable<ToolShown['limits']>> | null = null): ToolShown => ({
  name: 'look_up', description: null, brought_by: [], arguments: [], stamp: 'stamp-1',
  limits: limits === null ? null : { most_calls: null, call_usd: null, evaluated: true, instead: null, set_at: '2026-12-30T08:00:00Z', ...limits },
})

const { mount } = mountsApps()
const saved = vi.fn()
const stale = vi.fn()

beforeEach(() => {
  put.mockReset()
  saved.mockReset()
  stale.mockReset()
})

async function opened(given: ToolShown): Promise<HTMLElement> {
  const dialog = ref<InstanceType<typeof ToolLimits> | null>(null)
  const { root } = mount({ setup: () => () => h(ToolLimits, { ref: dialog, onSaved: saved, onStale: stale }) })
  await nextTick()
  await dialog.value!.open(given)
  await settleTimers(1)

  return root
}

const tick = async (root: HTMLElement): Promise<void> => {
  boxes(root).find((box) => box.type === 'checkbox')!.click()
  await nextTick()
}
const isOpen = (root: HTMLElement): boolean => root.querySelector('form') !== null

describe("the window of a tool's limits", () => {
  // Fails without: what stands over the calls shown as it is, with the focus on the first field
  it('opens empty where nothing is set, and with each limit as it was typed', async () => {
    const root = await opened(tool())

    expect(words(root.querySelector('h2'))).toBe('The limits of look_up')
    expect(words(root)).toContain('What stands over every call of this tool, in every flow. What the tool does is the code\'s.')
    expect([control(root, CALLS).value, control(root, USD).value]).toEqual(['', ''])
    expect(labelled(root, INSTEAD)).toHaveLength(0)
    expect(document.activeElement).toBe(control(root, CALLS))

    const set = await opened(tool({ most_calls: 5, call_usd: 0.002, evaluated: false, instead: 'Sent.' }))
    expect([control(set, CALLS).value, control(set, USD).value, control(set, INSTEAD).value]).toEqual(['5', '0.002', 'Sent.'])
  })

  // Fails without: each fault at its field in place of its help, nothing sent, and the focus at the first
  it('says what is no number and a text left blank before anything is sent', async () => {
    const root = await opened(tool({ evaluated: false, instead: '  ' }))
    await type(control(root, CALLS), '0')
    await type(control(root, USD), 'cheap')
    expect(describing(root, control(root, CALLS))).toContain('Counted over the whole run.')

    await press(root, SAVE)

    expect(put).not.toHaveBeenCalled()
    expect(describing(root, control(root, CALLS))).toBe('Type a whole number from 1, or leave it empty.')
    expect(describing(root, control(root, USD))).toBe('Type a number from 0, or leave it empty.')
    expect(describing(root, control(root, INSTEAD))).toBe('Type the text its step is given while the tool is not called.')
    expect(document.activeElement).toBe(control(root, CALLS))

    await type(control(root, CALLS), '2')
    expect(describing(root, control(root, CALLS))).toContain('Counted over the whole run.')
    await press(root, SAVE)
    expect(document.activeElement).toBe(control(root, USD))
  })

  // Fails without: the four limits and the stamp sent, a text dropped while the tick is on, and the tool handed on
  it('sends the four limits, closes and hands on the tool as it stands', async () => {
    const after = tool({ most_calls: 2 })
    put.mockResolvedValue({ saved: true, tool: after })
    const root = await opened(tool({ call_usd: 0.5, evaluated: false, instead: 'Sent.' }))
    await type(control(root, CALLS), ' 2 ')
    await type(control(root, USD), '')
    await tick(root)
    await press(root, SAVE)
    await settleTimers(2)

    expect(put).toHaveBeenCalledWith('tools/look_up', { most_calls: 2, call_usd: null, evaluated: true, instead: null, stamp: 'stamp-1' })
    expect(saved).toHaveBeenCalledWith(after)
    expect(isOpen(root)).toBe(false)
  })

  // Fails without: the text typed kept while the window is open
  it('keeps a text typed when the tick is put back and taken off again', async () => {
    const root = await opened(tool())
    expect(words(root)).toContain('Take the tick off for a tool that should not act while a flow is evaluated.')
    await tick(root)
    expect(words(root)).toContain('Off: an evaluation does not call the tool, and nothing is counted as spent.')
    await type(control(root, INSTEAD), 'The message was sent.')
    await tick(root)
    expect(labelled(root, INSTEAD)).toHaveLength(0)
    await tick(root)
    expect(control(root, INSTEAD).value).toBe('The message was sent.')
  })

  // Fails without: a refusal of a field said at the field, with the focus there
  it("says the server's refusal at its field", async () => {
    const sentence = 'most_calls must be a whole number from 1 to 1000000, or null.'
    put.mockRejectedValue(new ApiError(422, null, { message: 'The limits have problems.', problems: { most_calls: [sentence] } }))
    const root = await opened(tool())
    await type(control(root, CALLS), '2000000')
    await press(root, SAVE)
    await settleTimers(2)

    expect(describing(root, control(root, CALLS))).toBe(sentence)
    expect(document.activeElement).toBe(control(root, CALLS))
    expect(root.querySelector('[role=alert]')).toBeNull()
  })

  // Fails without: the window closed after a stale save, and left open with what was typed after an answer that never came
  it('hands a stale save to the page, and keeps what was typed where no answer came', async () => {
    const sentence = 'The limits of this tool have been changed since the page read them: read them again.'
    put.mockRejectedValueOnce(new ApiError(409, null, { message: sentence })).mockRejectedValueOnce(new TypeError('lost'))
    const root = await opened(tool())
    await press(root, SAVE)
    await settleTimers(2)
    expect(stale).toHaveBeenCalledWith(sentence)
    expect(isOpen(root)).toBe(false)

    const again = await opened(tool())
    await type(control(again, CALLS), '3')
    await press(again, SAVE)
    await settleTimers(2)
    const alert = again.querySelector<HTMLElement>('[role=alert]')!
    expect(words(alert)).toBe('No answer came: the limits may have been saved. Reload the page before saving them again.')
    expect(document.activeElement).toBe(alert)
    expect(control(again, CALLS).value).toBe('3')
  })
})
