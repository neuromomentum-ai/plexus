import { describe, expect, it } from 'vitest'
import { bigChain, deepChain, sevenRuns, spentChain } from './fixture'
import { LEVELS, lines, spans } from './tree'

const now = (chain: { read_at: string | null }): number => Date.parse(chain.read_at!)
const shape = (chain: ReturnType<typeof sevenRuns>, own: number) => lines(chain.rows, own).map((line) => [line.row.id, line.level, line.last, line.rails])

describe('lines', () => {
  // Fails without: each run under its starter in the order of the ids, and the lines that pass beside it.
  it('puts each run under the run that started it, with the lines beside it', () => {
    expect(shape(sevenRuns(), 5122)).toEqual([
      [5120, 0, true, []],
      [5121, 1, false, []],
      [5124, 2, true, [true]],
      [5122, 1, false, []],
      [5125, 2, false, [true]],
      [5126, 2, true, [true]],
      [5123, 1, true, []],
    ])
  })

  // Fails without: the mark of the page's run, on its own row alone.
  it("marks the page's run", () => {
    expect(lines(sevenRuns().rows, 5122).filter((line) => line.own).map((line) => line.row.id)).toEqual([5122])
  })

  // Fails without: a row whose starter is gone at the first level, with what it started under it.
  it('stands a run whose starter is not among the rows at the first level', () => {
    const rows = sevenRuns().rows.filter((row) => row.id !== 5120 && row.id !== 5121)

    expect(lines(rows, 5122).map((line) => [line.row.id, line.level])).toEqual([[5122, 0], [5125, 1], [5126, 1], [5123, 0], [5124, 0]])
  })

  // Fails without: the depth said beside a row that is drawn at another level, since its starter is gone.
  it('has a run whose starter is gone say its depth, and so what hangs from it', () => {
    const seven = sevenRuns().rows
    const rows = [...seven.filter((row) => row.id !== 5121), { ...seven.at(-1)!, id: 5127, origin: 5124, depth: 3 }]

    expect(lines(rows, 5122).map((line) => [line.row.id, line.deeper])).toEqual([[5120, null], [5122, null], [5125, null], [5126, null], [5123, null], [5124, 2], [5127, 3]])
  })

  // Fails without: the bound of the indent, the depth said past it, and the rows past it joined as a list.
  it('indents six levels at most, and a deeper run says its depth', () => {
    const drawn = lines(deepChain(10).rows, 5409)

    expect(LEVELS).toBe(6)
    expect(drawn.map((line) => line.level)).toEqual([0, 1, 2, 3, 4, 5, 6, 6, 6, 6])
    expect(drawn.map((line) => line.deeper)).toEqual([null, null, null, null, null, null, null, 7, 8, 9])
    expect(drawn.slice(6).map((line) => line.last)).toEqual([false, false, false, true])
  })

  // Fails without: the line that goes on to the row of the runs not shown.
  it('leaves the last run that the page\'s run started open where a row of more runs follows it', () => {
    const last = (more: boolean) => lines(bigChain().rows, 6044, more).at(-1)!.last

    expect([last(false), last(true)]).toEqual([true, false])
  })

  // Fails without: an answer for no rows.
  it('draws nothing of no rows', () => {
    expect(lines([], 1)).toEqual([])
    expect(spans([], 0).of.size).toBe(0)
  })
})

describe('spans', () => {
  // Fails without: each bar from the moment its run began, on an axis that ends at a tick.
  it('measures each run on an axis that begins with the chain and ends at a tick', () => {
    const chain = sevenRuns()
    const { total_ms, ticks, of } = spans(chain.rows, now(chain))

    expect(ticks).toEqual([0, 2000, 4000, 6000, 8000])
    expect(total_ms).toBe(8000)
    expect(of.get(5120)).toEqual({ from: 0, to: 0.2625, open: false, mark: false })
    expect(of.get(5122)).toEqual({ from: 0.25, to: 0.48, open: false, mark: false })
    // Still played: open up to now.
    expect(of.get(5126)).toEqual({ from: 0.5, to: 0.95, open: true, mark: false })
  })

  // Fails without: a refusal as a mark where it was asked for.
  it('marks a refused run where it was asked for', () => {
    const chain = spentChain()

    expect(spans(chain.rows, now(chain)).of.get(5306)).toEqual({ from: 1, to: 1, open: false, mark: true })
  })

  // Fails without: a wait inside the bar, which duration_ms leaves out; a queued run from its asking; and an expired one closed.
  it('measures a run by what is known of its status', () => {
    const [first, second] = sevenRuns().rows as [ReturnType<typeof sevenRuns>['rows'][0], ReturnType<typeof sevenRuns>['rows'][0]]
    const bar = (over: Partial<typeof first>) => spans([first, { ...second, ...over }], Date.parse('2026-12-13T10:42:10Z')).of.get(5121)
    const queued = { status: 'queued', finished_at: null, duration_ms: null }

    expect(bar({ finished_at: '2026-12-13T10:42:10Z' })).toMatchObject({ from: 0.2, to: 1, open: false })
    expect(bar(queued)).toMatchObject({ from: 0.2, to: 1, open: true, mark: false })
    expect(bar({ ...queued, status: 'waiting' })).toMatchObject({ to: 1, open: true })
    expect(bar({ ...queued, expired: true })).toMatchObject({ open: false, mark: true })
    expect(bar({ status: 'failed', failure: 'expired', expired: true, finished_at: '2026-12-13T10:42:10Z', duration_ms: null })).toMatchObject({ from: 0.2, to: 1, open: false, mark: false })
  })

  // Fails without: the floor of a bar's length, whatever the clocks say.
  it('gives no bar a length under none, and none to a run with no time', () => {
    const chain = sevenRuns()
    const { of } = spans([...chain.rows.slice(0, 6), { ...chain.rows[6]!, started_at: '2026-12-13T10:42:09Z' }, { ...chain.rows[0]!, id: 1, at: null }], now(chain))

    expect(of.get(5126)).toMatchObject({ from: 0.9, to: 0.9 })
    expect(of.get(1)).toBeNull()
  })

  // Fails without: ticks for a chain shorter than four of them, and for one of no length.
  it('has fewer ticks on a short axis, and none twice', () => {
    const [row] = sevenRuns().rows
    const alone = (ms: number) => spans([{ ...row!, finished_at: row!.started_at, duration_ms: ms }], 0)

    expect(alone(900).ticks).toEqual([0, 1000])
    expect(alone(900).of.get(5120)).toEqual({ from: 0, to: 0.9, open: false, mark: false })
    expect(alone(0).ticks).toEqual([0, 1000])
  })

  // Fails without: the steps in minutes, hours and days.
  it.each([
    [4_100, 5, 5_000],
    [12_000, 4, 12_000],
    [59_000, 4, 60_000],
    [61_000, 3, 90_000],
    [121_000, 3, 180_000],
    [50 * 60_000, 5, 50 * 60_000],
    [7 * 3_600_000, 4, 8 * 3_600_000],
    [40 * 86_400_000, 5, 40 * 86_400_000],
  ])('stands four to six ticks on %i ms', (ms, steps, end) => {
    const [row] = sevenRuns().rows
    const { ticks } = spans([{ ...row!, duration_ms: ms }], 0)

    expect([ticks.length - 1, ticks.at(-1)]).toEqual([steps, end])
  })
})
