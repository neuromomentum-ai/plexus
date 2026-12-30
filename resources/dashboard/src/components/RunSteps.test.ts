import { describe, expect, it, onTestFinished } from 'vitest'
import { h, ref, shallowRef } from 'vue'
import { FAILED_AT_SEVEN, itemRows, lastAtWork, numbered, runOf, SKIPPED_ONE } from '../runs/fixture'
import { LinkStub, mountsApps, settle, words } from '../testing'
import type { RunDetail } from '../types'
import RunSteps from './RunSteps.vue'

const { mount } = mountsApps()

/** The table of a run with the step `sequence` shown; the run read last and the shown step are values the test can change. */
function drawn(first: RunDetail, sequence: number | null = null) {
  const read = shallowRef(first)
  const shown = ref(sequence)
  const { root } = mount(
    {
      render: () =>
        h(RunSteps, {
          run: read.value,
          selected: read.value.steps.find((step) => step.sequence === shown.value) ?? null,
          working: read.value.steps.find((step) => step.duration_ms === null) ?? null,
          workingMs: null,
          waitingStep: null,
        }),
    },
    { before: (app) => app.component('RouterLink', LinkStub) },
  )
  const heads = () => [...root.querySelectorAll<HTMLButtonElement>('button[aria-expanded]')]

  return {
    root,
    read,
    shown,
    heads,
    head: (number: number) => heads().find((button) => words(button).startsWith(`Item ${number} of`))!,
    /** The numbers of the items whose rows are drawn. */
    open: () =>
      heads()
        .filter((button) => button.getAttribute('aria-expanded') === 'true')
        .map((button) => Number(words(button).split(' ')[1])),
    /** The first cell of each row: a step's number, a head or a divider. */
    rows: () => [...root.querySelectorAll('tbody > tr:first-child > td:first-child')].map(words),
  }
}

/** The cells of the row of a step. */
function row(root: HTMLElement, sequence: number): string[] {
  const rows = [...root.querySelectorAll('tbody > tr:first-child')]

  return [...rows.find((one) => words(one.firstElementChild) === String(sequence))!.children].map(words)
}

const DONE = runOf('done', SKIPPED_ONE)

describe('the route of a run that passed a loop', () => {
  // Fails without: the rows of an item under its head, folded but where it was skipped or the step shown stands.
  it('folds each item but the one skipped and the one of the step shown', () => {
    const { root, rows, heads } = drawn(DONE, 23)

    expect(heads()).toHaveLength(12)
    const lines = rows().map((said) => said.replace(/ of.*/, ''))

    expect(lines.filter((line) => !line.startsWith('Item'))).toEqual(['1', '2', '21', '22', '23', '24', '25', '38', '39', '40'])
    expect(lines.slice(7, 13)).toEqual(['Item 6', 'Item 7', '21', '22', 'Item 8', '23'])
    expect(words(root.querySelector('caption'))).toBe('The route, 40 steps')
  })

  // Fails without: what failed said in the head, in the ink of a warning or, where the run ended there, of a failure.
  it.each([
    ['skipped', DONE, "skipped: the step summarize failed (the model's provider)", 'text-warn-ink'],
    ['of a failed run', runOf('failed', FAILED_AT_SEVEN), "the step summarize failed (the model's provider)", 'text-fail-ink'],
  ])('says in the head of the item %s which step failed', (_, run, said, ink) => {
    const [title, note] = [...drawn(run).head(7).children]

    expect([title, note].map(words)).toEqual(['Item 7 of 12', said])
    expect(note!.classList).toContain(ink)
  })

  // Fails without: the steps and the cost in one piece of the head, so that a narrow head wraps them together.
  it('keeps the steps and the cost of an item together', () => {
    const figures = drawn(DONE).head(7).lastElementChild!

    expect([...figures.children].map(words)).toEqual(['2 steps', '0 USD'])
  })

  // Fails without: `Left by` left empty for a skipped step, which the server says left by `error`.
  it('says no port of a skipped step', () => {
    expect(row(drawn(DONE).root, 22)[3]).toBe('')
  })

  // Fails without: a press on a head opening and closing its rows whatever opened them.
  it('opens and closes an item by a press', async () => {
    const { head, open } = drawn(DONE)
    head(7).click()
    head(3).click()
    await settle()

    expect(open()).toEqual([3])
  })

  // Fails without: an item closed by hand opened again when a step in it is chosen on the map, one opened so kept.
  it('opens an item closed by hand when another of its steps is shown', async () => {
    const { head, open, shown } = drawn(DONE, 23)
    head(8).click()
    head(3).click()
    await settle()
    expect(open()).toEqual([3, 7])

    shown.value = 24
    await settle()
    expect(open()).toEqual([3, 7, 8])
  })

  // Fails without: an item closed by hand kept closed while the step shown only follows the one at work in it.
  it('keeps an item closed by hand until a step of it is chosen', async () => {
    const steps = numbered([...itemRows(1, 3), ...itemRows(2, 3)])
    const { head, open, shown } = drawn(runOf('running', lastAtWork(steps)), 5)
    head(2).click()
    shown.value = 6
    await settle()
    expect(open()).toEqual([])

    shown.value = 4
    await settle()
    expect(open()).toEqual([2])
  })

  // Fails without: the divider of a going on kept in sight when the item it ended is folded, and inside an open one.
  it('keeps where the run went on in sight', async () => {
    const failed = itemRows(1, 2, { port: null, undone: true })
    const steps = numbered([...failed, ...itemRows(1, 2).slice(1), ...itemRows(2, 2)])
    const times = { halted_at: '2026-12-13T12:31:00Z', went_on_at: '2026-12-13T14:05:00Z' }
    const halt = (after_step: number) => ({ failure: 'provider', ...times, after_step })
    const { rows, head } = drawn(runOf('done', steps, { halts: [halt(2), halt(4)] }))
    expect(rows().slice(1, 2)).toEqual(['Went on 13 Dec 14:05'])

    head(1).click()
    await settle()
    expect(rows().slice(1, 7)).toEqual(['1', '2', 'Went on 13 Dec 14:05', '3', '4', 'Went on 13 Dec 14:05'])
  })

  /** Item 1 of 3 with its last step at work and shown, and the reading in which item 2 has begun. */
  const atWork = (...rows: RunDetail['steps']) => runOf('running', lastAtWork(numbered(rows)))
  const NEXT = atWork(...itemRows(1, 3), ...itemRows(2, 3).slice(0, 2))
  const readNext = async ({ read, shown }: ReturnType<typeof drawn>) => {
    read.value = NEXT
    shown.value = 5
    await settle()
  }

  // Fails without: the focus given to the head of an item whose rows a read folds away with the focus in them.
  it('gives the focus of a row folded by a read to the head of its item', async () => {
    const table = drawn(atWork(...itemRows(1, 3)), 3)
    const button = [...table.root.querySelectorAll('button')].find((one) => words(one).startsWith('summarize'))!
    button.focus()
    expect(document.activeElement).toBe(button)

    await readNext(table)
    expect(table.open()).toEqual([2])
    expect(document.activeElement).toBe(table.head(1))
  })

  // Fails without: the head taking the focus only from a row of its item, and not whenever an item folds.
  it.each([['on something outside the table', true], ['nowhere', false]])('leaves a focus that is %s', async (_, outside) => {
    const other = document.body.appendChild(document.createElement('button'))
    onTestFinished(() => other.remove())
    const table = drawn(atWork(...itemRows(1, 3)), 3)
    const held = outside ? other : document.body
    held.focus()

    await readNext(table)
    expect(table.open()).toEqual([2])
    expect(document.activeElement).toBe(held)
  })
})
