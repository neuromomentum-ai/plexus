import { expect, it } from 'vitest'
import type { CatalogEntry } from '../types'
import { HELD, modelHeld, parted, providerHeld } from './held'

const model = (over: Partial<CatalogEntry> = {}) => ({ model: 'x', from: 'plexus', added: false, at: null, default: false, used_by: 0, ...over }) as CatalogEntry

// Fails without: a row in use never being held back.
it('holds back only a provider nobody can use and a model of Plexus nobody touched', () => {
  expect(providerHeld({ name: 'x', set: false, last4: null, default: false, models: 0 })).toBe(true)
  expect(providerHeld({ name: 'x', set: true, last4: null, default: false, models: 0 })).toBe(false)
  expect(providerHeld({ name: 'x', set: false, last4: null, default: true, models: 0 })).toBe(false)
  expect(providerHeld({ name: 'x', set: false, last4: null, default: false, models: 16 })).toBe(false)

  expect(modelHeld(model({ from: 'plexus' }))).toBe(true)
  for (const kept of [{ from: 'config' }, { from: 'here' }, { added: true }, { used_by: 1 }, { default: true }, { at: '2026-12-30T10:00:00Z' }] as const) {
    expect(modelHeld(model(kept))).toBe(false)
  }
})

// Fails without: the listed rows and the held ones each in the order given.
it('parts the rows and keeps their order', () => {
  expect(parted([1, 2, 3, 4], (row) => row % 2 === 0)).toEqual({ listed: [1, 3], held: [2, 4] })
})

// Fails without: the counted words of the two buttons.
it('says how many rows each button shows', () => {
  expect([HELD.providers(17), HELD.providers(1)]).toEqual(['Show the 17 providers with no key and no model', 'Show the 1 provider with no key and no model'])
  expect([HELD.models(16), HELD.models(1)]).toEqual(['Show the 16 models Plexus brings that no node uses', 'Show the 1 model Plexus brings that no node uses'])
})
