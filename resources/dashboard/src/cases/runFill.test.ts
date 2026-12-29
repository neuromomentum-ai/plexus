import { beforeEach, describe, expect, it, vi } from 'vitest'
import { effectScope } from 'vue'
import { route } from '../drafts/testing'
import { useRunFill } from './runFill'

const { get } = vi.hoisted(() => ({ get: vi.fn() }))

vi.mock('../api', async (original) => ({ ...(await original<typeof import('../api')>()), get }))
vi.mock('vue-router', async () => (await import('../drafts/testing')).routerStub)

beforeEach(() => {
  get.mockReset().mockResolvedValue({ run: { id: 812 } })
  route.query = {}
})

const asked = (asks = true) => effectScope().run(() => useRunFill(() => 'f', () => asks))!

describe('the run named in the address', () => {
  // Fails without: the run of the address is not read, or what was read is not given.
  it('is read by its id', async () => {
    route.query = { run: '812' }
    const run = asked()

    expect([run.id.value, run.state.value]).toEqual([812, 'loading'])
    await vi.waitFor(() => expect(run.state.value).toBe('ready'))
    expect(get.mock.calls[0]![0]).toBe('flows/f/runs/812/case')
    expect(run.read.value).toEqual({ run: { id: 812 } })
  })

  // Fails without: what is no run's id is sent to the server, or an address with no run is called a run that is missing.
  it.each([
    ['abc', 'missing', 'There is no run abc of this flow.'],
    ['0', 'missing', 'There is no run 0 of this flow.'],
    ['', 'none', null],
    [undefined, 'none', null],
  ])('asks nothing for %j', (raw, state, sentence) => {
    route.query = raw === undefined ? {} : { run: raw }
    const run = asked()

    expect([run.id.value, run.state.value, run.missing.value]).toEqual([null, state, sentence])
    expect(get).not.toHaveBeenCalled()
  })

  // Fails without: a page that may not fill a case reads the run all the same.
  it('asks nothing where the page does not ask', () => {
    route.query = { run: '812' }

    expect(asked(false).state.value).toBe('none')
    expect(get).not.toHaveBeenCalled()
  })

  // Fails without: the run read before is given for the one the address names by now.
  it('gives nothing of a run the address names no more', async () => {
    route.query = { run: '812' }
    const run = asked()
    await vi.waitFor(() => expect(run.state.value).toBe('ready'))

    route.query = { run: '813' }

    expect([run.state.value, run.read.value]).toEqual(['loading', null])
  })
})
