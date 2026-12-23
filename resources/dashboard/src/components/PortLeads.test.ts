import { describe, expect, it } from 'vitest'
import { h, nextTick } from 'vue'
import PortLeads from './PortLeads.vue'
import { words, mountsApps } from '../testing'

const { mount } = mountsApps()

describe('PortLeads', () => {
  // Fails without: the port, the words "leads to" and a button naming the node that says which node it chose.
  it('names the node a port leads to and says it when the button is pressed', async () => {
    const chosen: string[] = []
    const { root } = mount({ render: () => h(PortLeads, { port: 'ok', to: 'reply', onSelect: (to: string) => chosen.push(to) }) })
    await nextTick()
    const item = root.querySelector('li')!

    expect(words(item)).toBe('ok leads to reply')
    item.querySelector('button')!.click()
    expect(chosen).toEqual(['reply'])
  })

  // Fails without: the words "leads nowhere" and no button for a port that has no node.
  it('says a port leads nowhere when it has no node', async () => {
    const { root } = mount({ render: () => h(PortLeads, { port: 'ok', to: null }) })
    await nextTick()
    const item = root.querySelector('li')!

    expect(words(item)).toBe('ok leads nowhere')
    expect(item.querySelector('button')).toBeNull()
  })
})
