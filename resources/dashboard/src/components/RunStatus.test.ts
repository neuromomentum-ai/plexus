import { describe, expect, it } from 'vitest'
import { createApp, h } from 'vue'
import RunStatus from './RunStatus.vue'

function draw(props: { status: string; failure?: string }): HTMLElement {
  const root = document.createElement('div')
  createApp({ render: () => h(RunStatus, props) }).mount(root)

  return root
}

describe('RunStatus', () => {
  // Fails without: a waiting run is drawn with the grey ring of any other status.
  it('draws a waiting run as a ring with two bars, in the ink of waiting', () => {
    const root = draw({ status: 'waiting' })

    expect(root.textContent).toBe('Waiting')
    expect(root.querySelectorAll('svg')).toHaveLength(1)
    expect(root.querySelector('svg circle')?.getAttribute('class')).toContain('stroke-warn-ink')
    expect(root.querySelector('svg path')?.getAttribute('d')).toBe('M5.6 4.9v4.2M8.4 4.9v4.2')
  })
})
