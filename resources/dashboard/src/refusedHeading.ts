import { ref } from 'vue'

/**
 * The heading of a refused save's box, which says that nothing was saved: none while that is not known, over a save that
 * got no answer and over the stale one after it, whose change may be this person's own. `begun` is for a form begun again.
 */
export function useRefusedHeading() {
  const unsure = ref(false)

  return {
    /** A write was refused. */
    refused: (outcome: { lost: boolean }): void => void (unsure.value ||= outcome.lost),
    begun: (): void => void (unsure.value = false),
    over: (outcome: { lost: boolean; stale: boolean }, heading: string): string | null => (outcome.lost || (outcome.stale && unsure.value) ? null : heading),
  }
}
