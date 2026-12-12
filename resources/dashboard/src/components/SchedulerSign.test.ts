import { describe, expect, it } from 'vitest'
import { createApp, h, nextTick, reactive } from 'vue'
import SchedulerSign from './SchedulerSign.vue'
import type { Sign } from '../schedules/page'

function draw(sign: Sign) {
  const state = reactive<{ sign: Sign }>({ sign })
  const root = document.createElement('div')
  createApp({ render: () => h(SchedulerSign, { sign: state.sign }) }).mount(root)

  return { root, state }
}

const QUEUE = 'The times cannot run on this host: its queue would play a run inside the scheduler.'
const MARK = 'path[d="M8 2.5 14 13H2L8 2.5ZM8 6.5v3M8 11.3v.2"]'
const words = (root: Element) => (root.textContent ?? '').replace(/\s+/g, ' ').trim()

const SIGNS: [Sign, string, string, string[]][] = [
  [{ kind: 'ran', ago: '40 seconds' }, 'The scheduler ran 40 seconds ago.', 'It runs every minute: it starts the times below and wakes the runs that wait.', []],
  [
    { kind: 'late', ago: '12 minutes', at: '12 Dec 2026 at 17:48 UTC' },
    'The scheduler last ran 12 minutes ago, on 12 Dec 2026 at 17:48 UTC.',
    "Until it runs again no time below starts a run and no waiting run goes on. Check that the application's scheduler is running and that it holds plexus:schedule.",
    ['plexus:schedule'],
  ],
  [
    { kind: 'never' },
    'The scheduler has not run on this host yet.',
    "Add Schedule::command('plexus:schedule')->everyMinute(); to routes/console.php and keep the application's scheduler running.",
    ["Schedule::command('plexus:schedule')->everyMinute();", 'routes/console.php'],
  ],
  [{ kind: 'queue', sentence: QUEUE, ago: '40 seconds' }, QUEUE, 'The scheduler ran 40 seconds ago and started nothing. Set a queue connection that a worker plays.', []],
  [
    { kind: 'unknown' },
    'This page cannot say when the scheduler last ran.',
    'The table that records it is not in this database yet. Run php artisan migrate.',
    ['php artisan migrate'],
  ],
]

describe('SchedulerSign', () => {
  it.each(SIGNS)('says its two sentences, with what is typed in the code face: %o', (sign, first, second, typed) => {
    const { root } = draw(sign)

    expect([...root.firstElementChild!.children].map(words).filter((one) => one !== '')).toEqual([first, second])
    expect([...root.querySelectorAll('code')].map((one) => one.textContent)).toEqual(typed)
  })

  // Fails without: the triangle before the first sentence of a warning; the colour alone would tell it.
  it('marks a warning with a triangle, the healthy sign with a dot and the unknown one with a dashed border', () => {
    for (const [sign] of SIGNS) {
      const { root } = draw(sign)
      const warns = ['late', 'never', 'queue'].includes(sign.kind)

      expect(root.querySelectorAll(MARK), sign.kind).toHaveLength(warns ? 1 : 0)
      expect(root.querySelectorAll('circle.fill-pass'), sign.kind).toHaveLength(sign.kind === 'ran' ? 1 : 0)
      expect(root.querySelectorAll('.border-dashed'), sign.kind).toHaveLength(sign.kind === 'unknown' ? 1 : 0)
      expect([...root.querySelectorAll('svg')].every((svg) => svg.getAttribute('aria-hidden') === 'true')).toBe(true)
    }
  })

  // Fails without: the one status element that stands empty beside a healthy sign; one drawn together with its words is
  // often not read out.
  it('says the first sentence of every other sign in a status that is there, and empty, while the scheduler is healthy', async () => {
    for (const [sign, first] of SIGNS.filter(([{ kind }]) => kind !== 'ran')) {
      const { root, state } = draw({ kind: 'ran', ago: '40 seconds' })
      const status = root.querySelector('[role="status"]')
      expect(status?.textContent, sign.kind).toBe('')

      state.sign = sign
      await nextTick()
      expect(root.querySelectorAll('[role="status"]')).toHaveLength(1)
      expect(root.querySelector('[role="status"]'), sign.kind).toBe(status)
      expect(words(status!)).toBe(first)

      state.sign = { kind: 'ran', ago: '41 seconds' }
      await nextTick()
      expect(root.querySelector('[role="status"]'), sign.kind).toBe(status)
      expect(status?.textContent).toBe('')
    }
  })

  // Fails without: the age of a late sign left out of what is read out; it would be heard each time it moves.
  it('announces no moving age', () => {
    const late = draw({ kind: 'late', ago: '12 minutes', at: '12 Dec 2026 at 17:48 UTC' }).root

    expect(words(late.querySelector('[role="status"] [aria-live="off"]')!)).toBe('12 minutes ago')
  })

  it('moves with its sign', async () => {
    const { root, state } = draw({ kind: 'ran', ago: '40 seconds' })
    state.sign = { kind: 'ran', ago: '41 seconds' }
    await nextTick()

    expect(words(root)).toContain('The scheduler ran 41 seconds ago.')
  })
})
