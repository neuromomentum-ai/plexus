import type { Graph } from '../graph/edit'
import { givingNode, link } from '../graph/testing'
import type { Given } from '../types'

export const URGENT = { port: 'urgent', path: 'nodes.sort.structured.urgent', equals: true }

export const REFUND = { port: 'refund', path: 'nodes.sort.structured.kind', in: ['refund', 'return'] }

export const AGENT: Given[] = [
  { path: 'text', type: 'string' },
  { path: 'structured', type: 'group' },
  { path: 'structured.tags', type: 'string', list: true },
]

const STORY: Given[] = ['title', 'url', 'body'].map((path) => ({ path, type: 'string' }))

/** `pick_news`, then the loop `each_item` over its stories with the steps `summarize` and `translate`, then `reshape`. */
export const NEWS: Graph = {
  nodes: [
    givingNode('start', 'trigger.manual', [{ path: 'topic', type: 'string' }], true),
    givingNode('pick_news', 'agent', [
      { path: 'text', type: 'string' },
      { path: 'structured', type: 'group' },
      { path: 'structured.stories', type: 'group', list: true, fields: STORY },
      { path: 'structured.tags', type: 'string', list: true },
      { path: 'tool_calls', type: 'any' },
      { path: 'turns', type: 'integer' },
    ]),
    {
      ...givingNode('each_item', 'foreach', [
        { path: 'item', type: 'group', inside: true },
        ...STORY.map((row): Given => ({ ...row, path: `item.${row.path}`, inside: true })),
        { path: 'number', type: 'integer', inside: true },
        { path: 'results', type: 'string', list: true },
        { path: 'skipped', type: 'integer' },
      ]),
      ports: ['each', 'done'],
    },
    { ...givingNode('summarize', 'agent', [{ path: 'text', type: 'string' }]), loop: 'each_item' },
    { ...givingNode('translate', 'agent', [{ path: 'text', type: 'string' }]), loop: 'each_item' },
    givingNode('reshape', 'transform', [{ path: 'headline', type: 'string' }]),
    givingNode('publish', 'tool', []),
  ],
  edges: [
    link('start', 'pick_news'),
    link('pick_news', 'each_item'),
    link('each_item', 'summarize', 'each'),
    link('summarize', 'translate'),
    link('translate', 'each_item'),
    link('each_item', 'reshape', 'done'),
    link('reshape', 'publish'),
  ],
}

/** The same with a Condition before `translate` that leads some items round it, back to the loop. */
export const NEWS_PASSED_ROUND: Graph = {
  nodes: [...NEWS.nodes, { ...givingNode('is_foreign', 'condition', []), ports: ['yes', 'else'], loop: 'each_item' }],
  edges: [
    ...NEWS.edges.filter((edge) => edge.from !== 'summarize'),
    link('summarize', 'is_foreign'),
    link('is_foreign', 'translate', 'yes'),
    link('is_foreign', 'each_item', 'else'),
  ],
}
