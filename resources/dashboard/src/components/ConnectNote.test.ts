import { afterEach, beforeEach, describe, expect, it } from 'vitest'
import { createApp, h, nextTick } from 'vue'
import ConnectNote from './ConnectNote.vue'

/** The size every element is measured at: jsdom lays nothing out, so each reads as these words would. */
const WIDTH = 200
const HEIGHT = 26

describe('ConnectNote', () => {
  const measured = Object.getOwnPropertyDescriptors(HTMLElement.prototype)

  beforeEach(() => {
    Object.defineProperty(HTMLElement.prototype, 'offsetWidth', { configurable: true, get: () => WIDTH })
    Object.defineProperty(HTMLElement.prototype, 'offsetHeight', { configurable: true, get: () => HEIGHT })
  })

  afterEach(() => {
    Object.defineProperty(HTMLElement.prototype, 'offsetWidth', measured.offsetWidth!)
    Object.defineProperty(HTMLElement.prototype, 'offsetHeight', measured.offsetHeight!)
  })

  it('stands under a card at the drawing\'s top edge, not moved down onto it', async () => {
    // Fails without: the place that fits the drawing unmoved preferred in `place` of ConnectNote.vue (watched failing
    // before it was written: the words, over the card and moved in from the top edge, stood on its header).
    const by = { x: 100, y: 10, width: 280, height: 100 }
    const root = document.createElement('div')
    const app = createApp({
      render: () => h(ConnectNote, { drop: 'valid', port: 'else', to: 'declined', by, pointer: { x: 240, y: 60 }, room: { width: 800, height: 600 } }),
    })

    app.mount(root)
    await nextTick()
    const words = root.querySelector<HTMLElement>('.plexus-connect-words')!

    // Under the card, 12 px from it, from its left edge.
    expect([words.style.left, words.style.top]).toEqual(['100px', '122px'])
    app.unmount()
  })

  it('says over the card the port already leads to that it leads there, as the words of a card that takes the port', async () => {
    // Fails without: alreadyOver() chosen in `pieces` of ConnectNote.vue for `already` (watched failing before it was
    // written, and tried by hand).
    const by = { x: 100, y: 200, width: 280, height: 100 }
    const root = document.createElement('div')
    const app = createApp({
      render: () => h(ConnectNote, { drop: 'valid', already: true, port: 'else', to: 'answered', by, pointer: null, room: { width: 800, height: 600 } }),
    })

    app.mount(root)
    await nextTick()
    const words = root.querySelector<HTMLElement>('.plexus-connect-words')!

    expect(words.textContent).toBe('else already leads to answered')
    expect([...words.querySelectorAll('.font-mono')].map((id) => id.textContent)).toEqual(['else', 'answered'])
    expect(words.getAttribute('aria-hidden')).toBe('true')
    app.unmount()
  })
})
