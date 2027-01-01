import { describe, expect, it } from 'vitest'
import { abandonedWords, askedBy, atWorkWords, expiredWords, nowWords, playingWords, POLL_MS, pollMs, readsAgain, refusedAskedWords, runOfWords, RUNNING_POLL_MS, waitingWords } from './runs'
import type { RunDetail, RunStep, RunWait } from './types'

describe('a run that waits', () => {
  // Fails without: a waiting run is not unended, so its page never reads itself again.
  it('is read again at the pace of a queued run', () => {
    expect(readsAgain({ status: 'waiting', expired: false })).toBe(true)
    expect(pollMs({ status: 'waiting' })).toBe(POLL_MS)
    expect(POLL_MS).toBe(10_000)
  })
})

describe('readsAgain', () => {
  it('is true of a run that waits and of one that runs, and of no other', () => {
    expect(readsAgain({ status: 'queued', expired: false })).toBe(true)
    expect(readsAgain({ status: 'running', expired: false })).toBe(true)
    expect(readsAgain({ status: 'queued', expired: true })).toBe(false)
    expect(readsAgain({ status: 'done', expired: false })).toBe(false)
    expect(readsAgain({ status: 'failed', expired: false })).toBe(false)
    expect(readsAgain({ status: 'refused', expired: false })).toBe(false)
  })

  it('reads every 10 seconds', () => {
    expect(POLL_MS).toBe(10_000)
  })
})

describe('askedBy', () => {
  // Fails without: a draft's run said to be asked for from the editor.
  it('says who asked for a draft from the editor', () => {
    expect(askedBy('draft', 'editor:Ona')).toBe('from the editor by Ona')
    expect(askedBy('draft', 'editor')).toBe('from the editor')
    expect(askedBy('manual', 'dashboard:Ona')).toBe('from the dashboard by Ona')
    expect(askedBy('draft', null)).toBe('')
  })
  it('names the schedule of a run a schedule asked for', () => {
    expect(askedBy('schedule', 'schedule:monday-morning')).toBe('by the schedule monday-morning')
    expect(askedBy('schedule', null)).toBe('')
  })

  it('names the token of a run a webhook asked for', () => {
    expect(askedBy('webhook', 'hook:crm')).toBe('by a call with the token crm')
    expect(askedBy('webhook', null)).toBe('')
  })

  // Fails without: the record and event branches of askedBy().
  it('names the record or the event a run was asked for by, and says nothing of a caller of another shape', () => {
    expect(askedBy('record', 'record:orders')).toBe('by an event of the record orders')
    expect(askedBy('event', 'event:order-paid')).toBe('by the event order-paid')
    expect(askedBy('record', 'event:orders')).toBe('')
    expect(askedBy('event', null)).toBe('')
  })

  // Fails without: the prefix `mailbox:` and the words of a mail in askedBy().
  it("says which mailbox a mail's run came from", () => {
    expect(askedBy('mail', 'mailbox:support')).toBe('by a mail for the mailbox support')
  })

  // Fails without: the prefix `agent:` and the words of an outside agent in askedBy().
  it('names the token of an outside agent, and says nothing of a caller of another shape', () => {
    expect(askedBy('mcp', 'agent:desk-agent')).toBe('by an outside agent with the token desk-agent')
    expect(askedBy('mcp', 'hook:desk-agent')).toBe('')
    expect(askedBy('mcp', null)).toBe('')
  })

  // Fails without: the flow kind in both maps of askedBy().
  it('says which flow ended of a run a flow started, and nothing of a caller of another shape', () => {
    expect(askedBy('flow', 'flow:order-follow-up')).toBe('by the end of a run of the flow order-follow-up')
    expect(askedBy('flow', 'event:order-follow-up')).toBe('')
    expect(askedBy('flow', null)).toBe('')
  })

  // Fails without: the kind subflow in both maps of askedBy(), apart from the flow kind, whose caller has the same shape.
  it('says which flow called a run', () => {
    expect(askedBy('subflow', 'flow:order-checker')).toBe('by a call from the flow order-checker')
    expect(askedBy('subflow', null)).toBe('')
  })

  it('says a manual run was asked for by code or the console, whatever its caller', () => {
    expect(askedBy('manual', null)).toBe("by the application's code or the console")
    expect(askedBy('manual', '10.0.0.1')).toBe("by the application's code or the console")
  })

  it('says a run of the dashboard was asked for there, and by whom when it is named', () => {
    expect(askedBy('manual', 'dashboard:ada@example.com')).toBe('from the dashboard by ada@example.com')
    expect(askedBy('manual', 'dashboard')).toBe('from the dashboard')
    expect(askedBy('manual', 'dashboard:')).toBe('from the dashboard')
    expect(askedBy('manual', null)).toBe("by the application's code or the console")
    expect(askedBy('manual', 'console')).toBe("by the application's code or the console")
  })

  it('says nothing of a caller of another shape, or of a kind it does not know', () => {
    expect(askedBy('schedule', 'hook:x')).toBe('')
    expect(askedBy('schedule', 'schedule:')).toBe('')
    expect(askedBy('webhook', 'schedule:x')).toBe('')
    expect(askedBy('chat', 'schedule:x')).toBe('')
    expect(askedBy('evaluation', null)).toBe('')
  })
})

const scheduled = { queued_at: '2026-12-07T08:00:00+00:00', expires_at: '2026-12-07T08:15:00+00:00', triggered_by: 'schedule', caller: 'schedule:monday-morning' }

describe('waitingWords', () => {
  it('says since when a run waits, until when, and that the page reads itself again', () => {
    expect(waitingWords(scheduled)).toBe(
      'Asked for on 7 Dec 2026, 08:00 UTC by the schedule monday-morning. If no worker takes it by 7 Dec 2026, 08:15 UTC, it is not played. This page reads itself again every 10 seconds.',
    )
  })

  // Fails without: a run that was sent on and waits again is said not to be played, though its earlier steps were.
  it('says of a run that was sent on that it does not go on', () => {
    const halts = [{ failure: 'provider', halted_at: '2026-12-07T07:00:00+00:00', went_on_at: '2026-12-07T08:00:00+00:00', after_step: 3 }]

    expect(waitingWords({ ...scheduled, halts })).toContain('If no worker takes it by 7 Dec 2026, 08:15 UTC, it does not go on.')
    expect(waitingWords({ ...scheduled, halts: [] })).toContain('it is not played.')
  })

  it('leaves out who asked when it cannot be said', () => {
    expect(waitingWords({ ...scheduled, caller: null })).toBe(
      'Asked for on 7 Dec 2026, 08:00 UTC. If no worker takes it by 7 Dec 2026, 08:15 UTC, it is not played. This page reads itself again every 10 seconds.',
    )
  })
})

describe('expiredWords', () => {
  it('says when the run was asked for and that no model was called', () => {
    expect(expiredWords({ ...scheduled, queued_at: '2026-11-30T08:00:00+00:00', called_model: false })).toBe(
      'Asked for on 30 Nov 2026, 08:00 UTC by the schedule monday-morning. No worker took it in time, so no model was called.',
    )
    expect(expiredWords({ ...scheduled, queued_at: '2026-11-30T08:00:00+00:00', caller: null, called_model: false })).toBe(
      'Asked for on 30 Nov 2026, 08:00 UTC. No worker took it in time, so no model was called.',
    )
  })

  // Fails without: a run that called a model, went on and then waited past its minutes is told that none was called.
  it('does not say that no model was called of a run that had called one', () => {
    expect(expiredWords({ ...scheduled, queued_at: '2026-11-30T08:00:00+00:00', called_model: true })).toBe(
      'Asked for on 30 Nov 2026, 08:00 UTC by the schedule monday-morning. No worker took it in time.',
    )
  })
})

describe('refusedAskedWords', () => {
  it('says when the refused run was asked for and that nothing was paid', () => {
    expect(refusedAskedWords({ queued_at: '2026-12-01T07:00:00+00:00', triggered_by: 'schedule', caller: 'schedule:month-end' })).toBe(
      'Asked for on 1 Dec 2026, 07:00 UTC by the schedule month-end. No model was called and nothing was paid.',
    )
    expect(refusedAskedWords({ queued_at: '2026-12-01T07:00:00+00:00', triggered_by: 'schedule', caller: null })).toBe(
      'Asked for on 1 Dec 2026, 07:00 UTC. No model was called and nothing was paid.',
    )
  })

  it('says nothing of a run that was not given a time', () => {
    expect(refusedAskedWords({ queued_at: null, triggered_by: 'schedule', caller: 'schedule:month-end' })).toBe('')
  })
})

describe('pollMs', () => {
  it('reads a run being played every 2 seconds, and one that waits every 10', () => {
    expect(RUNNING_POLL_MS).toBe(2_000)
    expect(pollMs({ status: 'running' })).toBe(2_000)
    expect(pollMs({ status: 'queued' })).toBe(10_000)
  })

  it('reads an abandoned run as one that waits: no worker plays it', () => {
    expect(pollMs({ status: 'running', abandoned: true })).toBe(10_000)
    expect(pollMs({ status: 'running', abandoned: false })).toBe(2_000)
  })
})

describe('the first minute', () => {
  const WAITED = { id: 1, node_id: 'review', kind: 'person', answer: null } as unknown as RunWait
  const queued = { queued_at: '2026-12-07T08:00:00+00:00', expires_at: null, triggered_by: 'manual', caller: null }

  // Fails without: the first minute's interval of one second for a run that is queued or played.
  it('reads every second in the first minute, then as built', () => {
    expect(pollMs({ status: 'running' }, true)).toBe(1_000)
    expect(pollMs({ status: 'queued' }, true)).toBe(1_000)
    expect(pollMs({ status: 'running' }, false)).toBe(2_000)
    expect(pollMs({ status: 'queued' }, false)).toBe(10_000)
    expect(pollMs({ status: 'queued', expired: true }, true)).toBe(10_000)
    expect(pollMs({ status: 'waiting' }, true)).toBe(10_000)
    expect([null, 'yes'].map((answer) => pollMs({ status: 'waiting', waits: [{ ...WAITED, answer }] }, true))).toEqual([10_000, 1_000])
    expect(pollMs({ status: 'waiting', waits: [{ ...WAITED, answer: 'yes' }] })).toBe(10_000)
    expect(pollMs({ status: 'running', abandoned: true }, true)).toBe(10_000)
    expect(pollMs({ status: 'done' }, true, 'running')).toBe(1_000)
    expect(pollMs({ status: 'done' }, false, 'running')).toBe(10_000)
  })

  // Fails without: the two sentences saying "every second" where the interval is one.
  it('says the interval it reads at', () => {
    expect(playingWords(true)).toBe('This page reads itself again every second while it runs.')
    expect(playingWords()).toBe('This page reads itself again every 2 seconds while it runs.')
    expect(waitingWords(queued, true).endsWith('This page reads itself again every second.')).toBe(true)
    expect(waitingWords(queued).endsWith('This page reads itself again every 10 seconds.')).toBe(true)
  })
})

describe('playingWords', () => {
  it('says how often the page of a run being played reads it again', () => {
    expect(playingWords()).toBe('This page reads itself again every 2 seconds while it runs.')
  })
})

describe('atWorkWords', () => {
  it('names the step at work, its node and how long it has run', () => {
    expect(atWorkWords({ sequence: 4, node_id: 'facts' }, 12_400)).toBe('Now running: step 4, facts, for 12 s.')
  })

  it('leaves out the time when the application does not say it', () => {
    expect(atWorkWords({ sequence: 4, node_id: 'facts' }, null)).toBe('Now running: step 4, facts.')
  })
})

describe('abandonedWords', () => {
  it('says why the page no longer counts the time of a run that still reads as running', () => {
    expect(abandonedWords()).toBe('It started longer ago than a run is let run, so it was most likely abandoned: no worker plays it any more.')
  })
})

describe('the words of the editor\'s line', () => {
  const NOTHING = { working: null, workingMs: null, waitingStep: null }
  const run = (status: string, over: Partial<RunDetail> = {}) => ({ id: 412, status, expired: false, ...over }) as RunDetail
  const step = (sequence: number, node_id: string) => ({ sequence, node_id }) as RunStep

  // Fails without: the words of the editor's line, which are those of a run's page.
  it('says what the run does now', () => {
    expect(runOfWords({ id: 412, version: { number: 1 } })).toBe('Run 412 of version 1.')
    expect(nowWords(run('running'), { working: step(3, 'write_report'), workingMs: 4_000, waitingStep: null })).toBe('Now running: step 3, write_report, for 4 s.')
    expect(nowWords(run('queued'), NOTHING)).toBe('This run waits on the queue.')
    expect(nowWords(run('running'), NOTHING)).toBe('This run has not finished.')
    expect(nowWords(run('running', { abandoned: true }), NOTHING)).toBe(abandonedWords())
    expect(nowWords(run('queued', { expired: true }), NOTHING)).toBe('')
    expect(nowWords(run('done'), NOTHING)).toBe('')
    expect(nowWords(run('failed', { failure: 'node' }), NOTHING)).toBe('')
    const waits = [{ id: 7, step: 6, node_id: 'review', kind: 'person', answer: null }] as unknown as RunDetail['waits']
    expect(nowWords(run('waiting', { waits }), { ...NOTHING, waitingStep: step(6, 'review') })).toBe('Now waiting: step 6, review, for a person.')
  })
})

describe('a run that waits for a run of its chain', () => {
  // Fails without: the page of a run that waits read every second in its first minute while the run it called plays.
  it('is read every second in the first minute while a run of the chain plays', () => {
    expect([pollMs({ status: 'waiting' }, true, 'running'), pollMs({ status: 'waiting' }, true, 'waiting'), pollMs({ status: 'waiting' }, false, 'running')]).toEqual([1_000, 10_000, 10_000])
  })
})
