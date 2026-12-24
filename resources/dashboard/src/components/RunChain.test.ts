import { describe, expect, it, vi } from 'vitest'
import { h, nextTick } from 'vue'
import { createMemoryHistory, createRouter } from 'vue-router'
import { bigChain, deepChain, sevenRuns, spentChain } from '../chain/fixture'
import { mountsApps } from '../testing'
import type { RunChain as Chain } from '../types'
import ChainPlace from './ChainPlace.vue'
import RunChain from './RunChain.vue'

const { mount, unmount } = mountsApps()
const page = { template: '<i />' }
const router = () => createRouter({ history: createMemoryHistory(), routes: [['/', 'home'], ['/runs', 'runs'], ['/runs/:id', 'run'], ['/flows/:slug/versions', 'versions']].map(([path, name]) => ({ path: path!, name: name!, component: page })) })

const draw = (chain: Chain, own: number): HTMLElement =>
  mount({ render: () => h(RunChain, { chain, own, now: Date.parse(chain.read_at!) }) }, { before: (app) => app.use(router()) }).root
const drawPlace = (chain: Chain, own: number): HTMLElement => mount({ render: () => h(ChainPlace, { chain, own }) }, { before: (app) => app.use(router()) }).root

/** An element's words as a screen reader has them: a space between two pieces, and nothing that is hidden from it. */
function heard(element: Element): string {
  const copy = element.cloneNode(true) as Element
  copy.querySelectorAll('[aria-hidden="true"]').forEach((hidden) => hidden.remove())
  const walker = document.createTreeWalker(copy, NodeFilter.SHOW_TEXT)
  const pieces: string[] = []

  while (walker.nextNode()) {
    pieces.push(walker.currentNode.textContent!.trim())
  }

  return pieces.filter((piece) => piece !== '').join(' ')
}

const items = (root: Element) => [...root.querySelectorAll('li')]
const links = (root: Element) => [...root.querySelectorAll('a')].map((link) => [link.textContent, link.getAttribute('href')])

describe('RunChain', () => {
  // Fails without: a row's words in their order, with the depth, the status, the time and the cost said, and a run at work given no cost.
  it('says each run of the chain in the order of the tree', () => {
    expect(items(draw(sevenRuns(), 5122)).map(heard)).toEqual([
      'Order follow-up Run 5120 depth 0 by an event of the record orders Done 2.10 s 0.00310 USD',
      'Stock check Run 5121 depth 1 by the end of a run of the flow order-follow-up Done 1.20 s 0.00120 USD',
      'Supplier mail Run 5124 depth 2 by an event of the record products Done 3.02 s 0.00400 USD',
      'Paid order, thanks Run 5122 depth 1 this run by the end of a run of the flow order-follow-up Done 1.84 s 0.00270 USD',
      "Customer note Run 5125 depth 2 by the application's code or the console Done 1.10 s 0.00180 USD",
      'Daily digest Run 5126 depth 2 by the end of a run of the flow paid-order-thanks Running not known yet',
      'Audit trail Run 5123 depth 1 by the end of a run of the flow order-follow-up Done 900 ms 0.00140 USD',
    ])
  })

  // Fails without: the way to each run but the page's own.
  it("leads to every run but the page's own", () => {
    const rows = items(draw(sevenRuns(), 5122))

    expect(rows.flatMap(links).map(([, href]) => href)).toEqual(['/runs/5120', '/runs/5121', '/runs/5124', '/runs/5125', '/runs/5126', '/runs/5123'])
  })

  // Fails without: the reason of a refused run, and no time of a run never played.
  it('says why a run was refused', () => {
    expect(heard(items(draw(spentChain(), 5306)).find((row) => row.textContent!.includes('Run 5306'))!)).toBe("Supplier follow-up Run 5306 depth 3 this run by the end of a run of the flow supplier-mail Refused the chain's budget was spent no model was called")
  })

  // Fails without: the depth shown of a run past the last level, and kept to a screen reader before it, where the tree shows it.
  it('shows the depth of a run deeper than the tree is drawn', () => {
    const depths = items(draw(deepChain(8), 5407)).map((row) => [...row.querySelectorAll('span')].find((one) => one.textContent!.startsWith('depth ')))

    expect(depths.slice(-2).map((depth) => [depth?.textContent, depth?.classList.contains('sr-only')])).toEqual([['depth 6', true], ['depth 7', false]])
  })

  // Fails without: the row of the runs not shown, its way to the list by the chain's first run, and what is shown.
  it('leads from a part of a big chain to the rest of it', () => {
    const root = draw(bigChain(), 6044)
    const more = items(root).at(-1)!

    expect(heard(more)).toBe('and 41 more runs that this run itself started: the runs of this chain')
    expect(links(more)).toEqual([['the runs of this chain', '/runs?chain=6001']])
    expect(root.textContent).toContain('Shown: the runs from the first to this one, and the first 20 that this one itself started. A chain of up to 50 runs is shown whole.')
  })

  // Fails without: the bar's name for who cannot see it, and the way to the flow whose budget it is.
  it('sets what the chain has spent against its budget', () => {
    const root = draw(sevenRuns(), 5122)

    expect(root.querySelector('[role="img"]')!.getAttribute('aria-label')).toBe('Spent by the chain: 0.01420 of 0.50 USD')
    expect(links(root).at(-1)).toEqual(['Order follow-up', '/flows/order-follow-up/versions'])
    expect(root.textContent).toContain('So far: a run of the chain is still played. The 0.50 USD is the chain budget of Order follow-up, the flow')
  })

  // Fails without: the header's words and the bars kept from a screen reader, which has the row's own words.
  it('keeps the axis and the bars from a screen reader', () => {
    const root = draw(sevenRuns(), 5122)
    const header = root.querySelector('[data-part="columns"]')!

    expect(header.getAttribute('aria-hidden')).toBe('true')
    expect([...header.querySelectorAll('span')].map((one) => one.textContent).filter((words) => / s$/.test(words!) && words!.length < 5)).toEqual(['0 s', '2 s', '4 s', '6 s', '8 s'])
    expect([...root.querySelectorAll('[data-part="track"]')].map((track) => track.getAttribute('aria-hidden'))).toEqual(Array(7).fill('true'))
  })
})

describe('the width of the track', () => {
  // Fails without: the width of the axis observed and passed to the bars, and the observer let go with the box.
  it('moves a time to the side that has room on it, and is watched no longer once the box is gone', async () => {
    let resized = (_: { contentRect: { width: number } }[]): void => {}
    const watched = new Set<Element>()
    vi.stubGlobal('ResizeObserver', class {
      constructor(heard: typeof resized) {
        resized = heard
      }

      observe(of: Element): void {
        watched.add(of)
      }

      disconnect(): void {
        watched.clear()
      }
    })
    const chain = sevenRuns()
    const row = { ...chain.rows[0]!, duration_ms: 3300 }
    const root = draw({ ...chain, rows: [row] }, row.id)
    const word = () => root.querySelector('[data-part="track"] > span:last-child')!
    const head = root.querySelector('[data-part="columns"] > .flex-1')!
    expect([...watched]).toEqual([head])
    expect(word().classList).toContain('ml-1')

    resized([{ contentRect: { width: 432 } }])
    await nextTick()
    expect(word().classList).toContain('ml-[7px]')

    unmount()
    expect(watched.size).toBe(0)
    vi.unstubAllGlobals()
  })
})

describe('the words of the axis', () => {
  /** The words of the axis of a chain read so many seconds after it began, those that wait for a wider box in brackets. */
  const ticks = (seconds: number): string[] => {
    const chain = sevenRuns()
    const root = draw({ ...chain, read_at: new Date(Date.parse(chain.began_at!) + seconds * 1000).toISOString() }, 5122)

    return [...root.querySelectorAll('[data-part="columns"] span span')].map((tick) => (tick.classList.contains('invisible') ? `(${tick.textContent})` : tick.textContent!))
  }

  // Fails without: the last words always there, and those before them left out where the two would meet in the narrowest box.
  it.each<[number, string[]]>([
    [7.6, ['0 s', '2 s', '4 s', '6 s', '8 s']],
    [48, ['0 s', '10 s', '20 s', '30 s', '40 s', '50 s']],
    [58, ['0 s', '15 s', '30 s', '45 s', '1 min']],
    [85, ['0 s', '30 s', '(1 min)', '1 min 30 s']],
    [115, ['0 s', '30 s', '1 min', '(1 min 30 s)', '2 min']],
    [290, ['0 s', '1 min', '2 min', '3 min', '(4 min)', '5 min']],
    [2350, ['0 s', '10 min', '20 min', '(30 min)', '40 min']],
    [5300, ['0 s', '30 min', '(1 h)', '1 h 30 min']],
  ])('keep the last where %s seconds are drawn', (seconds, words) => {
    expect(ticks(seconds)).toEqual(words)
  })
})

describe('ChainPlace', () => {
  // Fails without: the way to the run that started this one, and to the chain's runs by the id of its first.
  it('leads to the runs it names and to the list of the chain', () => {
    const nav = drawPlace(spentChain(), 5306).querySelector('nav')!

    expect(nav.getAttribute('aria-label')).toBe('Its chain')
    expect(links(nav)).toEqual([['Run 5304', '/runs/5304'], ['Run 5301', '/runs/5301'], ['The runs of this chain', '/runs?chain=5301']])
  })

  // Fails without: plain words for a run that is no longer stored, whose page would say it is not there.
  it('names a run that is gone without a link', () => {
    const chain = spentChain()
    const nav = drawPlace({ ...chain, began_at: null, rows: chain.rows.slice(1) }, 5306)

    expect(links(nav)).toEqual([['Run 5304', '/runs/5304'], ['The runs of this chain', '/runs?chain=5301']])
    expect(nav.textContent).toContain('in the chain that Run 5301 began.')
  })
})
