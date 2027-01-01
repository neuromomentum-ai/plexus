import { beforeEach, describe, expect, it, vi } from 'vitest'

type Module = typeof import('./valueSide')

let useValueSide: Module['useValueSide']

// The choice is one for the module, so each test loads it afresh.
beforeEach(async () => {
  localStorage.clear()
  vi.resetModules()
  useValueSide = (await import('./valueSide')).useValueSide
})

const refuse = (): never => {
  throw new Error('refused')
}
const storage = (over: Partial<Storage>) => () => ({ getItem: () => null, setItem: () => {}, ...over }) as Storage

describe('useValueSide', () => {
  // Fails without: fields being the view of a person who never chose.
  it('is fields with nothing stored', () => {
    expect(useValueSide().side.value).toBe('fields')
  })

  // Fails without: the view chosen remembered in the browser.
  it('writes the view chosen and reads it at the next call', () => {
    useValueSide().turn('json')

    expect(localStorage.getItem('plexus:value-view')).toBe('json')
    expect(useValueSide().side.value).toBe('json')
  })

  // Fails without: one choice for every value, so that all viewers of a page turn at once.
  it('turns every viewer of the page', () => {
    const one = useValueSide()
    const other = useValueSide()

    one.turn('json')

    expect(other.side.value).toBe('json')
  })

  // Fails without: the choice staying with the page where the storage refuses it.
  it('keeps the choice for the page where the storage refuses', () => {
    useValueSide(storage({ setItem: refuse })).turn('json')

    expect(useValueSide(storage({ setItem: refuse })).side.value).toBe('json')
    expect(useValueSide(storage({ getItem: refuse })).side.value).toBe('json')
    expect(useValueSide(refuse).side.value).toBe('json')
  })

  // Fails without: a word that names no view read as fields.
  it('reads another stored word as fields', () => {
    localStorage.setItem('plexus:value-view', 'xml')

    expect(useValueSide().side.value).toBe('fields')
  })

  // Fails without: the storage read at each call, so a cleared one starts over.
  it('is fields again once the storage is emptied', () => {
    useValueSide().turn('json')
    localStorage.clear()

    expect(useValueSide().side.value).toBe('fields')
  })
})
