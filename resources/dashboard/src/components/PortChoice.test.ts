import { afterEach, describe, expect, it } from 'vitest'
import { createApp, h, type App } from 'vue'
import PortChoice from './PortChoice.vue'

let app: App | null = null

afterEach(() => {
  app?.unmount()
  app = null
  document.body.innerHTML = ''
})

describe('PortChoice', () => {
  it('puts the id it is given on the port\'s name, so a button beside it can be described by the port', () => {
    // Fails without: :id="nameId" on the port's name in PortChoice.vue.
    const root = document.createElement('div')
    document.body.append(root)
    app = createApp({ render: () => h(PortChoice, { port: 'else', value: 'declined', targets: ['declined', 'answered'], nameId: 'p-port-1' }) })
    app.mount(root)

    expect(root.querySelector('[id="p-port-1"]')?.textContent).toBe('else')
    expect(root.querySelector('label')?.textContent?.trim()).toBe('else leads to')
  })
})
