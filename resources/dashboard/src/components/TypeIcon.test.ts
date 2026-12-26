import { describe, expect, it } from 'vitest'
import { h } from 'vue'
import { mountsApps } from '../testing'
import TypeIcon from './TypeIcon.vue'

const { mount } = mountsApps()

describe('TypeIcon', () => {
  const shapes = (type: string): string[] => [...mount({ render: () => h(TypeIcon, { type }) }).root.querySelectorAll('svg > *')].map((shape) => shape.tagName.toLowerCase())

  // Fails without: a mail trigger is drawn with the mark of a host's own type.
  it('draws the envelope for trigger.mail', () => {
    expect(shapes('trigger.mail')).toEqual(['rect', 'path'])
    expect(shapes('acme.own')).toEqual(['path'])
  })
})
