// @vitest-environment jsdom
import { describe, expect, it, vi } from 'vitest'
import { h, nextTick, shallowRef } from 'vue'
import { LinkStub, mountsApps, words } from '../testing'
import type { RunDetail, RunStep } from '../types'
import EditorRunLine from './EditorRunLine.vue'

const run = (status: string) => ({ id: 412, status, expired: false, failure: null, failed_steps: 0, version: { id: 42, number: 1, hash: 'abc' } }) as RunDetail
const WORKING = { sequence: 3, node_id: 'write_report' } as RunStep

const { mount } = mountsApps()

describe('EditorRunLine', () => {
  // Fails without: the line over the editor's drawing, in its order: status, run, what it does now, the link and the button.
  it('says which run is shown and what it does', async () => {
    const shown = shallowRef(run('running'))
    const clear = vi.fn()
    const { root } = mount({ render: () => h(EditorRunLine, { asked: { run: 412, number: 1 }, run: shown.value, told: shown.value, unread: null, failedAt: null, readAt: null, working: WORKING, workingMs: 4_000, waitingStep: null, onClear: clear }) }, { before: (app) => app.component('RouterLink', LinkStub) })
    const line = root.firstElementChild!
    const told = line.querySelector('[aria-label="The run\'s status"]')!

    expect([...line.querySelectorAll(':scope > span:first-child, :scope > p:first-of-type, a, button')].map(words)).toEqual(['Running', 'Run 412 of version 1. Now running: step 3, write_report, for 4 s.', 'Open the run', 'Clear the marks'])
    expect(line.querySelector('a')!.getAttribute('href')).toBe('/runs/412')
    expect([told.getAttribute('aria-label'), told.textContent]).toEqual(["The run's status", ''])

    line.querySelector<HTMLButtonElement>('button')!.click()
    expect(clear).toHaveBeenCalled()

    shown.value = run('done')
    await nextTick()
    expect(told.textContent).toBe('Run 412 is now Done.')
  })

  // Fails without: the line saying that what it shows may be out of date, once a quiet reading failed.
  it('says when it read the run that it cannot read again', () => {
    const { root } = mount({ render: () => h(EditorRunLine, { asked: { run: 412, number: 1 }, run: run('running'), told: run('running'), unread: null, failedAt: new Date(), readAt: new Date('2026-12-13T10:42:00Z'), working: WORKING, workingMs: 4_000, waitingStep: null }) }, { before: (app) => app.component('RouterLink', LinkStub) })

    expect(words(root.firstElementChild!.querySelector('[aria-live="polite"]')!)).toMatch(/^What this page shows was read at .+\. Reading it again failed, so it may be out of date\.$/)
  })

  // Fails without: the run named by its number before it is read, with no status, and the built sentence where it cannot be.
  it('names the run before it is read, and says why it is not', () => {
    const { root } = mount({ render: () => h(EditorRunLine, { asked: { run: 412, number: 1 }, run: null, told: null, unread: 'failed', failedAt: null, readAt: null, working: null, workingMs: null, waitingStep: null }) }, { before: (app) => app.component('RouterLink', LinkStub) })
    const line = root.firstElementChild!

    expect(words(line.querySelector('p')!)).toBe('Run 412 of version 1.')
    expect(line.querySelector('svg')).toBeNull()
    expect(line.querySelector('a')!.getAttribute('href')).toBe('/runs/412')
    expect(line.textContent).toContain('This run could not be read yet. The dashboard tries again by itself.')
  })
})
