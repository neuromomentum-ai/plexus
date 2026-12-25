import { describe, expect, it } from 'vitest'
import type { Change } from '../types'
import { announceFencesSaved, barLabel, byWords, chainLine, FENCES, footerWords, fieldSentence, noChangeWords, problemPlace, refusalLine, restingWords, spentOf, summarySentence, takeFencesSaved, whenWho } from './page'

const change = (actor: string | null, via: string, at: string | null = '2026-12-05T14:02:00Z'): Change => ({ id: 1, at, actor, via, changes: [] })

describe('whenWho', () => {
  it('says when and who for the box, without the zone, as F1 draws it', () => {
    expect(whenWho(change('ada@example.com', 'dashboard'))).toBe('5 Dec 2026, 14:02, ada@example.com:')
  })

  it('names the console and the application when nobody is named', () => {
    expect(whenWho(change(null, 'console', '2026-12-04T09:15:00Z'))).toBe('4 Dec 2026, 09:15, the console:')
    expect(whenWho(change(null, 'code'))).toBe("5 Dec 2026, 14:02, the application's code:")
    expect(whenWho(change(null, 'dashboard'))).toBe('5 Dec 2026, 14:02, the dashboard:')
  })

  it('leaves out a time it cannot read', () => {
    expect(whenWho(change('ada@example.com', 'dashboard', null))).toBe('ada@example.com:')
  })
})

describe('byWords', () => {
  it('says who saved and through what, as F5 draws it', () => {
    expect(byWords(change('ada@example.com', 'dashboard'))).toBe('by ada@example.com, in the dashboard')
    expect(byWords(change(null, 'console'))).toBe('by nobody named, from the console')
    expect(byWords(change(null, 'code'))).toBe("by nobody named, from the application's code")
  })
})

describe('restingWords', () => {
  const now = new Date('2026-12-06T14:00:00Z')

  it('says the flow does not rest', () => {
    expect(restingWords(null, now)).toEqual({ resting: false, text: 'Not resting' })
  })

  it('says until when it rests, by the clock of UTC, and the day when it is not today', () => {
    expect(restingWords('2026-12-06T14:32:00Z', now)).toEqual({ resting: true, text: 'Resting until 14:32 UTC' })
    expect(restingWords('2026-12-07T00:05:00Z', now)).toEqual({ resting: true, text: 'Resting until 7 Dec 2026, 00:05 UTC' })
  })
})

describe('spentOf', () => {
  it("says the spend, the limit and the share of it spent, in the budget's currency", () => {
    expect(spentOf(0.42, 1, 'EUR')).toEqual({ spent: '0.42', of: '1.00 EUR', share: 42, why: '' })
    expect(spentOf(3.18, 10, 'EUR')).toEqual({ spent: '3.18', of: '10.00 EUR', share: 32, why: '' })
  })

  it('never draws more than the whole, nor a share of a limit that is no number', () => {
    expect(spentOf(2.5, 1, 'EUR').share).toBe(100)
    expect(spentOf(1, 'x', 'EUR')).toEqual({ spent: '1.00', of: 'x EUR', share: 0, why: '' })
    expect(spentOf(1, 0, 'EUR').share).toBe(0)
  })

  it('says a spend that holds a call with no price as at least what it is', () => {
    expect(spentOf(0.42, 1, 'EUR', true)).toEqual({ spent: 'at least 0.42', of: '1.00 EUR', share: 42, why: ': some calls have no price' })
    expect(spentOf(0.42, 1, 'EUR', false)).toEqual({ spent: '0.42', of: '1.00 EUR', share: 42, why: '' })
  })

  it('rounds the share of a spend that holds a call with no price down, so it is at least that', () => {
    expect(spentOf(0.416, 1, 'EUR', true).share).toBe(41)
    expect(spentOf(0.29, 1, 'EUR', true).share).toBe(29)
    expect(spentOf(0.416, 1, 'EUR', false).share).toBe(42)
  })
})

describe('barLabel', () => {
  it("says the share of the day's or the month's budget spent", () => {
    expect(barLabel(42, "day's")).toBe("42 percent of the day's budget spent")
    expect(barLabel(100, "month's", false)).toBe("100 percent of the month's budget spent")
  })

  it('says a share that holds a call with no price as at least what it is, and why', () => {
    expect(barLabel(42, "day's", true)).toBe("At least 42 percent of the day's budget spent: some calls have no price")
    expect(barLabel(7, "month's", true)).toBe("At least 7 percent of the month's budget spent: some calls have no price")
  })
})

describe('spentSoFar', () => {
  it("says the day's and the month's spend", () => {
    expect(FENCES.spentSoFar(0.5, 2, 'EUR')).toBe('Spent so far: 0.50 EUR today, 2.00 EUR this month.')
    expect(FENCES.spentSoFar(0.5, 2, 'EUR', { day: false, month: false })).toBe('Spent so far: 0.50 EUR today, 2.00 EUR this month.')
  })

  it('says a period that holds a call with no price as at least what it is', () => {
    expect(FENCES.spentSoFar(0.5, 2, 'EUR', { day: false, month: true })).toBe(
      'Spent so far: 0.50 EUR today, at least 2.00 EUR this month: some calls have no price.',
    )
    expect(FENCES.spentSoFar(0.5, 2, 'EUR', { day: true, month: true })).toBe(
      'Spent so far: at least 0.50 EUR today, at least 2.00 EUR this month: some calls have no price.',
    )
  })
})

describe('problemPlace', () => {
  it("names a limit's field by the limit's number, counted from 1, and its label", () => {
    expect(problemPlace('limits.1.max')).toEqual({ label: 'Limit 2, at most', field: 'limits.1.max' })
    expect(problemPlace('limits.0.per_hours')).toEqual({ label: 'Limit 1, in hours', field: 'limits.0.per_hours' })
    expect(problemPlace('limits.0.by')).toEqual({ label: 'Limit 1, counts by', field: 'limits.0.by' })
  })

  it("leads a fault of the limit as a whole to its first field", () => {
    expect(problemPlace('limits.2.entry')).toEqual({ label: 'Limit 3', field: 'limits.2.name' })
  })

  it('names the fields of the budget, the breaker, the time and the words', () => {
    expect(problemPlace('budget.day')).toEqual({ label: 'A day', field: 'budget.day' })
    expect(problemPlace('budget.usd_rate')).toEqual({ label: 'One dollar buys', field: 'budget.usd_rate' })
    expect(problemPlace('breaker.window_minutes')).toEqual({ label: 'Within minutes', field: 'breaker.window_minutes' })
    expect(problemPlace('time_limit')).toEqual({ label: 'A run may take, seconds', field: 'time_limit' })
    // Fails without: the chain budget's fault listed with no link to its field.
    expect(problemPlace('chain_budget')).toEqual({ label: 'A chain it begins may spend, in US dollars', field: 'chain_budget' })
    expect(problemPlace('refused.rate')).toEqual({ label: 'When a limit is reached', field: 'refused.rate' })
  })

  it('has no field for what is of none: the fences as a whole, the other settings, a place it does not know', () => {
    expect(problemPlace('fences')).toBeNull()
    expect(problemPlace('settings')).toBeNull()
    expect(problemPlace('refused.other')).toBeNull()
    expect(problemPlace('budget.extra')).toBeNull()
  })
})

describe('fieldSentence and summarySentence', () => {
  it("say a field's fault without the place the server names, under the field and after its link", () => {
    expect(fieldSentence('limits.1.max', 'settings.limits.1.max must be an integer of at least 1')).toBe('Must be an integer of at least 1.')
    expect(summarySentence('limits.1.max', 'settings.limits.1.max must be an integer of at least 1')).toBe('must be an integer of at least 1.')
    expect(fieldSentence('time_limit', 'settings.time_limit must be an integer from 1 to 600')).toBe('Must be an integer from 1 to 600.')
    expect(fieldSentence('limits.0.entry', 'settings.limits.0 must be an object')).toBe('Must be an object.')
  })

  it('say a sentence that does not name its place as the server wrote it', () => {
    expect(fieldSentence('budget.day', 'Too much.')).toBe('Too much.')
    expect(summarySentence('budget.day', 'Too much.')).toBe('Too much.')
  })
})

describe('announceFencesSaved and takeFencesSaved', () => {
  it("are said once, on the saved flow's page", () => {
    announceFencesSaved('fenced')

    expect(takeFencesSaved('other')).toBeNull()
    announceFencesSaved('fenced')
    expect(takeFencesSaved('fenced')).toBe('The fences are saved.')
    expect(takeFencesSaved('fenced')).toBeNull()
  })
})

describe('footerWords', () => {
  it('says the approved sentence of F5 while "Older changes" stands below', () => {
    expect(footerWords(true)).toBe('Fifty to a page, with "Older changes" below. A change is kept as long as the flow is.')
  })

  it('says the short one when no older change is below', () => {
    expect(footerWords(false)).toBe('Fifty to a page. A change is kept as long as the flow is.')
  })
})

describe('noChangeWords', () => {
  it('says no change is recorded on the first page, and that a page past the last holds none', () => {
    expect(noChangeWords(1)).toBe('No change of its settings is recorded.')
    expect(noChangeWords(3)).toBe('This page holds no change: the changes end on an earlier page.')
  })
})

describe('refusalLine', () => {
  const problems = 'The fences have problems.'
  const application = 'The application refused these fences.'

  it('leaves out that the fences have problems, or that the application refused them, while the list says what', () => {
    expect(refusalLine(problems, 2, 2)).toBeNull()
    expect(refusalLine(application, 1, 1)).toBeNull()
  })

  it('does not say it once the last field said is typed in again, which would announce it anew', () => {
    expect(refusalLine(problems, 0, 1)).toBeNull()
  })

  it('says it when the refusal named nothing, and says any other sentence', () => {
    expect(refusalLine(problems, 0, 0)).toBe(problems)
    expect(refusalLine('The fences could not be saved.', 0, 0)).toBe('The fences could not be saved.')
    expect(refusalLine('The flow has other problems.', 1, 1)).toBe('The flow has other problems.')
    expect(refusalLine(null, 0, 0)).toBeNull()
  })
})

describe('FENCES', () => {
  it('says a flow without a budget in the approved words', () => {
    expect(FENCES.noBudget).toBe('No budget: nothing it spends is counted against a budget.')
  })
})

describe('chainHelp', () => {
  const said =
    "What a run of this flow and every run it starts, directly or through other runs, may spend together, the first run included. In US dollars, as a run's cost is kept: the flows of one chain may have budgets in different currencies. Once it is spent, a start that would join the chain is refused. "

  // Fails without: the help, or a last sentence that hides the application's default.
  it('ends by what an empty field means', () => {
    expect(FENCES.chainHelp(null)).toBe(`${said}Empty: no chain budget.`)
    expect(FENCES.chainHelp(2)).toBe(`${said}Empty: the 2.00 USD the application sets for every flow (plexus.chain.budget).`)
  })
})

describe('chainLine', () => {
  const read = (settings: Parameters<typeof chainLine>[0], applications: number | null) => {
    const line = chainLine(settings, applications)

    return [line.before, line.strong, line.after]
  }

  // Fails without: the flow's own bound, the application's, or that neither holds, said on the flow's page.
  it("says the flow's own, else the application's default, else that depth alone bounds", () => {
    expect(read({ chain_budget: 0.5 }, 2)).toEqual(['A chain it begins may spend ', '0.50 USD', '.'])
    expect(read({}, 2)).toEqual(['A chain it begins may spend ', '2.00 USD', ", the application's default."])
    expect(read({ chain_budget: null }, null)).toEqual(['No chain budget: a chain it begins is bounded by its depth alone.', null, ''])
  })

  // Fails without: a stored value the engine counts as none, named as the bound that holds.
  it.each([0, -1, '9'])('counts %s as none, as the engine does', (stored) => {
    expect(read({ chain_budget: stored }, 2)[2]).toBe(", the application's default.")
  })
})
