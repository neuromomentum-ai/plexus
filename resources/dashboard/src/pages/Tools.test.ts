import { beforeEach, describe, expect, it, vi } from 'vitest'
import { ApiError } from '../api'
import { button, configuredAt, mountsApps, openPage, press, settleTimers, words } from '../testing'
import type { ToolsAnswer, ToolShown } from '../tools/types'

const { get, put } = vi.hoisted(() => ({ get: vi.fn(), put: vi.fn() }))

vi.mock('../api', async (original) => ({ ...(await original<typeof import('../api')>()), get, put }))

configuredAt()
const { router } = await import('../router')
const { mount } = mountsApps()

const tool = (name: string, more: Partial<ToolShown> = {}): ToolShown => ({ name, description: `What ${name} does.`, brought_by: [], arguments: [], limits: null, stamp: 'a', ...more })
const SET = { most_calls: 1, call_usd: null, evaluated: false, instead: 'Sent.', set_at: '2026-12-30T08:00:00Z' }
const TOOLS = [
  tool('look_up', { brought_by: ['draft-message', 'office-hours'], limits: SET, arguments: [{ name: 'topic', description: null, type: 'string', required: true }] }),
  tool('odd', { description: null, arguments: null }),
]

const answer = (more: Partial<ToolsAnswer> = {}): ToolsAnswer => ({ tools: TOOLS, migrated: true, can: { configure: true }, ...more })
const open = (more: Partial<ToolsAnswer> = {}): Promise<HTMLElement> => {
  get.mockResolvedValue(answer(more))

  return openPage(mount, router, '/tools')
}

beforeEach(() => {
  get.mockReset()
  put.mockReset()
})

describe('the page Tools', () => {
  // Fails without: each tool's name, what it does and takes, its limits with their day, and the skills that bring it
  it('lists every tool with its limits', async () => {
    const root = await open()

    expect(document.title).toBe('Tools · Plexus')
    expect(words(root.querySelector('h1')!)).toBe('Tools')
    expect(get).toHaveBeenCalledWith('tools', expect.anything())
    expect([...root.querySelectorAll('section li')].map((row) => [...row.querySelectorAll('h3, h3 + span, p')].map(words))).toEqual([
      ['look_up', 'Set here · 30 Dec', 'What look_up does.', 'Takes topic. Gives a text.', 'At most 1 call a run · not called in evaluations', 'Brought by draft-message and office-hours.'],
      ['odd', 'Its description cannot be read here.', 'What it takes cannot be read here. Gives a text.', 'No limit of its own.'],
    ])
    expect(root.querySelector('a[href$="/settings/changes"]')!.textContent!.trim()).toBe('Changes')
  })

  // Fails without: the line of the limits in the page's own weight and ink, whether a limit is set or none is.
  it('writes the limits of a tool as plain words, set or not', async () => {
    const root = await open()
    const lines = [...root.querySelectorAll('section li')].map((row) => [...row.querySelectorAll('p')].find((line) => /^(At most|No limit)/.test(words(line)))!)

    expect(lines.map(words)).toEqual(['At most 1 call a run · not called in evaluations', 'No limit of its own.'])
    expect(lines.map((line) => /font-medium|text-muted/.test(line.className))).toEqual([false, false])
  })

  it('says that none is registered', async () => {
    expect(words(await open({ tools: [] }))).toContain('None registered.')
  })

  // Fails without: what a reader may not do said before the list
  it('tells a reader what the gate allows', async () => {
    const said = 'You may read the tools; changing them is for one the configurePlexus gate allows.'

    expect(words(await open())).not.toContain(said)
    expect(words(await open({ can: { configure: false } }))).toContain(said)
  })

  // Fails without: the missing tables said in place of what the gate allows
  it('says that the tables are missing', async () => {
    const said = words(await open({ migrated: false, can: { configure: false } }))

    expect(said).toContain('The limits of tools need tables that are not in this database yet. Run php artisan migrate.')
    expect(said).not.toContain('You may read the tools')
  })

  const edit = (root: HTMLElement): HTMLButtonElement => root.querySelector<HTMLButtonElement>('button[aria-label="Edit look_up"]')!

  // Fails without: the button of one who may configure alone, and of none while the tables are missing
  it('offers Edit to whom the gate allows', async () => {
    expect(words(edit(await open()))).toBe('Edit')
    expect(edit(await open({ can: { configure: false } }))).toBeNull()
    expect(edit(await open({ migrated: false }))).toBeNull()
  })

  // Fails without: the row as the save left it, the sentence said and the focus back on the row's button
  it('shows the limits saved, says so and gives the focus back', async () => {
    const root = await open()
    put.mockResolvedValue({ saved: true, tool: tool('look_up', { limits: { ...SET, most_calls: 2, evaluated: true }, stamp: 'b' }) })
    edit(root).focus()
    edit(root).click()
    await settleTimers(2)
    await press(root, 'Save the limits')
    await settleTimers(2)

    expect(words(root.querySelector('section li'))).toContain('At most 2 calls a run')
    expect(words(root.querySelector('section [role=status]'))).toBe('The limits of look_up are saved.')
    expect(document.activeElement).toBe(edit(root))
  })

  // Fails without: a stale save said on the page, and the list read again by its button
  it('says a stale save and reads the limits again', async () => {
    const root = await open()
    put.mockRejectedValue(new ApiError(409, null, {}))
    edit(root).click()
    await settleTimers(2)
    await press(root, 'Save the limits')
    await settleTimers(2)
    const alert = root.querySelector<HTMLElement>('[role=alert]')!
    expect(words(alert)).toContain('The limits of this tool have been changed since the page read them: read them again.')
    expect(document.activeElement).toBe(alert)

    get.mockResolvedValue(answer({ tools: [tool('look_up')] }))
    button(root, 'Read them again').click()
    await settleTimers(3)
    expect(root.querySelector('[role=alert]')).toBeNull()
    expect(words(root.querySelector('section li'))).toContain('No limit of its own.')
  })
})
