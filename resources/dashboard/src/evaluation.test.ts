import { describe, expect, it } from 'vitest'
import {
  activeWarning,
  changedSince,
  endedLine,
  fileWithout,
  lastEvaluated,
  missingLine,
  overruledLine,
  overruledWords,
  progressLine,
  readsOn,
  resultWords,
  settles,
  spentLine,
  STORED,
  TONE_INK,
  standsWords,
  endWords,
  stillSaid,
  verdict,
} from './evaluation'
import type { EvaluationSummary, Gate, VersionSummary } from './types'
import { gate } from './testing'

const group = (name: string, ok: boolean, rate: number) => ({
  name,
  kind: 'case',
  passed: 0,
  total: 10,
  rate,
  threshold: 0.9,
  ok,
})

const evaluation = (status: string, g: Gate | null, id = 7, overruled = 0): EvaluationSummary => ({
  id,
  status,
  flow: { slug: 'support', name: 'Support' },
  version: { id: 3, number: 2, hash: '2b3c4d5e6f' },
  runs: 1,
  results: 10,
  overruled,
  cost_usd: null,
  cost_partial: false,
  imported: false,
  started_at: null,
  finished_at: null,
  gate: g,
  limit_usd: null,
  ended_because: null,
  abandoned: false,
})

type Line = Pick<VersionSummary, 'number' | 'state' | 'evaluation' | 'evaluation_checked' | 'latest_evaluation'>

/** A version numbered 2 whose line follows `shown`; its latest evaluation is `latest`, else the one shown. */
const version = (shown: EvaluationSummary | null, checked = true, latest: EvaluationSummary | null = shown, state = 'passed'): Line => ({
  number: 2,
  state,
  evaluation: shown,
  evaluation_checked: checked,
  latest_evaluation: latest,
})

// The words of the evaluation a version's line follows, without the link: most cases below are about the words.
const evaluationWords = (shown: EvaluationSummary | null, checked = true) => {
  const { link: _link, ...rest } = verdict(version(shown, checked))

  return rest
}

describe('verdict', () => {
  it('says a version with no evaluation at all has not been evaluated, and links nowhere', () => {
    expect(verdict(version(null))).toEqual({ tone: 'none', heading: 'Version 2 has not been evaluated.', detail: '', caveat: null, warning: null, link: null })
  })

  it('says which evaluation is being played and which stands until it ends', () => {
    expect(verdict(version(evaluation('failed', gate({ failed: 1 }), 5), true, evaluation('running', null, 9)))).toEqual({
      tone: 'running',
      heading: 'Evaluation 9 is being played',
      detail: 'Until it ends, evaluation 5 stands.',
      caveat: null,
      warning: null,
      link: 9,
    })
  })

  it('says an evaluation is being played with nothing else when none counts', () => {
    expect(verdict(version(null, true, evaluation('running', null, 9)))).toEqual({
      tone: 'running',
      heading: 'Evaluation 9 is being played',
      detail: '',
      caveat: null,
      warning: null,
      link: 9,
    })
  })

  it('says an abandoned evaluation is abandoned, in an error\'s tone, and that none stands when none counts', () => {
    expect(verdict(version(null, true, { ...evaluation('running', null, 9), abandoned: true }))).toEqual({
      tone: 'error',
      heading: 'Evaluation 9 is abandoned',
      detail: 'No result has been stored for some time.',
      caveat: null,
      warning: null,
      link: 9,
    })
  })

  it('says which evaluation stands when the version\'s mark follows another than the abandoned one', () => {
    const line = verdict(version(evaluation('failed', gate({ failed: 1 }), 4), true, { ...evaluation('running', null, 9), abandoned: true }))

    expect(line.tone).toBe('error')
    expect(line.heading).toBe('Evaluation 9 is abandoned')
    expect(line.detail).toBe('No result has been stored for some time. Evaluation 4 stands.')
    expect(line.link).toBe(9)
  })

  it('keeps the caveat and the warning beside an abandoned evaluation', () => {
    const line = verdict(version(evaluation('failed', gate({ failed: 1 }), 4), false, { ...evaluation('running', null, 9), abandoned: true }, 'active'))

    expect(line.caveat).toBe('(not checked against the cases, which cannot be read here)')
    expect(line.warning).toContain('Version 2 answers now')
  })

  it('still says an evaluation that is not abandoned is being played', () => {
    expect(verdict(version(null, true, { ...evaluation('running', null, 9), abandoned: false })).heading).toBe('Evaluation 9 is being played')
  })

  it('reads the evaluation the mark follows as abandoned when it is itself running and abandoned', () => {
    const line = verdict(version({ ...evaluation('running', null, 6), abandoned: true }, true, null))

    expect(line).toMatchObject({ tone: 'error', heading: 'Evaluation 6 is abandoned', detail: 'No result has been stored for some time.', link: 6 })
  })

  it('keeps the caveat of the evaluation that stands while another is played', () => {
    expect(verdict(version(evaluation('passed', gate({ passed: true }), 5), false, evaluation('running', null, 9))).caveat).toBe(
      '(not checked against the cases, which cannot be read here)',
    )
  })

  it('words the evaluation the line follows and links to it when it is the latest or a later one ended', () => {
    expect(verdict(version(evaluation('passed', gate({ passed: true }), 5), true, evaluation('error', null, 6)))).toEqual({
      tone: 'passed',
      heading: 'Evaluation 5 of version 2 passed',
      detail: 'Every group is at or above its threshold.',
      caveat: null,
      warning: null,
      link: 5,
    })
  })

  it('says no evaluation counts when the latest does not, and links to it', () => {
    expect(verdict(version(null, true, evaluation('passed', gate({ passed: true }), 4)))).toEqual({
      tone: 'none',
      heading: 'No evaluation of version 2 counts now',
      detail:
        'Evaluation 4 is its latest and does not count: the cases, the plays asked for a case or a component have changed since, or it did not end as passed or failed.',
      caveat: null,
      warning: null,
      link: 4,
    })
  })

  it('is passed when it passed', () => {
    expect(evaluationWords(evaluation('passed', gate({ passed: true })), true)).toEqual({
      tone: 'passed',
      heading: 'Evaluation 7 of version 2 passed',
      detail: 'Every group is at or above its threshold.',
      caveat: null,
      warning: null,
    })
  })

  it('words the detail with the gate sentence, groups under their threshold in the gate order', () => {
    const g = gate({
      groups: [group('contact', false, 0.84), group('in_book', false, 0.8), group('other', true, 0.95)],
    })
    expect(evaluationWords(evaluation('failed', g), true)).toEqual({
      tone: 'failed',
      heading: 'Evaluation 7 of version 2 did not pass',
      detail: '2 of 3 groups are under their threshold: contact 84%, in_book 80%.',
      caveat: null,
      warning: null,
    })
  })

  it('says one sentence only, the first that applies', () => {
    const g = gate({ groups: [group('contact', false, 0.84)], failed: 2, errors: 1 })
    expect(evaluationWords(evaluation('failed', g), true).detail).toBe('1 play ended in an error, so this evaluation says nothing about the version.')
    expect(evaluationWords(evaluation('failed', gate({ failed: 3 })), true).detail).toBe('3 plays failed outright: one such play fails an evaluation, whatever the rates.')
  })

  it('has the detail of a passed gate', () => {
    expect(evaluationWords(evaluation('passed', gate({ passed: true })), true).detail).toBe('Every group is at or above its threshold.')
  })

  it('is the error tone, with its own heading, for an evaluation that ended in an error', () => {
    expect(evaluationWords(evaluation('error', gate({ errors: 4 })), true)).toEqual({
      tone: 'error',
      heading: 'Evaluation 7 of version 2 ended in an error',
      detail: '4 plays ended in an error, so this evaluation says nothing about the version.',
      caveat: null,
      warning: null,
    })
  })

  it('gives the heading alone when the gate is null, says nothing, or the status is unknown', () => {
    expect(evaluationWords(evaluation('failed', null), true)).toEqual({
      tone: 'failed',
      heading: 'Evaluation 7 of version 2 did not pass',
      detail: '',
      caveat: null,
      warning: null,
    })
    expect(evaluationWords(evaluation('failed', gate()), true).detail).toBe('')
    expect(evaluationWords(evaluation('whatever', null), true)).toEqual({
      tone: 'failed',
      heading: 'Evaluation 7 of version 2 did not pass',
      detail: '',
      caveat: null,
      warning: null,
    })
  })
})

describe('resultWords', () => {
  it.each([
    ['passed', 'Passed', 'passed'],
    ['failed', 'Not passed', 'failed'],
    ['error', 'Error', 'error'],
    ['running', 'Being played', 'running'],
    ['whatever', 'Not passed', 'failed'],
  ])('words the status %s as %s', (status, words, tone) => {
    expect(resultWords(status)).toEqual({ words, tone })
    expect(resultWords(status, false)).toEqual({ words, tone })
  })

  it('words an abandoned evaluation as Abandoned, in the tone of an error: it is no longer being played', () => {
    expect(resultWords('running', true)).toEqual({ words: 'Abandoned', tone: 'error' })
  })

  it('words a pass with plays overruled, and only a pass', () => {
    expect(resultWords('passed', false, 2)).toEqual({ words: 'Passed, with 2 overruled', tone: 'passed' })
    expect(resultWords('passed', false, 1)).toEqual({ words: 'Passed, with 1 overruled', tone: 'passed' })
    expect(resultWords('passed', false, 0)).toEqual({ words: 'Passed', tone: 'passed' })
    expect(resultWords('failed', false, 2)).toEqual({ words: 'Not passed', tone: 'failed' })
  })

  it('reads abandoned only of one still marked running', () => {
    expect(resultWords('error', true)).toEqual({ words: 'Error', tone: 'error' })
    expect(resultWords('passed', true)).toEqual({ words: 'Passed', tone: 'passed' })
  })
})

describe('verdict caveat', () => {
  const sentence = '(not checked against the cases, which cannot be read here)'

  it('is null when the evaluation was checked against the cases', () => {
    expect(evaluationWords(evaluation('passed', gate({ passed: true })), true).caveat).toBeNull()
  })

  it.each(['passed', 'failed', 'running'])('is the sentence for an unchecked %s evaluation', (status) => {
    expect(evaluationWords(evaluation(status, null), false).caveat).toBe(sentence)
  })

  it('is null when there is no evaluation, checked or not', () => {
    expect(evaluationWords(null, false).caveat).toBeNull()
    expect(evaluationWords(null, true).caveat).toBeNull()
  })
})

describe('a verdict of plays overruled', () => {
  const passed = (overruled: number) => evaluation('passed', gate({ passed: true }), 5, overruled)

  it('says nothing of overrules when there are none', () => {
    expect(verdict(version(passed(0))).heading).toBe('Evaluation 5 of version 2 passed')
  })

  it('says a pass with one play overruled, in the tone of a pass', () => {
    expect(verdict(version(passed(1)))).toEqual({
      tone: 'passed',
      heading: 'Evaluation 5 of version 2 passed, with 1 play overruled',
      detail: 'Every group is at or above its threshold.',
      caveat: null,
      warning: null,
      link: 5,
    })
  })

  it('says a pass with two plays overruled', () => {
    expect(verdict(version(passed(2))).heading).toBe('Evaluation 5 of version 2 passed, with 2 plays overruled')
  })

  it('keeps "did not pass" for a failed evaluation with overrules, and says them after the gate', () => {
    const line = verdict(version(evaluation('failed', gate({ failed: 1 }), 5, 2)))

    expect(line.tone).toBe('failed')
    expect(line.heading).toBe('Evaluation 5 of version 2 did not pass')
    expect(line.detail).toBe('1 play failed outright: one such play fails an evaluation, whatever the rates. 2 plays overruled.')
    expect(verdict(version(evaluation('failed', gate(), 5, 1))).detail).toBe('1 play overruled.')
  })

  it('says them in the flow band\'s sentence of the last version with an evaluation', () => {
    const last = passed(2)

    expect(lastEvaluated({ latest_version: version(null), last_evaluated: { version: { id: 3, number: 2 }, evaluation: last } })?.sentence).toBe(
      'The last version with an evaluation is version 2: evaluation 5 of version 2 passed, with 2 plays overruled.',
    )
  })
})

describe('overruledWords', () => {
  it('counts the plays overruled', () => {
    expect(overruledWords(1)).toBe('1 play overruled')
    expect(overruledWords(2)).toBe('2 plays overruled')
    expect(overruledWords(1200)).toBe('1,200 plays overruled')
  })
})

describe('standsWords', () => {
  it('says a pass would have held without its overrules, of one and of many', () => {
    expect(standsWords(1, true)).toBe('It would have passed without it.')
    expect(standsWords(2, true)).toBe('It would have passed without them.')
  })

  it('says a pass would not have held without them', () => {
    expect(standsWords(1, false)).toBe('Without it, it would not have passed.')
    expect(standsWords(3, false)).toBe('Without them it would not have passed.')
  })

  it('says it cannot be told when the pass cannot be weighed again', () => {
    expect(standsWords(1, null)).toBe("Whether it would have passed without it cannot be told: the flow's cases have changed since.")
    expect(standsWords(2, null)).toBe("Whether it would have passed without them cannot be told: the flow's cases have changed since.")
  })

  it('says nothing of no overrule', () => {
    expect(standsWords(0, true)).toBeNull()
    expect(standsWords(0, null)).toBeNull()
  })
})

describe('overruledLine', () => {
  it('says of a pass with overrules how many, and whether it would have held without them, in one line', () => {
    expect(overruledLine({ status: 'passed', overruled: 2, stands_without_overrules: true })).toBe('2 plays overruled. It would have passed without them.')
    expect(overruledLine({ status: 'passed', overruled: 1, stands_without_overrules: false })).toBe('1 play overruled. Without it, it would not have passed.')
    expect(overruledLine({ status: 'passed', overruled: 2, stands_without_overrules: null })).toBe(
      "2 plays overruled. Whether it would have passed without them cannot be told: the flow's cases have changed since.",
    )
  })

  it('says only how many of an evaluation that did not pass, which is no pass to weigh', () => {
    expect(overruledLine({ status: 'failed', overruled: 2, stands_without_overrules: null })).toBe('2 plays overruled.')
    expect(overruledLine({ status: 'error', overruled: 1, stands_without_overrules: null })).toBe('1 play overruled.')
  })

  it('is null with no overrule', () => {
    expect(overruledLine({ status: 'passed', overruled: 0, stands_without_overrules: null })).toBeNull()
  })
})

describe('a verdict\'s warning of an active version that did not pass', () => {
  const sentence = 'Version 2 answers now, though its latest evaluation did not pass: once retired it needs a new pass.'
  const failed = evaluation('failed', gate({ failed: 1 }), 5)
  const passed = evaluation('passed', gate({ passed: true }), 5)

  it('is said of the active version whose evaluation failed', () => {
    expect(verdict(version(failed, true, failed, 'active')).warning).toBe(sentence)
  })

  it('is said while a later evaluation is played: the failed one stands until it ends', () => {
    expect(verdict(version(failed, true, evaluation('running', null, 9), 'active')).warning).toBe(sentence)
  })

  it('is not said of an active version that passed, nor of a draft or a retired one that failed', () => {
    expect(verdict(version(passed, true, passed, 'active')).warning).toBeNull()
    expect(verdict(version(failed, true, failed, 'draft')).warning).toBeNull()
    expect(verdict(version(failed, true, failed, 'retired')).warning).toBeNull()
  })

  it('is not said when no evaluation counts, or of one that ended in an error', () => {
    expect(verdict(version(null, true, failed, 'active')).warning).toBeNull()
    expect(verdict(version(null, true, null, 'active')).warning).toBeNull()
    expect(verdict(version(evaluation('error', gate({ errors: 1 }), 5), true, null, 'active')).warning).toBeNull()
  })
})

describe('activeWarning', () => {
  const SAID = 'Version 4 answers now, though its latest evaluation did not pass: once retired it needs a new pass.'
  const active = (status: string | null) => ({ id: 40, number: 4, evaluation: status === null ? null : { id: 9, status } })
  const latest = { id: 70 }

  it('says the active version answers though its evaluation failed, with that evaluation to read, when it is not the latest', () => {
    expect(activeWarning({ active_version: active('failed'), latest_version: latest })).toEqual({ sentence: SAID, link: 9 })
  })

  it('says nothing when the active version is the latest: the band says it', () => {
    expect(activeWarning({ active_version: active('failed'), latest_version: { id: 40 } })).toBeNull()
  })

  it('says nothing of a pass, another status, no evaluation, or no active version', () => {
    expect(activeWarning({ active_version: active('passed'), latest_version: latest })).toBeNull()
    expect(activeWarning({ active_version: active('error'), latest_version: latest })).toBeNull()
    expect(activeWarning({ active_version: active(null), latest_version: latest })).toBeNull()
    expect(activeWarning({ active_version: null, latest_version: latest })).toBeNull()
  })
})

describe('lastEvaluated', () => {
  type Card = Parameters<typeof lastEvaluated>[0]

  const newest = (shown: EvaluationSummary | null, latest: EvaluationSummary | null = shown) => ({ ...version(shown, true, latest), number: 3 })
  const last = (one: EvaluationSummary) => ({ version: { id: one.version.id, number: one.version.number }, evaluation: one })
  const card = (latestVersion: Card['latest_version'], given: Card['last_evaluated']): Card => ({ latest_version: latestVersion, last_evaluated: given })

  it('names the last version with an evaluation and that evaluation, in lower case after the colon, when the newest has none', () => {
    expect(lastEvaluated(card(newest(null), last(evaluation('passed', gate({ passed: true }), 4))))).toEqual({
      sentence: 'The last version with an evaluation is version 2: evaluation 4 of version 2 passed.',
      link: 4,
    })
    expect(lastEvaluated(card(newest(null), last(evaluation('failed', gate(), 5))))?.sentence).toBe(
      'The last version with an evaluation is version 2: evaluation 5 of version 2 did not pass.',
    )
    expect(lastEvaluated(card(newest(null), last(evaluation('error', null, 6))))?.sentence).toBe(
      'The last version with an evaluation is version 2: evaluation 6 of version 2 ended in an error.',
    )
    expect(lastEvaluated(card(newest(null), last(evaluation('running', null, 9))))?.sentence).toBe(
      'The last version with an evaluation is version 2: evaluation 9 is being played.',
    )
  })

  it('says nothing when the newest version has an evaluation of its own, of any status', () => {
    const given = last(evaluation('passed', gate({ passed: true }), 4))

    expect(lastEvaluated(card(newest(evaluation('failed', gate(), 8)), given))).toBeNull()
    expect(lastEvaluated(card(newest(null, evaluation('error', null, 8)), given))).toBeNull()
  })

  it('says nothing when the API gives none, or the flow has no version', () => {
    expect(lastEvaluated(card(newest(null), null))).toBeNull()
    expect(lastEvaluated(card(null, last(evaluation('passed', gate({ passed: true }), 4))))).toBeNull()
  })
})

describe('the lines of a version\'s card', () => {
  const card = (shown: EvaluationSummary | null, checked = true, changed: boolean | null = false) => ({
    ...version(shown, checked),
    components_changed: true,
    other_components_changed: changed,
  })

  // Fails without: the components other than the called flows' versions read; a version behind in a call alone would be said to have changed.
  it('says a component changed since the evaluation only when one did and the verdict rests on an evaluation', () => {
    const line = 'An evaluation played before that change does not describe what would run now.'

    expect(changedSince(card(evaluation('passed', gate({ passed: true })), true, true))).toBe(line)
    expect(changedSince(card(evaluation('failed', gate()), false, true))).toBe(line)
    expect(changedSince(card(evaluation('passed', gate({ passed: true })), true, false))).toBeNull()
    expect(changedSince(card(evaluation('passed', gate({ passed: true })), true, null))).toBeNull()
    expect(changedSince(card(null, true, true))).toBeNull()
  })

  it('says the file carries no evaluation unless the one that stands passed and was checked against the cases', () => {
    const line = 'The file carries no evaluation: only one that passed and still counts goes with it.'

    expect(fileWithout(card(evaluation('passed', gate({ passed: true }))))).toBeNull()
    expect(fileWithout(card(evaluation('passed', gate({ passed: true })), false))).toBe(line)
    expect(fileWithout(card(evaluation('failed', gate())))).toBe(line)
    expect(fileWithout(card(evaluation('error', null)))).toBe(line)
    expect(fileWithout(card(null))).toBe(line)
  })
})

describe('progressLine', () => {
  it('says the plays stored of those due', () => {
    expect(progressLine({ results: 212, due: 375 })).toBe('Being played: 212 of 375 plays.')
    expect(progressLine({ results: 0, due: 1 })).toBe('Being played: 0 of 1 play.')
    expect(progressLine({ results: 1200, due: 3000 })).toBe('Being played: 1,200 of 3,000 plays.')
  })

  it('says the plays so far when what is due is not known', () => {
    expect(progressLine({ results: 212, due: null })).toBe('Being played: 212 plays so far.')
    expect(progressLine({ results: 1, due: null })).toBe('Being played: 1 play so far.')
  })
})

describe('spentLine', () => {
  const spent = (cost_usd: string | null, limit_usd: string | null, cost_partial = false) => spentLine({ cost_usd, limit_usd, cost_partial })

  it('says what was spent of the limit, and alone without one', () => {
    expect(spent('1.100000', '2.93')).toBe('Spent 1.10 of 2.93 USD.')
    expect(spent('1.100000', null)).toBe('Spent 1.10 USD.')
  })

  it('says at least, when some calls have no price', () => {
    expect(spent('1.100000', '2.93', true)).toBe('Spent at least 1.10 of 2.93 USD: some calls have no price.')
    expect(spent('1.100000', null, true)).toBe('Spent at least 1.10 USD: some calls have no price.')
  })

  it('rounds to the nearest cent as the server does, from the string', () => {
    expect(spent('1.104999', null)).toBe('Spent 1.10 USD.')
    expect(spent('1.105000', null)).toBe('Spent 1.11 USD.')
    // A float would make 1.005 a hair less than itself and round it down.
    expect(spent('1.005', null)).toBe('Spent 1.01 USD.')
    expect(spent('0.999999', null)).toBe('Spent 1.00 USD.')
    expect(spent('12', null)).toBe('Spent 12.00 USD.')
    // Fails without: the seventh digit rounded, as the server rounds a stored cost.
    expect(spent('0.0049999', null)).toBe('Spent 0.01 USD.')
  })

  it('still reads plain decimals as before', () => {
    expect(spent('12', null)).toBe('Spent 12.00 USD.')
    expect(spent('1.1', null)).toBe('Spent 1.10 USD.')
    expect(spent('1.105000', null)).toBe('Spent 1.11 USD.')
    expect(spent('0.005000', null)).toBe('Spent 0.01 USD.')
    expect(spent('0.004999', null)).toBe('Spent 0.00 USD.')
  })

  it('says just under the limit when the cost is under it and rounds up to it, so it never reads as reached while it is not', () => {
    expect(spent('0.099600', '0.10')).toBe('Spent just under 0.10 of 0.10 USD.')
    expect(spent('0.099600', '0.10', true)).toBe('Spent just under 0.10 of 0.10 USD, and more: some calls have no price.')
  })

  it('says the rounded cost otherwise: at the limit, past it, below it, and with no limit', () => {
    expect(spent('0.100000', '0.10')).toBe('Spent 0.10 of 0.10 USD.')
    expect(spent('0.112168', '0.10')).toBe('Spent 0.11 of 0.10 USD.')
    expect(spent('0.094999', '0.10')).toBe('Spent 0.09 of 0.10 USD.')
    expect(spent('0.099600', null)).toBe('Spent 0.10 USD.')
    expect(spent('0.099600', null, true)).toBe('Spent at least 0.10 USD: some calls have no price.')
    expect(spent('0.100000', '0.10', true)).toBe('Spent at least 0.10 of 0.10 USD: some calls have no price.')
  })

  it.each([[null], [''], ['abc'], ['-1.5'], ['1e3'], ['Infinity'], ['NaN'], [' 1.10'], ['1.']])('says nothing of a cost it cannot read: %j', (cost) => {
    expect(spent(cost, '2.50')).toBeNull()
    expect(spent(cost, null, true)).toBeNull()
  })
})

describe('endedLine', () => {
  const ended = (status: string, ended_because: string | null, abandoned = false) => endedLine({ status, ended_because, abandoned })

  it('says why the evaluation ended when it was told', () => {
    expect(ended('error', 'It was stopped by ada@example.com.')).toBe('It was stopped by ada@example.com.')
  })

  it('says an abandoned evaluation is abandoned', () => {
    expect(ended('running', null, true)).toBe('It is abandoned: no result has been stored for some time.')
  })

  it('says nothing otherwise', () => {
    expect(ended('running', null)).toBeNull()
    expect(ended('error', null)).toBeNull()
    expect(ended('passed', null)).toBeNull()
    expect(ended('error', null, true)).toBeNull()
  })
})

describe('missingLine', () => {
  it('says how many plays are missing', () => {
    expect(missingLine({ missing: 163 })).toBe('163 plays are missing.')
    expect(missingLine({ missing: 1 })).toBe('1 play is missing.')
    expect(missingLine({ missing: 1500 })).toBe('1,500 plays are missing.')
  })

  it('says nothing for none, or when it is not known', () => {
    expect(missingLine({ missing: 0 })).toBeNull()
    expect(missingLine({ missing: null })).toBeNull()
  })
})

describe('settles', () => {
  it('is an error that lacks no play, or an abandoned evaluation that lacks none', () => {
    expect(settles({ status: 'error', abandoned: false, missing: 0 })).toBe(true)
    expect(settles({ status: 'running', abandoned: true, missing: 0 })).toBe(true)
    expect(STORED).toBe('Every play is stored: nothing is played and nothing is spent.')
  })

  it('is not one that lacks plays, or whose lack is not known, or that is not an error or abandoned', () => {
    expect(settles({ status: 'error', abandoned: false, missing: 2 })).toBe(false)
    expect(settles({ status: 'error', abandoned: false, missing: null })).toBe(false)
    expect(settles({ status: 'running', abandoned: true, missing: 2 })).toBe(false)
    expect(settles({ status: 'running', abandoned: false, missing: 0 })).toBe(false)
    expect(settles({ status: 'passed', abandoned: false, missing: 0 })).toBe(false)
    expect(settles({ status: 'failed', abandoned: false, missing: 0 })).toBe(false)
  })
})

describe('stillSaid', () => {
  const now = (status: string, abandoned = false) => ({ status, abandoned })

  it('keeps that it is being played again while it is being played', () => {
    expect(stillSaid('replayed', now('running'))).toBe(true)
  })

  it('drops that it is being played again once it is abandoned or no longer played', () => {
    expect(stillSaid('replayed', now('running', true))).toBe(false)
    expect(stillSaid('replayed', now('error'))).toBe(false)
    expect(stillSaid('replayed', now('passed'))).toBe(false)
  })

  it('keeps a stop\'s reason while it is not played, and drops it once it is played again', () => {
    expect(stillSaid('stopped', now('error'))).toBe(true)
    expect(stillSaid('stopped', now('running'))).toBe(false)
    expect(stillSaid('stopped', now('running', true))).toBe(false)
  })

  it('keeps an end\'s sentence while the evaluation is not played, and drops it once it is played again', () => {
    expect(stillSaid('ended', now('passed'))).toBe(true)
    expect(stillSaid('ended', now('error'))).toBe(true)
    expect(stillSaid('ended', now('running'))).toBe(false)
    expect(stillSaid('ended', now('running', true))).toBe(false)
  })

  it('keeps that it is abandoned while it is running and abandoned, and drops it once it stores a result again or ends', () => {
    expect(stillSaid('abandoned', now('running', true))).toBe(true)
    expect(stillSaid('abandoned', now('running'))).toBe(false)
    expect(stillSaid('abandoned', now('error'))).toBe(false)
    expect(stillSaid('abandoned', now('passed'))).toBe(false)
  })
})

describe('endWords', () => {
  const read = (status: string, abandoned = false, id = 13) => ({ id, status, abandoned })

  it.each([
    ['passed', 'Evaluation 13 ended: it passed.'],
    ['error', 'Evaluation 13 ended in an error.'],
    ['failed', 'Evaluation 13 ended: it did not pass.'],
    ['something-new', 'Evaluation 13 ended: it did not pass.'],
  ])('says what a running evaluation came to when it is read as %s', (status, words) => {
    expect(endWords(read('running'), read(status))).toEqual({ words, of: 'ended' })
  })

  it('says that it ended when an abandoned evaluation ends', () => {
    expect(endWords(read('running', true), read('error'))).toEqual({ words: 'Evaluation 13 ended in an error.', of: 'ended' })
  })

  it('says that it is abandoned when a running evaluation is now read as abandoned', () => {
    expect(endWords(read('running'), read('running', true))).toEqual({
      words: 'Evaluation 13 is abandoned: no result has been stored for some time.',
      of: 'abandoned',
    })
  })

  it('says nothing of a running evaluation that is still running, or was already abandoned', () => {
    expect(endWords(read('running'), read('running'))).toBeNull()
    expect(endWords(read('running', true), read('running', true))).toBeNull()
    expect(endWords(read('running', true), read('running'))).toBeNull()
  })

  it('says nothing of another evaluation, of a side that is not given, or of one that had ended before', () => {
    expect(endWords(read('running', false, 12), read('passed'))).toBeNull()
    expect(endWords(null, read('passed'))).toBeNull()
    expect(endWords(read('running'), null)).toBeNull()
    expect(endWords(null, null)).toBeNull()
    expect(endWords(read('error'), read('running'))).toBeNull()
    expect(endWords(read('error'), read('passed'))).toBeNull()
    expect(endWords(read('passed'), read('error'))).toBeNull()
  })
})

describe('readsOn', () => {
  const at = (results: number, cost_usd: string | null) => ({ results, cost_usd })

  it('makes at least three reads after the one that saw the end, agreed or not: a play in flight may take that long', () => {
    expect(readsOn(at(13, '0.130000'), null, 0)).toBe(true)
    expect(readsOn(at(13, '0.130000'), at(13, '0.130000'), 1)).toBe(true)
    expect(readsOn(at(13, '0.130000'), at(13, '0.130000'), 2)).toBe(true)
  })

  it('then reads on while the last two reads differ in the results or the cost', () => {
    expect(readsOn(at(14, '0.140000'), at(13, '0.130000'), 3)).toBe(true)
    expect(readsOn(at(13, '0.140000'), at(13, '0.130000'), 3)).toBe(true)
    expect(readsOn(at(14, '0.130000'), at(13, '0.130000'), 4)).toBe(true)
    expect(readsOn(at(13, null), at(13, '0.130000'), 3)).toBe(true)
  })

  it('stops once, three reads made, the last two agree on both', () => {
    expect(readsOn(at(14, '0.140000'), at(14, '0.140000'), 3)).toBe(false)
    expect(readsOn(at(14, null), at(14, null), 4)).toBe(false)
  })

  it('stops after five more reads, agreed or not', () => {
    expect(readsOn(at(15, '0.150000'), at(14, '0.140000'), 4)).toBe(true)
    expect(readsOn(at(15, '0.150000'), at(14, '0.140000'), 5)).toBe(false)
    expect(readsOn(at(15, '0.150000'), null, 5)).toBe(false)
  })
})

describe('TONE_INK', () => {
  it('inks each tone of a verdict, in one place', () => {
    expect(TONE_INK).toEqual({ failed: 'text-fail-ink', passed: 'text-pass-ink', running: 'text-warn-ink', error: 'text-ink', none: 'text-muted' })
  })
})
