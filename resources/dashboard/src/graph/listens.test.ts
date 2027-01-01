import { describe, expect, it } from 'vitest'
import { listensTo } from './listens'

describe('listensTo', () => {
  // Fails without: listensTo() reading a flow trigger's flow and endings, in the order a version stores them.
  it("names a flow trigger's flow and its endings in the one order, and no ending with no flow", () => {
    expect(listensTo('trigger.flow', { flow: 'order-follow-up', on: ['failed', 'done'] })).toEqual({ source: 'order-follow-up', events: ['done', 'failed'] })
    expect(listensTo('trigger.flow', { on: ['done'] })).toEqual({ source: null, events: [] })
  })

  // Fails without: a type that does not listen answering as one that does.
  it('says nothing of a type that listens to nothing', () => {
    expect(listensTo('trigger.webhook', { record: 'orders' })).toBeNull()
  })
})
