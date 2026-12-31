import type { AgentsRead, AgentToken, ToolRead } from '../offers'

/** A flow offered as a tool that takes a topic and a language, as its page reads it. */
export const offered: ToolRead = {
  offer: { name: 'morning_stories', text: "Gathers this morning's stories on a topic and gives a short digest of them.", since: '2026-12-30T09:00:00+00:00', by: 'Ona' },
  stamp: 'a',
  calls: 14,
  shown: true,
  off: null,
  wait: 50,
  takes: {
    version: 2, trigger: 'trigger.manual', source: null, on: [], named: [],
    fields: [{ name: 'topic', type: 'string', required: true }, { name: 'language', type: 'string', one_of: ['en', 'lt'] }],
  },
}

/** The same flow, not offered. */
export const notOffered: ToolRead = { ...offered, offer: null, calls: 0 }

/** A token that may call every flow offered, or those whose tools are named. */
export const agentTokenOf = (over: Partial<AgentToken> = {}): AgentToken => ({
  id: 1, name: 'editor-assistant', last_four: 'a1b2', author: 'Ona', created_at: '2026-12-30T09:00:00+00:00', last_used_at: '2026-12-30T14:02:00+00:00', flows: null, ...over,
})

/** Two flows offered at an address, and a token of each kind. */
export const agentsOf = (over: Partial<AgentsRead> = {}): AgentsRead => ({
  address: 'https://shop.example/agents/mcp',
  off: null,
  offered: [
    { name: 'morning_stories', flow: { slug: 'morning-stories', name: 'Morning stories' }, calls: 14, shown: true },
    { name: 'send_invoice', flow: { slug: 'invoices', name: 'Invoices' }, calls: 0, shown: true },
  ],
  tokens: [agentTokenOf(), agentTokenOf({ id: 2, name: 'desk-agent', last_four: '9c3e', last_used_at: null, flows: ['morning_stories'] })],
  ...over,
})
