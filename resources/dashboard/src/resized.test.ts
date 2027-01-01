import { afterEach, describe, expect, it, vi } from 'vitest'
import { defineComponent, h, nextTick, ref, useTemplateRef } from 'vue'
import { onResize } from './resized'
import { mountsApps, settle, stubResizes } from './testing'

const { mount } = mountsApps()

afterEach(() => {
  vi.unstubAllGlobals()
})

describe('onResize', () => {
  // Fails without: the observer ended with the element it watched.
  it('tells nothing of an element that has left the page', async () => {
    const resized = stubResizes()
    const told = vi.fn()
    const shown = ref(true)
    mount(defineComponent({
      setup: () => {
        onResize(useTemplateRef<HTMLElement>('one'), told)

        return () => (shown.value ? h('div', { ref: 'one' }) : null)
      },
    }))
    await settle()
    told.mockClear()
    resized()
    expect(told).toHaveBeenCalledTimes(1)

    shown.value = false
    await nextTick()
    await settle()
    resized()

    expect(told).toHaveBeenCalledTimes(1)
  })
})
