import { describe, expect, it } from 'vitest'
import { nextTick, ref } from 'vue'
import { useRefusedSummary } from './refused'
import type { TryOutcome } from './outcome'

const tried = (alert: string | null): TryOutcome => ({ ok: false, alert, line: null, fields: {}, examples: {} })

describe('useRefusedSummary', () => {
  // Fails without: the outcome's summary winning over the try's, or the try's showing when neither refused.
  it('gives the summary of the outcome, else of the try, else none', () => {
    const outcome = ref<string | null>(null)
    const last = ref<TryOutcome | null>(null)
    const { summary } = useRefusedSummary(last, () => 0, () => (outcome.value === null ? null : { heading: outcome.value, intro: null, alert: null, stale: false }))

    expect(summary.value).toBeNull()

    last.value = tried('Stop.')

    expect(summary.value!.alert).toBe('Stop.')

    outcome.value = 'Not saved'

    expect(summary.value!.heading).toBe('Not saved')
  })

  // Fails without: toSummary focusing what summaryBox holds once the next tick has drawn it.
  it('focuses the box that summaryBox holds after the next tick', async () => {
    const { summaryBox, toSummary } = useRefusedSummary(ref(null), () => 0, () => null)
    let focused = 0
    summaryBox.value = { focus: () => focused++ }
    const done = toSummary()

    expect(focused).toBe(0)

    await done
    await nextTick()

    expect(focused).toBe(1)
  })
})
