import { computed, ref, type Ref } from 'vue'
import { focusDrawn } from '../navigation'
import type { TryOutcome } from './outcome'
import { triedSummary, type Summary } from './page'

/** The summary above a case form (the outcome's, else the last try's) and the box it is drawn in, which toSummary focuses. */
export function useRefusedSummary(tried: Ref<TryOutcome | null>, listed: () => number, ofOutcome: (listed: number) => Summary | null) {
  const summary = computed(() => ofOutcome(listed()) ?? triedSummary(tried.value, listed()))
  const summaryBox = ref<{ focus: () => void } | null>(null)
  const toSummary = (): Promise<void> => focusDrawn(summaryBox)

  return { summary, summaryBox, toSummary }
}
