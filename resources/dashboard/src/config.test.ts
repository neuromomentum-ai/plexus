import { afterEach, beforeEach, describe, expect, it } from 'vitest'
import { config, resetConfig } from './config'

beforeEach(() => {
  resetConfig()
  document.body.innerHTML = ''
})

afterEach(() => {
  document.body.innerHTML = ''
})

describe('config', () => {
  it('reads the path from the data block', () => {
    document.body.innerHTML = '<script type="application/json" id="plexus-config">{"path":"/app/plexus"}</script>'
    expect(config().path).toBe('/app/plexus')
  })

  it('reads a path the server escaped', () => {
    document.body.innerHTML =
      '<script type="application/json" id="plexus-config">{"path":"\\u003C\\/script\\u003E"}</script>'
    expect(config().path).toBe('</script>')
  })

  const block = (config: unknown) => `<script type="application/json" id="plexus-config">${JSON.stringify(config)}</script>`

  it('reads the way back the host names, its label and its address', () => {
    document.body.innerHTML = block({ path: '/plexus', back: { label: 'Admin panel', url: '/admin' } })
    expect(config()).toEqual({ path: '/plexus', back: { label: 'Admin panel', url: '/admin' }, person: null })
  })

  it('has no way back when the page names none, or one that is not a label and an address', () => {
    for (const back of [undefined, null, 'Admin panel', [], {}, { label: 'Admin panel' }, { url: '/admin' }, { label: '', url: '/admin' }, { label: 'Admin panel', url: '' }, { label: 1, url: '/admin' }]) {
      resetConfig()
      document.body.innerHTML = block({ path: '/plexus', back })
      expect(config()).toEqual({ path: '/plexus', back: null, person: null })
    }
  })

  // Fails without: the person of the data block, under whom the edits are kept.
  it('reads the person the server names', () => {
    document.body.innerHTML = block({ path: '/plexus', person: 'abc123' })
    expect(config().person).toBe('abc123')
  })

  // Fails without: a person that is absent, empty or no string read as none.
  it('has no person when the block has none or it is no string', () => {
    for (const person of [undefined, null, 7, ['abc'], {}, '']) {
      resetConfig()
      document.body.innerHTML = block({ path: '/plexus', person })
      expect(config().person).toBeNull()
    }
  })

  it('throws when the page has no block', () => {
    expect(() => config()).toThrow("The dashboard's page carries no config.")
  })

  it('throws when the block is not readable', () => {
    document.body.innerHTML = '<script type="application/json" id="plexus-config">nope</script>'
    expect(() => config()).toThrow("The dashboard's page carries no config.")
  })
})
