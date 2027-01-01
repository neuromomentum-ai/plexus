import { describe, expect, it } from 'vitest'
import { h } from 'vue'
import ItsRuns from './ItsRuns.vue'
import { LinkStub, mountsApps, words } from '../testing'
import type { RunTurn } from '../types'

const { mount } = mountsApps()

const run = (id: number, asked: string | null): RunTurn => ({ kind: 'run', key: `run:${id}`, run_id: id, status: 'done', failure: null, asked, answered: 'Yes.', at: `2026-12-01T14:0${id}:00Z` })
const RUNS = [run(1, 'What does it cost?'), run(2, 'Can it be shorter?'), run(3, null)]

const drawn = (more: boolean, runs = RUNS): HTMLElement =>
  mount({ render: () => h(ItsRuns, { id: 'runs', runs, more }) }, { before: (app) => app.component('RouterLink', LinkStub) }).root

describe('ItsRuns', () => {
  // Fails without: the box's heading, the line that counts the rows, and a row's link, state, time and question.
  it('counts the runs and lists each with its way, its state, its time and what was asked', () => {
    const root = drawn(false)
    const rows = [...root.querySelectorAll('li')]

    expect(words(root.querySelector('h2'))).toBe('Its runs')
    expect(words(root.querySelector('h2 + p'))).toBe('3 runs.')
    expect(root.querySelector('ul')!.getAttribute('aria-labelledby')).toBe('runs')
    expect(rows.map((row) => row.querySelector('a')!.getAttribute('href'))).toEqual(['/runs/1', '/runs/2', '/runs/3'])
    expect(words(rows[0]!.querySelector('a'))).toBe('Run 1')
    expect(words(rows[0]!)).toContain('Done')
    expect(words(rows[0]!)).toContain('1 Dec 2026, 14:01')
    expect(words(rows[0]!.querySelector('p'))).toBe('What does it cost?')
  })

  // Fails without: no second line for a run that keeps nothing of what was asked.
  it('says nothing under a run with no question', () => {
    expect(drawn(false).querySelectorAll('li')[2]!.querySelector('p')).toBeNull()
  })

  // Fails without: the line that says older turns are not read, and one run said in the singular.
  it('says that it counts the turns shown while older ones are not read', () => {
    expect(words(drawn(true).querySelector('h2 + p'))).toBe('3 runs in the turns shown.')
    expect(words(drawn(true, [RUNS[0]!]).querySelector('h2 + p'))).toBe('1 run in the turns shown.')
    expect(words(drawn(false, [RUNS[0]!]).querySelector('h2 + p'))).toBe('1 run.')
  })
})
