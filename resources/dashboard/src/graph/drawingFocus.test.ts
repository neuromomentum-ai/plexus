import { describe, expect, it } from 'vitest'
import { afterLoss, afterLosses, landing, stepFocus } from './drawingFocus'

const order = ['a', 'b', 'c']

describe('stepFocus', () => {
  it('goes to the next card on ArrowDown and ArrowRight', () => {
    // Fails without: `ArrowRight` in `forward` of stepFocus().
    expect(stepFocus(order, 'a', 'ArrowDown')).toBe('b')
    expect(stepFocus(order, 'b', 'ArrowRight')).toBe('c')
  })

  it('goes to the card before on ArrowUp and ArrowLeft', () => {
    // Fails without: the `-1` step of stepFocus().
    expect(stepFocus(order, 'c', 'ArrowUp')).toBe('b')
    expect(stepFocus(order, 'b', 'ArrowLeft')).toBe('a')
  })

  it('goes to the first on Home and the last on End', () => {
    // Fails without: the `Home` or `End` branch of stepFocus().
    expect(stepFocus(order, 'c', 'Home')).toBe('a')
    expect(stepFocus(order, 'a', 'End')).toBe('c')
  })

  it('stops at the ends', () => {
    // Fails without: the `Math.min`/`Math.max` clamp of stepFocus() (it would wrap round).
    expect(stepFocus(order, 'c', 'ArrowDown')).toBe('c')
    expect(stepFocus(order, 'a', 'ArrowUp')).toBe('a')
  })

  it('goes to the first from nowhere, and from a card the order lacks', () => {
    // Fails without: the `index === -1` branch of stepFocus().
    expect(stepFocus(order, null, 'ArrowDown')).toBe('a')
    expect(stepFocus(order, null, 'ArrowUp')).toBe('a')
    expect(stepFocus(order, 'gone', 'ArrowDown')).toBe('a')
  })

  it('answers null for another key and for an empty order', () => {
    // Fails without: the list of keys of stepFocus() (the empty-order guard is equivalent to what follows it, and is not shown needed).
    expect(stepFocus(order, 'a', 'x')).toBeNull()
    expect(stepFocus([], 'a', 'ArrowDown')).toBeNull()
    expect(stepFocus([], null, 'Home')).toBeNull()
  })
})

describe('landing', () => {
  it('is the last card when the order holds it', () => {
    // Fails without: the `last` branch of landing().
    expect(landing('b', ['c'], order)).toBe('b')
  })

  it('is the first chosen the order holds when the last is missing', () => {
    // Fails without: the `chosen.find` of landing(), or `order.includes(last)`.
    expect(landing('gone', ['x', 'c', 'b'], order)).toBe('c')
    expect(landing(null, ['c'], order)).toBe('c')
  })

  it('is the first when neither is held', () => {
    // Fails without: the `order[0]` fallback of landing().
    expect(landing('gone', ['x'], order)).toBe('a')
    expect(landing(null, [], order)).toBe('a')
  })

  it('is null for an empty order', () => {
    // Fails without: `order.includes(last)` in landing() (a card the order lacks would be answered).
    expect(landing('a', ['a'], [])).toBeNull()
  })
})

describe('afterLosses', () => {
  const before = ['a', 'b', 'c', 'd', 'e']

  it('is the first card of what is left that followed the first lost one', () => {
    // Fails without: the `next` of afterLosses().
    expect(afterLosses(before, ['b', 'c'], ['a', 'd', 'e'])).toBe('d')
  })

  it('goes by the first lost one along the route, whatever the order lost is given in', () => {
    // Fails without: the minimum of the lost ones' places in `before`.
    expect(afterLosses(before, ['d', 'b'], ['a', 'c', 'e'])).toBe('c')
  })

  it('is the last card before the first lost one when none follows', () => {
    // Fails without: the `previous` of afterLosses().
    expect(afterLosses(before, ['d', 'e'], ['a', 'b', 'c'])).toBe('c')
    expect(afterLosses(before, ['c', 'e'], ['a', 'b', 'd'])).toBe('d')
  })

  it('skips a following card that is lost too, and is null when nothing is left', () => {
    // Fails without: the `now.includes` filters of afterLosses().
    expect(afterLosses(before, ['b', 'c', 'd'], ['a', 'e'])).toBe('e')
    expect(afterLosses(['a', 'b'], ['a', 'b'], [])).toBeNull()
  })

  it('is the first of what is left when no neighbour is, as afterLoss is', () => {
    // Fails without: the `now[0]` fallback of afterLosses().
    expect(afterLosses(['a', 'b'], ['a'], ['z'])).toBe('z')
  })

  it('answers what afterLoss answers for one lost card', () => {
    // Pin: afterLoss() is the one-id case; its own tests above hold each branch.
    for (const [lost, now] of [['b', ['a', 'c']], ['c', ['a', 'b']], ['a', ['z']]] as const) {
      expect(afterLosses(['a', 'b', 'c'], [lost], now)).toBe(afterLoss(['a', 'b', 'c'], lost, now))
    }
  })
})

describe('afterLoss', () => {
  it('is the card that followed the lost one', () => {
    // Fails without: the `next` of afterLoss().
    expect(afterLoss(['a', 'b', 'c'], 'b', ['a', 'c'])).toBe('c')
  })

  it('is the one before when the lost one was last', () => {
    // Fails without: the `previous` of afterLoss().
    expect(afterLoss(['a', 'b', 'c'], 'c', ['a', 'b'])).toBe('b')
  })

  it('skips a following card that went too', () => {
    // Fails without: the `now.includes` filter of `next` in afterLoss().
    expect(afterLoss(['a', 'b', 'c', 'd'], 'b', ['a', 'd'])).toBe('d')
    expect(afterLoss(['a', 'b', 'c'], 'b', ['a'])).toBe('a')
  })

  it('is the first of what is left when no neighbour is', () => {
    // Fails without: the `now[0]` fallback of afterLoss().
    expect(afterLoss(['a', 'b'], 'a', ['z'])).toBe('z')
  })

  it('is null when no card is left', () => {
    expect(afterLoss(['a'], 'a', [])).toBeNull()
  })
})
