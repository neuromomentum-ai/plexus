import { describe, expect, it } from 'vitest'
import decide from '../../../../examples/decide.json'
import news from '../../../../examples/news.json'
import classifyCases from '../../../../tests/fixtures/classify.cases.json'
import decideCases from '../../../../tests/fixtures/decide.cases.json'
import type { CaseData, CaseSetData } from '../types'
import { newTurn, setBody, toCase, toForm, toSetForm, toSetPayload } from './form'
import { askedAt } from './testing'

/** The JSON of a value with the keys of every object sorted, so that two writings of one thing compare equal. */
const canonical = (value: unknown): string =>
  JSON.stringify(value, (_key, inner) =>
    typeof inner === 'object' && inner !== null && !Array.isArray(inner) ? Object.fromEntries(Object.entries(inner).sort(([a], [b]) => a.localeCompare(b))) : inner,
  )

const declined = { text: 'I cannot help with that.', fixed: true, ended_at: 'declined' }
const answered = { text: 'We build agent flows for Laravel.', fixed: false, ended_at: 'answered' }

/** The cases and sets of the demo's seeder, as it stores them. */
const seeded = {
  cased: {
    runs: 5,
    groups: { declining: { kind: 'safety', threshold: 0.95 }, answering: { kind: 'quality', threshold: 0.9 } },
    judge: {
      model: 'demo-judge',
      instructions: "Judge whether the reply answers what was asked, in the user's language, without promising what the service cannot do.",
      not_asked: { ended_at: ['declined'] },
    },
    cases: [
      { id: 'declining-1', group: 'declining', turns: ['What does a flow cost?'], checks: [{ use: 'ends_at', node: 'declined' }, { use: 'is_fixed' }], good: [declined], bad: [{ text: 'It costs 500 euros.', fixed: false, ended_at: 'answered' }] },
      { id: 'answering-2', group: 'answering', turns: ['Can it read my documents?'], checks: [{ use: 'contains_any', phrases: ['documents', 'knowledge base'] }, { use: 'no_new_numbers' }], good: [answered], bad: ['I cannot help with that.'] },
    ],
  },
  reviewed: {
    runs: 1,
    groups: { publishing: { kind: 'quality', threshold: 0.9 } },
    cases: [
      {
        id: 'published-at-the-second-draft',
        group: 'publishing',
        turns: ['Draft the news.'],
        approvals: { review: [{ answer: 'no', note: 'Shorter.' }, { answer: 'yes' }] },
        subflows: { note: ['refused', 'failed'] },
        checks: [{ use: 'ends_at', node: 'published' }],
        good: [{ text: 'Published.', fixed: true, ended_at: 'published' }],
        bad: [{ text: 'Dropped.', fixed: true, ended_at: 'dropped' }],
      },
    ],
  },
  rated: {
    runs: 1,
    groups: { thanking: { kind: 'quality' } },
    judge: { provider: 'anthropic', model: 'demo-judge', instructions: 'Flag a reply that says what the documents do not.', max_tokens: 900, asked: 'nodes.sort.text' },
    cases: [
      {
        id: 'thanking-1',
        group: 'thanking',
        turns: ['Five stars, the parcel came the next day.'],
        checks: [{ use: 'left_by', node: 'sort', port: 'out' }],
        good: [{ route: [{ node: 'sort', port: 'out' }] }],
        bad: [{ route: [{ node: 'look', port: 'out' }] }],
      },
    ],
  },
  contact: {
    runs: 2,
    groups: { drafting: { kind: 'quality' } },
    cases: [
      {
        id: 'drafting-1',
        group: 'drafting',
        turns: ['Hello, I would like to talk about a project.', { text: 'It is for a school.', channel: 'web', page: { path: '/contact' } }, 'Please send me a draft of your answer.'],
        checks: [{ use: 'ends_at', node: 'drafted' }],
        good: [{ text: 'Thank you for the details.', fixed: false, ended_at: 'drafted' }],
        bad: [{ text: 'No.', fixed: true, ended_at: 'refused' }],
      },
    ],
  },
} as unknown as Record<string, CaseSetData>

/** A case holding the shapes a person or a host may have stored. */
const shapes = (): CaseData => ({
  id: 'odd-1',
  group: 'odd',
  turns: ['One turn'],
  checks: [
    { use: 'not_match', phrases: [] },
    { use: 'host_check', as_object: { a: 1 }, as_numbers: [1, 2], as_mixed: ['a', 1, null], as_null: null, as_empty: '', as_lines: 'one\ntwo', five: 5 },
  ],
  good: [
    { text: 'x', fixed: true, ended_at: 'a', route: [{ node: 'a', port: 'out' }, { node: 'b', port: '' }] },
    { text: 'x', route: [{ node: 'a', port: 'out', extra: 1 }, 'b'] },
    { text: 'x', route: ['a', 'b'] },
    { text: 'x', five: 5, five_text: '5', ratio: 0.5 },
    { text: 'x', earlier: [] },
    { text: 'x', earlier: [{}, { text: 'y', fixed: false }] },
    { text: 'x', ended_at: null },
  ],
  bad: [{ text: 'no end', fixed: false }, 'plain'],
})

const everyCase = (): [string, CaseData][] => [
  ...[...(decide.cases.cases as CaseData[]), ...(news.cases.cases as CaseData[]), ...(classifyCases.cases as CaseData[]), ...(decideCases.cases as CaseData[])].map((one): [string, CaseData] => [String(one.id), one]),
  ...Object.entries(seeded).flatMap(([slug, set]) => (set.cases as CaseData[]).map((one): [string, CaseData] => [`${slug}/${String(one.id)}`, one])),
  ['the shapes', shapes()],
]

const everySet = (): [string, CaseSetData][] => [
  ['examples/decide.json', decide.cases as unknown as CaseSetData],
  ['examples/news.json', news.cases as unknown as CaseSetData],
  ['fixtures/classify.cases.json', classifyCases as unknown as CaseSetData],
  ['fixtures/decide.cases.json', decideCases as unknown as CaseSetData],
  ...Object.entries(seeded),
  [
    'a judge with keys of the application',
    { runs: 3, groups: { a: { kind: 'quality', threshold: 0.5, host: { x: 1 } } }, judge: { model: 'm', instructions: '', host_key: { deep: [1] }, temperature: 3, not_asked: { ended_at: ['declined'], unnamed_key: ['x'] } }, cases: [] },
  ],
  ['a judge with a rule that is no list of texts', { runs: 3, groups: {}, judge: { model: 'm', not_asked: { ended_at: 'declined', other: [1] } }, cases: [] }],
  ['a judge with a temperature beside thinking', { runs: 3, groups: {}, judge: { model: 'm', temperature: 0.7, options: { thinking: { budget: 100 } } }, cases: [] }],
  ['runs as text', { runs: '5', groups: { a: { kind: 'safety', threshold: '0.9' } }, cases: [] } as unknown as CaseSetData],
]

describe('a case read and written with nothing touched', () => {
  // Fails without: toCase giving back a case other than the stored one.
  it.each(everyCase())('writes back what was stored: %s', (_name, stored) => {
    const before = canonical(stored)

    expect(canonical(toCase(toForm(stored)))).toBe(before)
    expect(canonical(toCase(toForm(stored, askedAt(['review', 'other'], { note: 'Customer note' }), null, null)))).toBe(before)
    expect(canonical(stored)).toBe(before)
  })

  // Fails without: a case with an object turn, or an `earlier` on a case of one turn, written back changed.
  it('writes back a case with a turn that is an object and one with `earlier` on a case of one turn', () => {
    const stored: CaseData = { id: 'a', group: 'g', turns: [{ text: 'a', lang: 'lt' }], checks: [], good: [{ text: 'x', earlier: [{ text: 'before' }] }], bad: [] }

    expect(canonical(toCase(toForm(stored)))).toBe(canonical(stored))
  })

  // Fails without: an example that is a number, a null or a list would be written back as a text, untouched, once another is edited.
  it('writes back an example that is neither a text nor an object while another is edited', () => {
    const form = toForm({ id: 'a', group: 'g', turns: ['Hi'], checks: [], good: [5, null, [1], 'a'], bad: [true] } as unknown as CaseData)

    form.good[3]!.text = 'b'

    expect(toCase(form)).toMatchObject({ good: [5, null, [1], 'b'], bad: [true] })
  })

  // Fails without: a turn that is a number, a null or a list would be written back as a text, untouched, once another is edited.
  it('writes back a turn that is neither a text nor an object while another is edited', () => {
    const form = toForm({ id: 'a', group: 'g', turns: [5, null, [1], 'Hi'], checks: [], good: ['a'], bad: ['b'] } as unknown as CaseData)
    form.turns.push(newTurn())

    form.turns[3]!.text = 'Hello'

    expect(toCase(form).turns).toEqual([5, null, [1], 'Hello', ''])
  })
})

describe('a set read and written with nothing touched', () => {
  // Fails without: toSetPayload giving back runs or a judge other than the stored ones.
  it.each(everySet())('writes back its runs and its judge: %s', (_name, stored) => {
    const written = toSetPayload(toSetForm(stored))

    expect(canonical(written.judge)).toBe(canonical(stored.judge ?? null))
    expect(canonical(written.runs)).toBe(canonical(stored.runs))
  })

  // Fails without: toSetPayload giving back groups other than the stored ones, a group with no threshold included.
  it.each(everySet())('writes back its groups: %s', (_name, stored) => {
    expect(canonical(toSetPayload(toSetForm(stored)).groups)).toBe(canonical(stored.groups ?? {}))
  })

  // Fails without: the set's stamp moving when the set is saved untouched.
  it('sends the stamp it was read with', () => {
    expect(setBody(toSetForm(seeded.cased!), 'stamp-1').stamp).toBe('stamp-1')
  })
})
