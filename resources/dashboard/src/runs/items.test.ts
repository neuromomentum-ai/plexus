import { describe, expect, it } from 'vitest'
import { wordsOf } from '../lineParts'
import type { RunStep } from '../types'
import { FAILED_AT_SEVEN, itemRows, lastAtWork, loopDone, numbered, passed, runOf, SKIPPED_ONE } from './fixture'
import { atItemParts, grouped, headWords, type ItemGroup, mapCounts, mapLine, opened, standsAt, wentOnLines } from './items'

const group = (steps: readonly RunStep[], number: number): ItemGroup =>
  grouped(steps).find((part) => part.item?.number === number) as ItemGroup

describe('grouped', () => {
  // Fails without: the rows next to each other of one item put into one group, every other row alone.
  it('reads forty rows as five rows and twelve groups', () => {
    const parts = grouped(SKIPPED_ONE)

    expect(parts.map((part) => `${part.item?.number ?? part.steps[0]!.node_id}: ${part.steps.length}`)).toEqual([
      'start: 1', 'pick_news: 1', '1: 3', '2: 3', '3: 3', '4: 3', '5: 3', '6: 3', '7: 2', '8: 3', '9: 3', '10: 3', '11: 3', '12: 3',
      'each_item: 1', 'reshape: 1', 'publish: 1',
    ])
  })

  // Fails without: a group closed by a row between, so that the same item of a second pass opens its own.
  it('reads a loop passed twice as two runs of groups', () => {
    const parts = grouped(numbered([...passed(2), ...passed(2)]))

    expect(parts.map((part) => part.item?.number ?? null)).toEqual([1, 2, null, 1, 2, null])
  })

  // Fails without: the rows played again at an item kept with the rows it had before the run went on.
  it('keeps one group where the run went on inside an item', () => {
    const again = numbered([...itemRows(1, 2, { port: null, undone: true }), ...itemRows(1, 2).slice(1)])

    expect(grouped(again).map((part) => part.steps.map((step) => step.sequence))).toEqual([[1, 2, 3, 4]])
  })
})

describe('headWords', () => {
  const done = runOf('done', SKIPPED_ONE)

  // Fails without: the item's place, the count of its rows and the sum of what they cost.
  it('says the item, its steps and its cost', () => {
    expect(headWords(group(SKIPPED_ONE, 1), done)).toEqual({
      title: 'Item 1 of 12', steps: '3 steps', cost: '0.00210 USD', said: null,
    })
  })

  // Fails without: one step in the singular, and no cost said of steps that called no model.
  it('says one step, and no cost where no model was called', () => {
    const [loop] = itemRows(1, 2)

    expect(headWords({ item: loop!.item!, steps: [loop!] }, done)).toMatchObject({ steps: '1 step', cost: '' })
  })

  // Fails without: the step that failed and why, and whether the loop went on or the run ended there.
  it.each<[string, string, RunStep[], string]>([
    ['skipped', 'done', SKIPPED_ONE, "skipped: the step summarize failed (the model's provider)"],
    ['failed', 'failed', FAILED_AT_SEVEN, "the step summarize failed (the model's provider)"],
  ])('says of an item that was %s which step failed', (tone, status, steps, words) => {
    const { said } = headWords(group(steps, 7), runOf(status, steps))

    expect(said?.tone).toBe(tone)
    expect(wordsOf(said!.parts)).toBe(words)
  })

  // Fails without: the failure said only while the run stands failed there: gone on it is not, and a stop is none.
  it.each<[string, string, RunStep[]]>([
    ['a run that went on from it', 'running', FAILED_AT_SEVEN],
    ['a step a person stopped', 'failed', numbered(itemRows(7, 12, { port: null, failure: 'stopped' }))],
    ['a skip that a going on undid', 'done', numbered(itemRows(7, 12, { port: 'error', skipped: true, undone: true }))],
  ])('says no failure of %s', (_, status, steps) => {
    expect(headWords(group(steps, 7), runOf(status, steps)).said).toBeNull()
  })
})

describe('opened', () => {
  const waiting = numbered([...itemRows(1, 3), ...itemRows(2, 3).slice(0, 2)])
  const twoDone = numbered(passed(2))

  // Fails without: each of the three reasons a group is open for, and the rest closed.
  it.each<[string, string, RunStep[], number | null, number[]]>([
    ['whose item was skipped', 'done', SKIPPED_ONE, null, [7]],
    ['where the step shown stands too', 'done', SKIPPED_ONE, 23, [7, 8]],
    ['where the run failed', 'failed', FAILED_AT_SEVEN, null, [7]],
    ['where the run waits', 'waiting', waiting, null, [2]],
    ['of no item in a run that is played', 'running', waiting, null, []],
  ])('opens the group %s', (_, status, steps, shown, open) => {
    const run = runOf(status, steps)
    const step = steps.find((one) => one.sequence === shown) ?? null

    const groups = grouped(steps).filter((part) => part.item !== null)

    expect(groups.filter((part) => opened(part, run, step)).map((part) => part.item!.number)).toEqual(open)
  })

  // Fails without: the item last played kept open while the loop's own row is at work, and only where that row is shown.
  it.each<[string, number, RunStep[], number[]]>([
    ['its loop is at work', 7, lastAtWork(twoDone), [2]],
    ['its loop is at work and another step is shown', 2, lastAtWork(twoDone), [1]],
    ['its loop has ended', 7, twoDone, []],
  ])('opens of a run that is played, where %s', (_, shown, steps, open) => {
    const run = runOf('running', steps)
    const parts = grouped(steps).filter((part) => opened(part, run, steps[shown - 1]!) && part.item !== null)

    expect(parts.map((part) => part.item!.number)).toEqual(open)
  })
})

describe('the line of a loop on the map', () => {
  // Fails without: how far the loop came, what it skipped, and the item a run stands in.
  it.each([
    ['ended', { number: 12, of: 12, skipped: 0, ended: true }, '12 of 12'],
    ['ended with a skipped item', { number: 12, of: 12, skipped: 1, ended: true }, '12 of 12, 1 skipped'],
    ['ended over an empty list', { number: 0, of: 0, skipped: 0, ended: true }, '0 of 0'],
    ['not ended', { number: 7, of: 12, skipped: 1, ended: false }, 'item 7 of 12'],
  ])('says of a loop %s', (_, loop, line) => {
    expect(mapLine(loop)).toBe(line)
  })

  // Fails without: the line in place of the loop's own count alone, and the count kept while the run is played.
  it.each<[string, string | number]>([
    ['done', '12 of 12'],
    ['waiting', '12 of 12'],
    ['running', 13],
  ])('stands in place of the count of the loop in a run %s', (status, said) => {
    const counts = new Map([['each_item', 13], ['summarize', 12]])
    const run = runOf(status, [], { loops: { each_item: { number: 12, of: 12, skipped: 0, ended: true } } })

    expect([...mapCounts(run, counts)]).toEqual([['each_item', said], ['summarize', 12]])
  })
})

describe('the sentences of what the run went on from', () => {
  const said = (status: string, steps: RunStep[]) => wentOnLines(status, steps, 'The step ').map(wordsOf)

  // Fails without: the sentence of one skipped item, of two or three and of four, once for the step.
  it.each<[number[], string]>([
    [[7], 'The step summarize failed at item 7 of 12 and the loop each_item skipped it.'],
    [[12], 'The step summarize failed at item 12 of 12 and the loop each_item skipped it.'],
    [[2, 7, 9], 'The step summarize failed at items 2, 7 and 9 of 12 and the loop each_item skipped them.'],
    [[2, 4, 7, 9], 'The step summarize failed at 4 of 12 items and the loop each_item skipped them.'],
  ])('says of the skipped items %j', (skips, sentence) => {
    expect(said('done', passed(12, skips))).toEqual([sentence])
  })

  // Fails without: two passes over lists of two lengths told apart, and nothing said of a run that failed.
  it('says each length of the list apart, and nothing of a failed run', () => {
    const twice = [...passed(3, [2]), ...passed(2, [1])]

    expect(said('done', twice)).toEqual([
      'The step summarize failed at item 2 of 3 and the loop each_item skipped it.',
      'The step summarize failed at item 1 of 2 and the loop each_item skipped it.',
    ])
    expect(said('failed', twice)).toEqual([])
  })
})

describe('where a run stands in a loop', () => {
  // Fails without: the item of the last step of a run that failed or waits, and none of a run past the loop or done.
  it.each<[string, string, RunStep[], number | null]>([
    ['failed', 'failed', FAILED_AT_SEVEN, 7],
    ['waiting', 'waiting', numbered(itemRows(3, 12)), 3],
    ['failed after the loop', 'failed', numbered([...itemRows(1, 1), loopDone()]), null],
    ['running', 'running', FAILED_AT_SEVEN, null],
  ])('is the item of the last step of a run %s', (_, status, steps, number) => {
    expect(standsAt(runOf(status, steps))?.number ?? null).toBe(number)
  })

  // Fails without: the line of the band and of a wait, the loop as an id.
  it('is said with the loop as an id', () => {
    const parts = atItemParts({ loop: 'each_item', number: 7, of: 12 })

    expect(parts[1]).toEqual({ code: 'each_item' })
    expect(wordsOf(parts)).toBe('At item 7 of 12 of the loop each_item.')
  })
})
