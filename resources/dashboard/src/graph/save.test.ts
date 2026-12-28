import { effectScope, ref } from 'vue'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { ApiError } from '../api'
import { layoutTroubled, layoutWords, useLayoutSave } from './save'
import { flush } from '../testing'

const put = vi.hoisted(() => vi.fn())

vi.mock('../api', async (original) => ({ ...(await original<typeof import('../api')>()), put }))

/** Each request answers only when the test says so. */
interface Pending {
  path: string
  body: unknown
  answer: (status: number) => Promise<void>
}

let requests: Pending[] = []

beforeEach(() => {
  requests = []
  put.mockReset()
  put.mockImplementation(
    (path: string, body: unknown) =>
      new Promise((resolve, reject) => {
        requests.push({
          path,
          body,
          answer: async (status) => {
            if (status === 200) {
              resolve({ positions: {} })
            } else {
              reject(status === 0 ? new TypeError('Failed to fetch') : new ApiError(status))
            }

            await flush()
          },
        })
      }),
  )
})

const at = (x: number) => ({ start: { x, y: 0 } })

function saver(id = ref<number | null>(1)) {
  const scope = effectScope()
  const layout = scope.run(() => useLayoutSave(() => id.value))!

  return { ...layout, id, scope }
}

let scope: ReturnType<typeof effectScope> | null = null

afterEach(() => {
  scope?.stop()
  scope = null
})

describe('useLayoutSave', () => {
  it('is idle until asked, then saving, then saved after a 200', async () => {
    const layout = saver()
    scope = layout.scope
    expect(layout.state.value).toBe('idle')

    layout.save(at(10))
    expect(layout.state.value).toBe('saving')
    expect(requests).toHaveLength(1)
    expect(requests[0]!.path).toBe('versions/1/layout')
    expect(requests[0]!.body).toEqual({ positions: at(10) })

    await requests[0]!.answer(200)
    expect(layout.state.value).toBe('saved')
  })

  it('keeps one request in flight, and sends only the latest arrangement asked for meanwhile', async () => {
    const layout = saver()
    scope = layout.scope

    layout.save(at(1))
    layout.save(at(2))
    layout.save(at(3))
    layout.save(at(4))
    expect(requests).toHaveLength(1)

    await requests[0]!.answer(200)
    expect(layout.state.value).toBe('saving')
    expect(requests).toHaveLength(2)
    expect(requests[1]!.body).toEqual({ positions: at(4) })

    await requests[1]!.answer(200)
    expect(requests).toHaveLength(2)
    expect(layout.state.value).toBe('saved')
  })

  it.each([
    [401, 'ended'],
    [403, 'refused'],
    [419, 'ended'],
    [422, 'failed'],
    [500, 'lost'],
    [503, 'lost'],
    [0, 'lost'],
  ] as const)('reads a %i as %s', async (status, state) => {
    const layout = saver()
    scope = layout.scope

    layout.save(at(1))
    await requests[0]!.answer(status)

    expect(layout.state.value).toBe(state)
  })

  it('is not saved when the last arrangement failed, though an earlier one was stored', async () => {
    const layout = saver()
    scope = layout.scope

    layout.save(at(1))
    layout.save(at(2))
    await requests[0]!.answer(200)
    expect(layout.state.value).toBe('saving')
    await requests[1]!.answer(500)

    expect(layout.state.value).toBe('lost')
  })

  it('is saved when the last arrangement was stored, though an earlier one failed', async () => {
    const layout = saver()
    scope = layout.scope

    layout.save(at(1))
    layout.save(at(2))
    await requests[0]!.answer(500)
    expect(layout.state.value).toBe('saving')
    await requests[1]!.answer(200)

    expect(layout.state.value).toBe('saved')
  })

  it('is saved again by a later save after a failure', async () => {
    const layout = saver()
    scope = layout.scope

    layout.save(at(1))
    await requests[0]!.answer(500)
    expect(layout.state.value).toBe('lost')

    layout.save(at(2))
    expect(layout.state.value).toBe('saving')
    await requests[1]!.answer(200)
    expect(layout.state.value).toBe('saved')
  })

  it('sends what was waiting to the version left when its request answers, and lets neither answer touch the state', async () => {
    const layout = saver()
    scope = layout.scope

    layout.save(at(1))
    layout.save(at(2))
    layout.id.value = 2
    expect(layout.state.value).toBe('idle')

    await requests[0]!.answer(500)
    expect(layout.state.value).toBe('idle')
    expect(requests).toHaveLength(2)
    expect(requests[1]!.path).toBe('versions/1/layout')
    expect(requests[1]!.body).toEqual({ positions: at(2) })

    layout.save(at(3))
    expect(requests).toHaveLength(3)
    expect(requests[2]!.path).toBe('versions/2/layout')
    expect(layout.state.value).toBe('saving')

    await requests[1]!.answer(403)
    expect(layout.state.value).toBe('saving')
    await requests[2]!.answer(200)
    expect(layout.state.value).toBe('saved')
  })

  it('sends what was waiting when the page is gone, and changes no state', async () => {
    const layout = saver()

    layout.save(at(1))
    layout.save(at(2))
    layout.scope.stop()

    await requests[0]!.answer(200)
    expect(requests).toHaveLength(2)
    expect(requests[1]!.path).toBe('versions/1/layout')
    expect(requests[1]!.body).toEqual({ positions: at(2) })

    await requests[1]!.answer(500)
    expect(requests).toHaveLength(2)
    expect(layout.state.value).toBe('saving')
  })

  it('does not let a late answer for a version left end the new version’s request', async () => {
    const layout = saver()
    scope = layout.scope

    layout.save(at(1))
    layout.id.value = 2
    layout.save(at(2))
    await requests[0]!.answer(200)
    expect(layout.state.value).toBe('saving')

    await requests[1]!.answer(403)
    expect(layout.state.value).toBe('refused')
  })

  it('saves nothing without a version', () => {
    const layout = saver(ref<number | null>(null))
    scope = layout.scope

    layout.save(at(1))

    expect(requests).toHaveLength(0)
    expect(layout.state.value).toBe('idle')
  })

  it('drops an answer that comes after the page is gone', async () => {
    const layout = saver()

    layout.save(at(1))
    layout.scope.stop()
    await requests[0]!.answer(200)

    expect(layout.state.value).toBe('saving')
  })
})

describe('layoutWords', () => {
  it('says each state in a sentence, and nothing before a save', () => {
    expect(layoutWords).toEqual({
      idle: '',
      saving: 'Saving the layout…',
      saved: 'Layout saved.',
      refused: 'You may not save a layout: it is shown as you arranged it, and not stored.',
      ended: 'Your session has ended: reload the page to save a layout.',
      failed: 'The layout could not be saved.',
      lost: 'No answer came: the layout may have been saved. Reload the page before saving it again.',
    })
  })
})

describe('layoutTroubled', () => {
  // Fails without: the lost answer among the states the canvas draws in the failing tone.
  it('is true of each state in which the layout is not known to be stored', () => {
    expect(Object.keys(layoutWords).filter((state) => layoutTroubled(state as keyof typeof layoutWords))).toEqual(['refused', 'ended', 'failed', 'lost'])
  })
})
