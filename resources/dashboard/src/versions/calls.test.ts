import { describe, expect, it } from 'vitest'
import { wordsOf } from '../lineParts'
import type { Callers, NodeCall } from '../types'
import { afterActivation, callersLines, callsLines } from './calls'

const call = (more: Partial<NodeCall> = {}): NodeCall => ({
  node: 'note',
  flow: { slug: 'customer-note', name: 'Customer note' },
  version: { number: 4, hash: '9c1e77a0ffffffff' },
  active: { number: 4, hash: '9c1e77a0ffffffff' },
  behind: false,
  ...more,
})
const behind = call({ active: { number: 5, hash: '41d0b6e2ffffffff' }, behind: true })
const restock = call({ node: 'fill', flow: { slug: 'restock', name: 'Restock' }, version: { number: 2, hash: '77aa' }, active: { number: 2, hash: '77aa' } })
const said = (calls: NodeCall[], state = 'draft') => callsLines({ state, calls }).map(({ parts, warns }) => [wordsOf(parts), warns])

describe("a card's lines of the flows its version calls", () => {
  // Fails without: one of the three sentences, or the warning's ink on a call that is current.
  it('says the version called, the one active there now, and what the active version goes on calling', () => {
    expect(said([call()], 'active')).toEqual([['It calls Customer note, version 4.', false]])
    expect(said([behind])).toEqual([['It calls version 4 of Customer note, and version 5 is active there now.', true]])
    expect(said([behind], 'active')).toEqual([
      ['It calls version 4 of Customer note, and version 5 is active there now. It goes on calling version 4 until a new version of this flow is drafted and evaluated.', true],
    ])
  })

  // Fails without: the flow's name leading to its versions.
  it('links the name of the flow', () => {
    const link = { text: 'Customer note', to: { name: 'versions', params: { slug: 'customer-note' } } }

    expect(callsLines({ state: 'draft', calls: [call()] })[0]!.parts).toContainEqual(link)
    expect(callsLines({ state: 'draft', calls: [behind] })[0]!.parts).toContainEqual(link)
  })

  // Fails without: one line for a flow that two nodes call, or the flows' names giving the order.
  it('gives a line a flow, in the order of the names', () => {
    expect(said([restock, call(), call({ node: 'again' })])).toEqual([
      ['It calls Customer note, version 4.', false],
      ['It calls Restock, version 2.', false],
    ])
  })

  // Fails without: the pinned version that is gone said as such; the button beside would stand with no reason.
  it('says a version that is no longer stored where another is active, and nothing of a call it cannot name', () => {
    expect(said([call({ ...behind, version: null })], 'active')).toEqual([['It calls a version of Customer note that is no longer stored, and version 5 is active there now.', true]])
    expect(said([call({ version: null, active: null })])).toEqual([])
    expect(said([call({ flow: null, version: null, active: null })])).toEqual([])
  })
})

const caller = (name: string, number: number, calls: number | null, state: 'active' | 'passed' = 'active'): Callers['shown'][number] => ({
  flow: { slug: name.toLowerCase(), name }, number, state, calls,
})

describe('the versions that call a flow, in the dialog that activates one of its versions', () => {
  const FOUR: Callers = { versions: 4, flows: 3, shown: [caller('Greeter', 3, 4), caller('Order help', 6, 4), caller('Restock', 2, 3), caller('Greeter', 4, 4, 'passed')], more: 0 }

  // Fails without: each caller's line by its state, or what becomes of an active and of a passed one.
  it('names each version with the version it calls, and says what each kind needs', () => {
    expect(callersLines(FOUR, 5, 4)).toEqual({
      heading: '4 versions of 3 other flows call a version of this flow:',
      lines: [
        'Greeter: its active version 3 calls version 4',
        'Order help: its active version 6 calls version 4',
        'Restock: its active version 2 calls version 3',
        'Greeter: its passed version 4 calls version 4',
      ],
      more: null,
      after:
        'An active version goes on calling the version it names: version 4 is retired here and still runs where it is called. A passed version that calls another version than 5 can no longer be activated. To call version 5, a flow whose version calls another one needs a new version, drafted and evaluated.',
    })
  })

  // Fails without: the singular, or the count of those the answer leaves out.
  it('says one, two of one flow, and how many more there are than it names', () => {
    expect(callersLines({ versions: 1, flows: 1, shown: [caller('Greeter', 3, 4)], more: 0 }, 5, 4)!.heading).toBe('1 version of 1 other flow calls a version of this flow:')
    expect(callersLines({ versions: 2, flows: 1, shown: [], more: 2 }, 5, 4)!.heading).toBe('2 versions of 1 other flow call a version of this flow:')
    expect(callersLines({ ...FOUR, versions: 62, flows: 41, more: 12 }, 5, 4)).toMatchObject({ heading: '62 versions of 41 other flows call a version of this flow:', more: 'and 12 more.' })
  })

  // Fails without: a retired version named only where one is, and a version that is gone said without a number.
  it('names no version retired where none answers yet, and no number of a version that is gone', () => {
    const said = callersLines({ versions: 1, flows: 1, shown: [caller('Greeter', 3, null)], more: 0 }, 5, null)!

    expect(said.lines).toEqual(['Greeter: its active version 3 calls a version that is no longer stored'])
    expect(said.after).toMatch(/^An active version goes on calling the version it names\. A passed version /)
  })

  // Fails without: null for no caller; the dialog would speak of none.
  it('says nothing where no version calls the flow', () => {
    expect(callersLines({ versions: 0, flows: 0, shown: [], more: 0 }, 5, 4)).toBeNull()
    expect(callersLines(undefined, 5, 4)).toBeNull()
  })
})

describe('what a page says of the callers once a version is active', () => {
  // Fails without: each count said only where it is one, in its number, and a caller of a later version said as another's.
  it('says who goes on calling an earlier version and which can no longer be activated', () => {
    const after = (active: number, passed: number, later = false) => afterActivation({ active, passed, later })

    expect(after(3, 1)).toBe('3 active versions of other flows go on calling an earlier version. 1 passed version can no longer be activated.')
    expect(after(1, 0)).toBe('1 active version of another flow goes on calling an earlier version.')
    expect(after(0, 2)).toBe('2 passed versions can no longer be activated.')
    expect(after(2, 0, true)).toBe('2 active versions of other flows go on calling another version.')
    expect(after(0, 0)).toBeNull()
    expect(afterActivation(undefined)).toBeNull()
  })
})
