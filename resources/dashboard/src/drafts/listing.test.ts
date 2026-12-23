import { beforeEach, describe, expect, it } from 'vitest'
import { h } from 'vue'
import { configuredAt, mountsApps } from '../testing'
import { useListed } from './listing'
import { remove, write } from './store'
import { draftEntry } from './testing'

const { mount } = mountsApps()

const entry = draftEntry('case', '7')

beforeEach(() => {
  localStorage.clear()
  configuredAt('/plexus', 'anna')
})

describe('useListed', () => {
  // Fails without: what is shown of the kept drafts stays as it was when the page opened.
  it('follows what is kept and removed', () => {
    let listed!: ReturnType<typeof useListed>
    mount({
      setup() {
        listed = useListed()

        return () => h('p')
      },
    })

    expect(listed.value).toEqual([])
    write(entry)
    expect(listed.value.map(({ id }) => id)).toEqual(['7'])
    remove('case', '7')
    expect(listed.value).toEqual([])

    write(entry)
    localStorage.clear()
    window.dispatchEvent(new StorageEvent('storage', { key: null, storageArea: localStorage }))
    expect(listed.value).toEqual([])
  })
})
