import { effectScope, ref, shallowRef } from 'vue'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { resetConfig } from '../config'
import type { Graph } from './edit'
import { announce, callsModel, savedWords, saveWords, takeAnnouncement, useVersionSave } from './saveVersion'

const graph: Graph = {
  nodes: [{ id: 'a', type: 'x', config: { k: 1 }, ports: [], known: true, trigger: true, calls_model: false, problems: [] }],
  edges: [],
}

interface Pending {
  url: string
  body: unknown
  answer: (status: number, body?: unknown) => Promise<void>
}

let requests: Pending[] = []
const flush = () => new Promise((resolve) => setTimeout(resolve, 0))

beforeEach(() => {
  resetConfig()
  document.body.innerHTML = '<script type="application/json" id="plexus-config">{"path":"/plexus"}</script>'
  requests = []
  vi.stubGlobal(
    'fetch',
    vi.fn(
      (url: string, init: RequestInit) =>
        new Promise((resolve, reject) => {
          requests.push({
            url,
            body: JSON.parse(init.body as string),
            answer: async (status, body) => {
              if (status === 0) {
                reject(new TypeError('Failed to fetch'))
              } else {
                resolve(new Response(JSON.stringify(body ?? {}), { status }))
              }

              await flush()
            },
          })
        }),
    ),
  )
})

let scope: ReturnType<typeof effectScope> | null = null

afterEach(() => {
  scope?.stop()
  scope = null
  vi.unstubAllGlobals()
})

function saver(from = ref<number | null>(7), current = shallowRef<Graph | null>(graph), note = ref('')) {
  scope = effectScope()
  const saving = scope.run(() =>
    useVersionSave({ slug: () => 'support', from: () => from.value, graph: () => current.value, positions: () => ({ a: { x: 10.4, y: 20 } }), note: () => note.value }),
  )!

  return { ...saving, from, current, note }
}

const made = (created: boolean, number = 9) => ({ version: { id: 40, number, hash: 'h', state: 'draft' }, created })

describe('the announcement that crosses a navigation', () => {
  it('is given once to the version it was made for', () => {
    announce('support', 4)

    expect(takeAnnouncement('support', '4')).toBe(4)
    expect(takeAnnouncement('support', '4')).toBeNull()
  })

  it('is given to nobody else, and is forgotten by the first page that asks, so a later visit does not hear it', () => {
    announce('support', 4)
    expect(takeAnnouncement('other', '4')).toBeNull()
    expect(takeAnnouncement('support', '4')).toBeNull()

    announce('support', 4)
    expect(takeAnnouncement('support', '5')).toBeNull()
    expect(takeAnnouncement('support', '4')).toBeNull()
  })

  it('is nothing before anything was saved', () => {
    expect(takeAnnouncement('support', '1')).toBeNull()
  })
})

describe('savedWords', () => {
  it('says what a saved version is and what it needs: evaluating too when it calls a model', () => {
    expect(savedWords(2, true)).toBe('Saved as version 2. It is a draft: it answers nobody until it is evaluated and activated.')
    expect(savedWords(11, false)).toBe('Saved as version 11. It is a draft: it answers nobody until it is activated.')
  })
})

describe('callsModel', () => {
  const node = (calls_model: boolean | null) => ({ ...graph.nodes[0]!, calls_model })

  it('is true when a node of the graph calls a model, and only then', () => {
    expect(callsModel({ nodes: [node(false), node(true)], edges: [] })).toBe(true)
    expect(callsModel({ nodes: [node(false), node(null)], edges: [] })).toBe(false)
    expect(callsModel({ nodes: [], edges: [] })).toBe(false)
  })
})

describe('saveWords', () => {
  it('says each state in its sentence', () => {
    expect(saveWords('idle', null, null)).toBe('')
    expect(saveWords('saving', null, null)).toBe('')
    expect(saveWords('created', made(true, 4), null)).toBe('Saved as version 4.')
    expect(saveWords('same', made(false, 2), null)).toBe('Nothing differs from version 2: no version was made.')
    expect(saveWords('problems', null, null)).toBe('The graph has problems: they are listed under the graph.')
    expect(saveWords('refused', null, null)).toBe('You may not save a version.')
    expect(saveWords('ended', null, null)).toBe('Your session has ended: reload the page to save. Your edits are still here.')
    expect(saveWords('again', null, 'Another version was saved at the same moment: save again.')).toBe(
      'Another version was saved at the same moment: save again.',
    )
    expect(saveWords('failed', null, 'A number in the graph is not finite.')).toBe('A number in the graph is not finite.')
    expect(saveWords('failed', null, null)).toBe('The version could not be saved.')
  })

  it('has a sentence for a 409 that gave none', () => {
    expect(saveWords('again', null, null)).toBe('Another version was saved at the same moment: save again.')
  })
})

describe('useVersionSave', () => {
  it('is idle until asked, posts the graph with its positions, the version it began from and no note when none is typed', async () => {
    const s = saver()
    expect(s.state.value).toBe('idle')

    const done = s.save()
    expect(s.state.value).toBe('saving')
    expect(requests).toHaveLength(1)
    expect(requests[0]!.url).toBe('/plexus/api/flows/support/versions')
    expect(requests[0]!.body).toEqual({
      graph: { schema: 1, nodes: [{ id: 'a', type: 'x', config: { k: 1 }, position: { x: 10, y: 20 } }], edges: [] },
      from: 7,
      note: null,
    })

    await requests[0]!.answer(201, made(true))
    expect(await done).toEqual(made(true))
    expect(s.state.value).toBe('created')
  })

  it('posts the note as typed, null for a blank one, and reads it at the click', async () => {
    // Fails without: `note: typed.trim() === '' ? null : typed` in the body useVersionSave posts.
    const s = saver(undefined, undefined, ref('  Softer decline.\n'))
    void s.save()
    s.note.value = 'Changed after the click.'
    expect((requests[0]!.body as { note: unknown }).note).toBe('  Softer decline.\n')
    await requests[0]!.answer(201, made(true))

    for (const blank of ['', '   ', ' \n']) {
      s.note.value = blank
      void s.save()
      expect((requests.at(-1)!.body as { note: unknown }).note).toBeNull()
      await requests.at(-1)!.answer(500)
    }
  })

  it('says same for a 200 that made nothing, and keeps the answered version', async () => {
    const s = saver()
    const done = s.save()
    await requests[0]!.answer(200, made(false, 3))

    expect(await done).toEqual(made(false, 3))
    expect(s.state.value).toBe('same')
    expect(s.answer.value?.version.number).toBe(3)
  })

  it('holds the problems of a 422 in the page\'s words: "connection" where the engine says "edge"', async () => {
    const s = saver()
    const done = s.save()
    await requests[0]!.answer(422, { message: 'The graph has problems.', problems: ['edge a.out -> b: no node b'], nodes: { a: ['no edge reaches this node from the trigger'] } })

    expect(await done).toBeNull()
    expect(s.refusal.value?.problems).toEqual(['connection a.out -> b: no node b'])
    expect(s.refusal.value?.nodes.get('a')).toEqual(['no connection reaches this node from the trigger'])
  })

  it('keeps the problems of a 422 with a Map of the nodes, an id __proto__ among them', async () => {
    const s = saver()
    const done = s.save()
    await requests[0]!.answer(422, JSON.parse('{"message":"The graph has problems.","problems":["No trigger."],"nodes":{"__proto__":["bad"],"a":["worse"]}}'))

    expect(await done).toBeNull()
    expect(s.state.value).toBe('problems')
    expect(s.refusal.value?.problems).toEqual(['No trigger.'])
    expect(s.refusal.value?.nodes).toBeInstanceOf(Map)
    expect(s.refusal.value?.nodes.get('__proto__')).toEqual(['bad'])
    expect(s.refusal.value?.nodes.get('a')).toEqual(['worse'])
    expect(s.refusal.value?.of).toBe(graph)
  })

  it('takes a 422 that names no problem, in either list, as a failure with the server sentence', async () => {
    const s = saver()
    const done = s.save()
    await requests[0]!.answer(422, { message: 'The graph has problems.', problems: [], nodes: {} })

    expect(await done).toBeNull()
    expect(s.state.value).toBe('failed')
    expect(s.sentence.value).toBe('The graph has problems.')
    expect(s.refusal.value).toBeNull()
  })

  it('takes the problems of nodes alone as problems', async () => {
    const s = saver()
    const done = s.save()
    await requests[0]!.answer(422, { message: 'm', problems: [], nodes: { a: ['bad'] } })
    await done

    expect(s.state.value).toBe('problems')
  })

  it('takes a 422 without problems as a failure with the server sentence', async () => {
    const s = saver()
    const done = s.save()
    await requests[0]!.answer(422, { message: 'A number in the graph is not finite.' })

    expect(await done).toBeNull()
    expect(s.state.value).toBe('failed')
    expect(s.sentence.value).toBe('A number in the graph is not finite.')
    expect(s.refusal.value).toBeNull()
  })

  it.each([
    [403, 'refused'],
    [401, 'ended'],
    [419, 'ended'],
    [404, 'failed'],
    [500, 'failed'],
    [0, 'failed'],
  ])('answers %i with %s', async (status, state) => {
    const s = saver()
    const done = s.save()
    await requests[0]!.answer(status)

    expect(await done).toBeNull()
    expect(s.state.value).toBe(state)
  })

  it('says again for a 409, with the server sentence', async () => {
    const s = saver()
    const done = s.save()
    await requests[0]!.answer(409, { message: 'Another version was saved at the same moment: save again.' })
    await done

    expect(s.state.value).toBe('again')
    expect(s.sentence.value).toBe('Another version was saved at the same moment: save again.')
  })

  it('sends nothing for a second save while one is in flight', async () => {
    const s = saver()
    const first = s.save()
    expect(await s.save()).toBeNull()
    expect(requests).toHaveLength(1)

    await requests[0]!.answer(201, made(true))
    expect(await first).toEqual(made(true))
  })

  it('can save again after an answer', async () => {
    const s = saver()
    void s.save()
    await requests[0]!.answer(500)
    void s.save()

    expect(requests).toHaveLength(2)
    expect(s.state.value).toBe('saving')
  })

  it('sends nothing without a graph or a version', async () => {
    const s = saver(ref(null))
    expect(await s.save()).toBeNull()
    s.from.value = 7
    s.current.value = null
    expect(await s.save()).toBeNull()
    expect(requests).toHaveLength(0)
    expect(s.state.value).toBe('idle')
  })

  it('drops an answer for a version the page has left', async () => {
    const s = saver()
    const done = s.save()
    s.from.value = 8
    expect(s.state.value).toBe('idle')
    await requests[0]!.answer(201, made(true))

    expect(await done).toBeNull()
    expect(s.state.value).toBe('idle')
  })

  it('changes no state after it is disposed', async () => {
    const s = saver()
    const done = s.save()
    scope!.stop()
    await requests[0]!.answer(201, made(true))

    expect(await done).toBeNull()
    expect(s.state.value).toBe('saving')
  })

  it('clears an answer and a refusal, but not while saving', async () => {
    const s = saver()
    const done = s.save()
    s.clear()
    expect(s.state.value).toBe('saving')

    await requests[0]!.answer(422, { message: 'm', problems: ['p'], nodes: {} })
    await done
    s.clear()

    expect(s.state.value).toBe('idle')
    expect(s.refusal.value).toBeNull()
    expect(s.sentence.value).toBeNull()
  })
})
