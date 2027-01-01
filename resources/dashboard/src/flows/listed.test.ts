import { describe, expect, it } from 'vitest'
import { askedOf, countsOf, FLOWS, listedOf, queryOf } from './listed'
import { listedFlow } from './testing'

const many = Array.from({ length: 53 }, (_, at) => listedFlow(`Flow ${at + 1}`, `flow-${at + 1}`))

describe('listedOf', () => {
  // Fails without: a search that looks through every flow, within the chosen button, and keeps the flows' order.
  it('lists the flows of the chosen button that hold every word typed, in their order', () => {
    const flows = [listedFlow('Weekly news', 'news', { active: true }), listedFlow('Decide', 'decide', { active: false }), listedFlow('News digest', 'digest', { active: true, failed: 3 })]

    expect(listedOf(flows, { typed: 'NEWS', of: 'all', rows: 20 }).found.map((one) => one.slug)).toEqual(['news', 'digest'])
    expect(listedOf(flows, { typed: 'news', of: 'failed', rows: 20 }).found.map((one) => one.slug)).toEqual(['digest'])
    expect(countsOf(flows)).toEqual({ all: 3, active: 2, inactive: 1, failed: 1 })
  })

  // Fails without: a word looked for in a flow's slug as well as in its name, and every word needed.
  it('finds a flow by its slug, and needs every word typed', () => {
    const flows = [listedFlow('Weekly news', 'digest'), listedFlow('Weekly report', 'report')]
    const found = (typed: string) => listedOf(flows, { typed, of: 'all', rows: 20 }).found.map((one) => one.slug)

    expect(found('gest')).toEqual(['digest'])
    expect(found('weekly port')).toEqual(['report'])
    expect(found('weekly none')).toEqual([])
  })

  // Fails without: the flows with no active version listed under their own button.
  it('lists the flows with no active version under their button', () => {
    const flows = [listedFlow('On', 'on'), listedFlow('Off', 'off', { active: false })]

    expect(listedOf(flows, { typed: '', of: 'inactive', rows: 20 }).found.map((one) => one.slug)).toEqual(['off'])
  })

  // Fails without: twenty rows shown, and a press that adds no more than are left.
  it('shows the rows asked for and says how many a press adds', () => {
    const at = (rows: number) => {
      const { found, shown, next } = listedOf(many, { typed: '', of: 'all', rows })

      return [found.length, shown.length, next]
    }

    expect(at(20)).toEqual([53, 20, 20])
    expect(at(40)).toEqual([53, 40, 13])
    expect(at(60)).toEqual([53, 53, 0])
  })
})

describe('the address of Flows', () => {
  // Fails without: the address keeping what was typed and chosen, and nothing where nothing was.
  it('reads the address and writes it back, leaving out what is as it starts', () => {
    expect(askedOf({ q: 'news', of: 'active', rows: '40' })).toEqual({ typed: 'news', of: 'active', rows: 40 })
    expect(askedOf({ of: 'archived', rows: '7' })).toEqual({ typed: '', of: 'all', rows: 20 })
    expect(queryOf({ typed: '', of: 'all', rows: 20 })).toEqual({})
    expect(queryOf({ typed: 'news', of: 'failed', rows: 40 })).toEqual({ q: 'news', of: 'failed', rows: '40' })
  })

  // Fails without: a space being typed kept, and a count of rows that is no whole number over twenty refused.
  it('keeps what was typed as it is and reads rows only as a whole number over twenty', () => {
    expect(askedOf({ q: 'weekly ' }).typed).toBe('weekly ')
    expect(queryOf({ typed: 'weekly ', of: 'all', rows: 20 })).toEqual({ q: 'weekly ' })

    for (const rows of ['20', '40.5', '4e2', '-40', 'all', '']) {
      expect(askedOf({ rows }).rows).toBe(20)
    }
  })
})

describe('the words of Flows', () => {
  // Fails without: the counts said on the buttons, beside the field and on the button for more.
  it('says how many flows a button holds, how many are listed and how many a press shows', () => {
    expect(FLOWS.button('active', 32)).toBe('Active 32')
    expect(FLOWS.found(6, 53)).toBe('6 of 53 flows')
    expect(FLOWS.found(1, 1)).toBe('1 of 1 flow')
    expect(FLOWS.next(20)).toBe('Show the next 20')
    expect(FLOWS.next(1)).toBe('Show the next 1')
  })
})
