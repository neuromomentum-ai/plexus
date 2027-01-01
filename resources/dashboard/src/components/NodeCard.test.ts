// @vitest-environment jsdom
import { createApp, h } from 'vue'
import { describe, expect, it, vi } from 'vitest'
import type { GraphNode, NodeCall, Registry } from '../types'
import { MARK_CLASS, type StepMark } from '../graph/marks'
import NodeCard from './NodeCard.vue'
import { REGISTRY } from './testing'

// A real handle needs the node Vue Flow would draw round it.
vi.mock('@vue-flow/core', () => ({ Handle: { render: () => null }, Position: { Left: 'left', Right: 'right' } }))

const agent = (config: Record<string, unknown>, more: Partial<GraphNode> = {}): GraphNode => ({
  id: 'summarize', type: 'agent', known: true, trigger: false, calls_model: true, ports: ['out'], config, ...more,
})

function mounted(props: { node: GraphNode; registry?: Registry | null; mark?: StepMark | null; chosen?: boolean }): HTMLElement {
  const root = document.createElement('div')

  createApp({ render: () => h(NodeCard, { chosen: false, mark: null, ...props, connectable: false, nodeOf: () => undefined }) }).mount(root)

  return root.firstElementChild as HTMLElement
}

const rowsOf = (card: HTMLElement): HTMLElement[] => [...card.querySelectorAll<HTMLElement>('[data-card-line]')]

describe('NodeCard', () => {
  // Fails without: up to three rows under a card's head, each cut and titled with the whole of it.
  it('draws the lines of its step, one row each', () => {
    const card = mounted({ node: agent({ instructions: 'Write a summary of the article in three sentences.', model: 'demo-model', tools: ['search'] }), registry: REGISTRY })
    const rows = rowsOf(card)

    expect(rows.map((row) => row.textContent!.trim())).toEqual(['Write a summary of the article in three sentences.', 'demo-model', 'Can use: search'])
    expect(rows.map((row) => row.title)).toEqual(rows.map((row) => row.textContent!.trim()))
    expect(rows.every((row) => row.style.height === '24px')).toBe(true)
    expect(card.style.height).toBe(`${56 + 3 * 24 + 24}px`)
  })

  // Fails without: the first line in the ink's colour and the others muted; a warning keeps its colour wherever it stands.
  it('colours the first line in ink, the others muted and a warning as a warning', () => {
    const call: NodeCall = { node: 'summarize', flow: { slug: 'b', name: 'B' }, version: { number: 2, hash: 'abc' }, active: { number: 3, hash: 'def' }, behind: true }
    const colours = (node: GraphNode) => rowsOf(mounted({ node })).map((row) => ['text-ink', 'text-muted', 'text-warn-ink'].find((name) => row.classList.contains(name)))

    expect(colours(agent({ instructions: 'Write.' }))).toEqual(['text-ink', 'text-muted'])
    expect(colours(agent({ flow: 'b', input: { order: {} } }, { type: 'subflow', calls_model: false, call }))).toEqual(['text-warn-ink', 'text-muted'])
    expect(colours(agent({}, { type: 'host.gone', known: false }))).toEqual(['text-muted'])
  })

  // Fails without: a card with no registry keeping the line whose limit it cannot say yet.
  it('keeps the row of a limit it does not know', () => {
    const rows = rowsOf(mounted({ node: agent({ question: 'Publish this?' }, { type: 'approval', calls_model: false }) }))

    expect(rows.map((row) => [row.textContent!.trim(), row.style.height])).toEqual([['Publish this?', '24px'], ['Waits for an answer', '24px']])
  })

  // Fails without: a card that takes the marks of a run.
  it('takes the marks of a run', () => {
    const none: StepMark = { played: false, earlier: false, atWork: false, waits: false, failed: false, chip: null, visits: null }
    const node = agent({})
    const marked = (mark: Partial<StepMark>, chosen = false) => mounted({ node, chosen, mark: { ...none, ...mark } })
    const holds = (card: HTMLElement, names: string) => names.split(' ').every((name) => card.querySelector(`.${name}`) !== null)
    const atWork = marked({ played: true, atWork: true, chip: 'running 4 s' })

    expect(holds(atWork, MARK_CLASS.halo)).toBe(true)
    expect(atWork.textContent).toContain('running 4 s')
    expect(atWork.style.boxShadow).toBe('0 0 0 2px var(--color-accent)')
    expect(marked({ played: true, earlier: true }).style.boxShadow).toBe('0 0 0 2px var(--color-accent-pale)')
    expect(marked({ played: true, failed: true }).querySelector('svg.stroke-fail-ink')).not.toBeNull()
    expect(marked({ played: true, visits: 2 }).textContent).toContain('2×')
    expect(marked({ played: true, atWork: true, chip: 'running 4 s' }, true).style.boxShadow).toContain('var(--color-ring-tint)')
    expect(mounted({ node }).style.boxShadow).toBe('var(--shadow-card)')
  })
})

describe('the words a card is named by', () => {
  // Fails without: the rows cut for the card's text, with the whole of each in its title alone.
  it('holds the first words of a long text and the whole in the title', () => {
    const long = 'word '.repeat(1200).trim()
    const row = rowsOf(mounted({ node: agent({ instructions: long }) }))[0]!

    expect(row.textContent!.trim()).toBe(`${long.slice(0, 120)}…`)
    expect(row.title).toBe(long)
  })

  // Fails without: the count, the chip and "failed" after the ports, each with its space, so the id leads.
  it('begins with the id and says the marks of a run last', () => {
    const mark: StepMark = { played: true, earlier: false, atWork: true, waits: false, failed: true, chip: 'running 4 s', visits: 2 }
    const words = mounted({ node: agent({}), mark }).textContent!.replace(/\s+/g, ' ').trim()

    expect(words.startsWith('summarize ')).toBe(true)
    expect(words.endsWith(' out 2× running 4 s failed')).toBe(true)
  })
})
