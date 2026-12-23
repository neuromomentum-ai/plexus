import { describe, expect, it } from 'vitest'
import { h } from 'vue'
import PortChoice from './PortChoice.vue'
import { mountsApps } from '../testing'

const { mount } = mountsApps()

describe('PortChoice', () => {
  it('puts the id it is given on the port\'s name, so a button beside it can be described by the port', () => {
    // Fails without: :id="nameId" on the port's name in PortChoice.vue.
    const { root } = mount({ render: () => h(PortChoice, { port: 'else', value: 'declined', targets: ['declined', 'answered'], nameId: 'p-port-1' }) })

    expect(root.querySelector('[id="p-port-1"]')?.textContent).toBe('else')
    expect(root.querySelector('label')?.textContent?.trim()).toBe('else leads to')
  })
})
