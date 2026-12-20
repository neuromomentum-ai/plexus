import { effectScope, ref } from 'vue'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { ApiError } from '../api'
import type { GraphCheck, GraphNode } from '../types'
import { useGraphCheck, withChecked } from './check'
import type { Graph } from './edit'

const post = vi.hoisted(() => vi.fn())

vi.mock('../api', async (original) => ({ ...(await original<typeof import('../api')>()), post }))

const node = (id: string, more: Partial<GraphNode> = {}): GraphNode => ({
  id,
  type: 'agent',
  known: true,
  trigger: false,
  calls_model: false,
  ports: ['out'],
  config: {},
  ...more,
})

const graphOf = (...nodes: GraphNode[]): Graph => ({ nodes, edges: [] })

const answerOf = (nodes: (GraphNode & { problems: string[] })[], problems: string[] = [], valid = true): GraphCheck => ({
  graph: { nodes, edges: [] },
  problems,
  valid,
  cases_name: {},
  cases_judge: null,
})

describe('withChecked', () => {
  it('takes problems, ports, known, trigger and calls_model from the answer, never the config', () => {
    const typed = graphOf(node('a', { config: { prompt: 'typed since' } }))
    const answer = answerOf([
      { ...node('a', { ports: ['x', 'y'], known: false, trigger: true, calls_model: true, config: { prompt: 'older' } }), problems: ['No prompt.'] },
    ])

    const merged = withChecked(typed, answer)

    expect(merged.nodes[0]).toEqual({
      ...node('a', { ports: ['x', 'y'], known: false, trigger: true, calls_model: true, config: { prompt: 'typed since' } }),
      problems: ['No prompt.'],
    })
  })

  it('takes what the node reads from the answer: a setting typed since may read another node', () => {
    const typed = graphOf(node('a', { reads: ['input.text'], config: { prompt: '{{ nodes.b.text }}' } }))
    const merged = withChecked(typed, answerOf([{ ...node('a', { reads: ['nodes.b.text'] }), problems: [] }]))

    expect(merged.nodes[0]!.reads).toEqual(['nodes.b.text'])
    expect(merged.nodes[0]!.config).toEqual({ prompt: '{{ nodes.b.text }}' })
  })

  it('takes what the node gives and the state of each path it reads from the answer, never the config', () => {
    // Fails without: `gives: found.gives, states: found.states` in withChecked().
    const typed = graphOf(node('a', { gives: null, states: {}, config: { prompt: '{{ nodes.b.text }}' } }))
    const gives = [{ path: 'text', type: 'string' as const }]
    const answer = answerOf([{ ...node('a', { gives, states: { 'nodes.b.text': 'gone' }, config: { prompt: 'older' } }), problems: [] }])

    const merged = withChecked(typed, answer)

    expect(merged.nodes[0]!.gives).toEqual(gives)
    expect(merged.nodes[0]!.states).toEqual({ 'nodes.b.text': 'gone' })
    expect(merged.nodes[0]!.config).toEqual({ prompt: '{{ nodes.b.text }}' })
  })

  it('keeps a node the answer does not hold as it was, and the edges as they were', () => {
    const stored: Graph = { nodes: [node('a', { problems: ['old'] }), node('b')], edges: [{ from: 'a', port: 'out', to: 'b' }] }
    const merged = withChecked(stored, answerOf([{ ...node('b', { ports: [] }), problems: [] }]))

    expect(merged.nodes[0]).toBe(stored.nodes[0])
    expect(merged.nodes[1]!.ports).toEqual([])
    expect(merged.edges).toBe(stored.edges)
  })

  it.each(['__proto__', 'constructor', 'toString', '12'])('matches a node whose id is %s', (id) => {
    const merged = withChecked(graphOf(node(id)), answerOf([{ ...node(id, { ports: ['q'] }), problems: ['bad'] }]))

    expect(merged.nodes[0]!.ports).toEqual(['q'])
    expect(merged.nodes[0]!.problems).toEqual(['bad'])
  })

  it('ignores a node of the answer that the graph lacks', () => {
    expect(withChecked(graphOf(node('a')), answerOf([{ ...node('zz'), problems: ['x'] }])).nodes.map((one) => one.id)).toEqual(['a'])
  })
})

interface Pending {
  path: string
  body: { graph: { nodes: { id: string; config: unknown }[] }; from: number }
  answer: (status: number, body?: unknown) => Promise<void>
}

let requests: Pending[] = []
let scope: ReturnType<typeof effectScope> | null = null

beforeEach(() => {
  vi.useFakeTimers()
  requests = []
  post.mockReset()
  post.mockImplementation(
    (path: string, body: Pending['body']) =>
      new Promise((resolve, reject) => {
        requests.push({
          path,
          body,
          answer: async (status, reply) => {
            if (status === 200) {
              resolve(reply)
            } else {
              reject(status === 0 ? new TypeError('Failed to fetch') : new ApiError(status, typeof reply === 'string' ? reply : null))
            }

            await vi.advanceTimersByTimeAsync(0)
          },
        })
      }),
  )
})

afterEach(() => {
  scope?.stop()
  scope = null
  vi.useRealTimers()
})

function checker() {
  const graph = ref<Graph | null>(graphOf(node('a', { config: { n: 0 } })))
  const from = ref<number | null>(7)
  const edited = ref(false)
  scope = effectScope()
  const check = scope.run(() => useGraphCheck({ graph: () => graph.value, from: () => from.value, edited: () => edited.value }))!

  /** An edit: the copy changes to a new graph whose node `a` holds `n`. */
  const edit = (n: number) => {
    edited.value = true
    graph.value = graphOf(node('a', { config: { n } }))
  }

  /** Back to the stored graph. */
  const undo = () => {
    edited.value = false
    graph.value = graphOf(node('a', { config: { n: 0 } }))
  }

  return { ...check, graph, from, edited, edit, undo }
}

const good = (id = 'a') => answerOf([{ ...node(id), problems: [] }])

describe('useGraphCheck', () => {
  it('asks nothing of a page that is not edited', async () => {
    const check = checker()
    check.graph.value = graphOf(node('a'))
    await vi.advanceTimersByTimeAsync(2000)

    expect(requests).toHaveLength(0)
    expect(check.state.value).toBe('idle')
    expect(check.nodes.value).toEqual(new Map())
  })

  it('is checking from the first edit, posts 400 ms after the last of three quick edits, once', async () => {
    const check = checker()

    check.edit(1)
    expect(check.state.value).toBe('checking')
    await vi.advanceTimersByTimeAsync(300)
    check.edit(2)
    await vi.advanceTimersByTimeAsync(300)
    check.edit(3)
    await vi.advanceTimersByTimeAsync(399)
    expect(requests).toHaveLength(0)

    await vi.advanceTimersByTimeAsync(1)
    expect(requests).toHaveLength(1)
    expect(requests[0]!.path).toBe('graphs/check')
    expect(requests[0]!.body.from).toBe(7)
    expect(requests[0]!.body.graph.nodes[0]!.config).toEqual({ n: 3 })
    expect(check.state.value).toBe('checking')
  })

  it('holds the answer in the page\'s words: "connection" where the engine says "edge"', async () => {
    const check = checker()
    check.edit(1)
    await vi.advanceTimersByTimeAsync(400)
    await requests[0]!.answer(
      200,
      answerOf([{ ...node('a'), problems: ['no edge reaches this node from the trigger', 'Too bad.'] }], ['a.out: more than one edge leaves this port', 'edge a.out -> b: no node b'], false),
    )

    expect(check.nodes.value.get('a')).toEqual(['no connection reaches this node from the trigger', 'Too bad.'])
    expect(check.problems.value).toEqual(['a.out: more than one connection leaves this port', 'connection a.out -> b: no node b'])
    expect(check.answer.value?.graph.nodes[0]!.problems).toEqual(['no connection reaches this node from the trigger', 'Too bad.'])
  })

  it('is checked with the problems of the answer once it arrives', async () => {
    const check = checker()
    check.edit(1)
    await vi.advanceTimersByTimeAsync(400)
    await requests[0]!.answer(200, answerOf([{ ...node('a', { ports: ['p'] }), problems: ['Too bad.'] }], ['No trigger.'], false))

    expect(check.state.value).toBe('checked')
    expect(check.nodes.value).toEqual(new Map([['a', ['Too bad.']]]))
    expect(check.problems.value).toEqual(['No trigger.'])
    expect(check.valid.value).toBe(false)
    expect(check.answer.value!.graph.nodes[0]!.ports).toEqual(['p'])
  })

  it.each(['__proto__', 'constructor', 'toString'])('keeps the problems of a node named %s', async (id) => {
    const check = checker()
    check.edit(1)
    await vi.advanceTimersByTimeAsync(400)
    await requests[0]!.answer(200, answerOf([{ ...node(id), problems: ['bad'] }], [], false))

    expect(check.nodes.value.get(id)).toEqual(['bad'])
    expect(check.nodes.value.size).toBe(1)
  })

  it('drops an answer that arrives after a newer edit was sent', async () => {
    const check = checker()
    check.edit(1)
    await vi.advanceTimersByTimeAsync(400)
    check.edit(2)
    await vi.advanceTimersByTimeAsync(400)
    expect(requests).toHaveLength(2)

    await requests[0]!.answer(200, answerOf([{ ...node('a'), problems: ['for one'] }], [], false))
    expect(check.state.value).toBe('checking')
    expect(check.nodes.value).toEqual(new Map())

    await requests[1]!.answer(200, good())
    expect(check.state.value).toBe('checked')
    expect(check.valid.value).toBe(true)
  })

  it('drops an answer that arrives after a newer edit that has not been sent yet', async () => {
    const check = checker()
    check.edit(1)
    await vi.advanceTimersByTimeAsync(400)
    check.edit(2)
    await requests[0]!.answer(200, good())

    expect(check.state.value).toBe('checking')
    expect(check.answer.value).toBeNull()
  })

  it('goes back to idle, and drops the answer to come, when the graph is unedited again', async () => {
    const check = checker()
    check.edit(1)
    await vi.advanceTimersByTimeAsync(400)
    check.undo()
    expect(check.state.value).toBe('idle')

    await requests[0]!.answer(200, answerOf([{ ...node('a'), problems: ['x'] }], [], false))
    expect(check.state.value).toBe('idle')
    expect(check.nodes.value).toEqual(new Map())
  })

  it('sends nothing for an edit undone before the 400 ms are up', async () => {
    const check = checker()
    check.edit(1)
    await vi.advanceTimersByTimeAsync(200)
    check.undo()
    await vi.advanceTimersByTimeAsync(1000)

    expect(requests).toHaveLength(0)
    expect(check.state.value).toBe('idle')
  })

  it.each([
    [401, 'ended'],
    [419, 'ended'],
    [403, 'refused'],
    [500, 'failed'],
    [0, 'failed'],
  ] as const)('is %s: %s', async (status, state) => {
    const check = checker()
    check.edit(1)
    await vi.advanceTimersByTimeAsync(400)
    await requests[0]!.answer(status)

    expect(check.state.value).toBe(state)
    expect(check.sentence.value).toBeNull()
  })

  it('keeps the server sentence of a 422', async () => {
    const check = checker()
    check.edit(1)
    await vi.advanceTimersByTimeAsync(400)
    await requests[0]!.answer(422, 'A number in the graph is not finite.')

    expect(check.state.value).toBe('failed')
    expect(check.sentence.value).toBe('A number in the graph is not finite.')
  })

  it('checks again after a failure when the graph is edited again', async () => {
    const check = checker()
    check.edit(1)
    await vi.advanceTimersByTimeAsync(400)
    await requests[0]!.answer(500)
    check.edit(2)
    expect(check.state.value).toBe('checking')
    await vi.advanceTimersByTimeAsync(400)
    await requests[1]!.answer(200, good())

    expect(check.state.value).toBe('checked')
  })

  it('is unanswered from a check that gave no answer, also while the next is on its way, until one answers or the graph is not edited', async () => {
    // Fails without: `unanswered.value = true` where the state is set by `stateOf(failure)` in ask(), or `unanswered` kept through the state `checking` (it must not be emptied there).
    const check = checker()
    expect(check.unanswered.value).toBe(false)

    check.edit(1)
    expect(check.unanswered.value).toBe(false)
    await vi.advanceTimersByTimeAsync(400)
    await requests[0]!.answer(500)
    expect(check.unanswered.value).toBe(true)

    check.edit(2)
    expect(check.state.value).toBe('checking')
    expect(check.unanswered.value).toBe(true)

    await vi.advanceTimersByTimeAsync(400)
    await requests[1]!.answer(200, good())
    expect(check.state.value).toBe('checked')
    expect(check.unanswered.value).toBe(false)

    check.edit(3)
    await vi.advanceTimersByTimeAsync(400)
    await requests[2]!.answer(419)
    expect(check.unanswered.value).toBe(true)
    check.undo()
    expect(check.state.value).toBe('idle')
    expect(check.unanswered.value).toBe(false)
  })

  it('resets everything when the version changes, and drops the answer of the one left', async () => {
    const check = checker()
    check.edit(1)
    await vi.advanceTimersByTimeAsync(400)
    check.from.value = 8
    expect(check.state.value).toBe('idle')

    await requests[0]!.answer(200, answerOf([{ ...node('a'), problems: ['x'] }], [], false))
    expect(check.state.value).toBe('idle')
    expect(check.nodes.value).toEqual(new Map())
  })

  it('asks nothing while the version is not known', async () => {
    const check = checker()
    check.from.value = null
    check.edit(1)
    await vi.advanceTimersByTimeAsync(1000)

    expect(requests).toHaveLength(0)
  })

  it('stops its timer once its scope is stopped', async () => {
    const check = checker()
    check.edit(1)
    scope!.stop()
    scope = null
    await vi.advanceTimersByTimeAsync(1000)

    expect(requests).toHaveLength(0)
  })

  it('changes no state with an answer that arrives after its scope was stopped', async () => {
    const check = checker()
    check.edit(1)
    await vi.advanceTimersByTimeAsync(400)
    scope!.stop()
    scope = null
    await requests[0]!.answer(200, good())

    expect(check.state.value).toBe('checking')
  })
})
