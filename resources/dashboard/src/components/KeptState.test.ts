import { describe, expect, it } from 'vitest'
import { h, nextTick, ref } from 'vue'
import KeptState from './KeptState.vue'
import type { Kept } from '../drafts/kept'
import { mountsApps, words } from '../testing'

const { mount } = mountsApps()

/** What a page knows of edits it holds; `asks` where none of them will be kept. */
const keeping = (asks = false) => ({ keptAt: ref<string | null>(null), failed: ref(false), elsewhere: ref<Kept<unknown>['elsewhere']['value']>(null), asks: () => asks })

const placeIn = (root: HTMLElement): HTMLElement | null => root.querySelector<HTMLElement>('p[aria-hidden="true"]')

describe('KeptState', () => {
  // Fails without: the four sentences, each when it is true, in one element a screen reader follows.
  it('says when the edits were kept, that they are not, and what another tab did', async () => {
    const kept = keeping()
    const { root } = mount({ render: () => h(KeptState, { kept, place: 'version' }) })
    const status = root.querySelector('[role="status"]')

    expect(words(status)).toBe('')

    kept.keptAt.value = '14:32'
    await nextTick()
    expect(words(status)).toBe('Kept in this browser at 14:32.')

    kept.failed.value = true
    await nextTick()
    expect(words(status)).toBe('This browser could not keep these edits: its storage is full or turned off. They are held only while this page is open.')

    kept.elsewhere.value = { did: 'wrote', at: '14:35' }
    await nextTick()
    expect(words(status)).toBe("Another tab changed the kept edits of this version at 14:35. What is kept is that tab's.")

    kept.elsewhere.value = { did: 'removed', at: '14:36' }
    await nextTick()
    expect(words(status)).toBe('The kept edits of this version were removed in another tab. This page still holds them.')
    expect(root.querySelector('[role="status"]')).toBe(status)
  })

  // Fails without: the place of the line held unseen from the first edit, outside the element a screen reader follows, and given up as the line comes.
  it('holds the place of the line until the edits are kept, unseen and said to nobody', async () => {
    const kept = keeping()
    const { root } = mount({ render: () => h(KeptState, { kept, place: 'version' }) })
    const place = placeIn(root)!

    expect(words(place)).toMatch(/^Kept in this browser at \d\d:\d\d\.$/)
    expect(place.classList.contains('invisible')).toBe(true)
    expect(place.closest('[role="status"]')).toBeNull()

    kept.keptAt.value = '14:32'
    await nextTick()
    const line = root.querySelector('[role="status"] p')!
    expect(placeIn(root)).toBeNull()
    expect([...line.classList, 'invisible'].sort()).toEqual([...place.classList].sort())
  })

  // Fails without: what another tab did to the edits said on of a page that has undone them.
  it('holds only the place of the line once the edits are undone', () => {
    const kept = { ...keeping(), elsewhere: ref({ did: 'removed' as const, at: '14:36' }) }
    const { root } = mount({ render: () => h(KeptState, { kept, place: 'version', undone: true }) })

    expect(words(root.querySelector('[role="status"]'))).toBe('')
    expect(words(placeIn(root))).toMatch(/^Kept in this browser at \d\d:\d\d\.$/)
  })

  // Fails without: no place held where none of the edits will be kept, or where a warning stands.
  it('holds no place where no line of kept edits will come', () => {
    const drawn = (kept: ReturnType<typeof keeping>) => mount({ render: () => h(KeptState, { kept, place: 'version' }) }).root

    expect(placeIn(drawn(keeping(true)))).toBeNull()
    expect(placeIn(drawn({ ...keeping(), failed: ref(true) }))).toBeNull()
  })
})
