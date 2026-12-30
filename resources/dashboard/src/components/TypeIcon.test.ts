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

  // Fails without: the output mark struck through for the type fail, told apart from the output's own.
  it('draws two shapes for fail and one for output', () => {
    expect(shapes('fail')).toEqual(['rect', 'path'])
    expect(shapes('output')).toEqual(['rect'])
  })

  // Fails without: Transform drawn with the mark of a host's own type: two rows with an arrow between them.
  it('draws two rows and an arrow for transform', () => {
    expect(shapes('transform')).toEqual(['rect', 'rect', 'path'])
  })

  // Fails without: For each drawn with the mark of a host's own type: an arrow that turns round a dot.
  it('draws an arrow round a dot for foreach', () => {
    expect(shapes('foreach')).toEqual(['path', 'path', 'circle'])
  })
})
