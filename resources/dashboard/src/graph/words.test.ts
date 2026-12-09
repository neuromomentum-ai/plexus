import { describe, expect, it } from 'vitest'
import { pageWords, pageWordsOf } from './words'

describe('pageWords', () => {
  it('says "connection" in the sentence of a node nothing leads to, alone or after the node\'s id', () => {
    expect(pageWords('no edge reaches this node from the trigger')).toBe('no connection reaches this node from the trigger')
    expect(pageWords('output: no edge reaches this node from the trigger')).toBe('output: no connection reaches this node from the trigger')
  })

  it('says "connection" in the sentence of a port two connections leave', () => {
    expect(pageWords('route.out: more than one edge leaves this port')).toBe('route.out: more than one connection leaves this port')
  })

  it('says "connection" in the sentences that name one by its ends', () => {
    expect(pageWords('edge start.out -> gone: no node gone')).toBe('connection start.out -> gone: no node gone')
    expect(pageWords('edge gone.out -> reply: no node gone')).toBe('connection gone.out -> reply: no node gone')
    expect(pageWords('edge route.maybe -> reply: node route has no port maybe')).toBe('connection route.maybe -> reply: node route has no port maybe')
  })

  it('names a connection by its ends as it is when an end is a number', () => {
    expect(pageWords('edge 0.out -> 1: no node 1')).toBe('connection 0.out -> 1: no node 1')
  })

  it('leaves the sentence that points at an item of the stored list by its number', () => {
    expect(pageWords('edge 0: from must be a string')).toBe('edge 0: from must be a string')
    expect(pageWords('edge 12: to must be a string')).toBe('edge 12: to must be a string')
  })

  it('leaves every other sentence, one that holds the word among them', () => {
    expect(pageWords('No trigger.')).toBe('No trigger.')
    expect(pageWords('reads nodes.edge.text, and the graph has no node edge')).toBe('reads nodes.edge.text, and the graph has no node edge')
    expect(pageWords('edge: unknown type "host.edge"')).toBe('edge: unknown type "host.edge"')
    expect(pageWords('')).toBe('')
  })
})

describe('pageWordsOf', () => {
  it('says each sentence of a list in the page\'s words, in its order', () => {
    expect(pageWordsOf(['No trigger.', 'a: no edge reaches this node from the trigger'])).toEqual(['No trigger.', 'a: no connection reaches this node from the trigger'])
    expect(pageWordsOf([])).toEqual([])
  })
})
