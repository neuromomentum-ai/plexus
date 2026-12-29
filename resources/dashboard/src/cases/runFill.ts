import { computed, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import type { PlacedFault } from './page'
import { useResource, type ResourceState } from '../resource'
import type { CasesAnswer } from '../types'
import { caseFromRun, FROM_RUN, owesChoice, type RunCase } from './fromRun'
import type { CaseForm } from './form'

/** What the form of a new case and the set's form share of a run named in the address. */

/** The run as the address names it; null where it names none. */
function namedRun(query: Record<string, unknown>): string | null {
  const raw = query.run

  return raw === undefined || raw === null || raw === '' ? null : String(raw)
}

/** The run the address names (`?run=812`), read as what a case takes from it, for the form of a new case and of a set. */
export function useRunFill(slug: () => string, asks: () => boolean) {
  const route = useRoute()
  const named = computed(() => namedRun(route.query))
  const id = computed(() => (named.value !== null && /^\d+$/.test(named.value) && Number(named.value) > 0 ? Number(named.value) : null))
  const found = useResource<RunCase>(() => (asks() && id.value !== null ? `flows/${encodeURIComponent(slug())}/runs/${id.value}/case` : null))

  /** `none` where the address names no run or the page does not ask. A read of another run counts as still to come. */
  const state = computed<ResourceState | 'none'>(() => {
    if (named.value === null || !asks()) {
      return 'none'
    }

    if (id.value === null) {
      return 'missing'
    }

    return found.state.value === 'ready' && found.data.value?.run.id !== id.value ? 'loading' : found.state.value
  })
  const read = computed(() => (state.value === 'ready' ? found.data.value : null))
  const missing = computed(() => (state.value === 'missing' && named.value !== null ? FROM_RUN.noRun(named.value) : null))

  return { id, state, read, missing }
}

/**
 * The run of one of the two forms. A flow with no set takes its first case on the set's form, any other on the form of
 * a new case: where `here` is true and the address names a run, the page that is not the one for it sends it there,
 * once `leave` has been called for it to let go of its kept edits, so that nothing is asked on the way.
 */
export function useRunPage(page: 'case-new' | 'case-set', slug: () => string, cases: () => CasesAnswer | null, leave: () => void, here: () => boolean = () => true) {
  const route = useRoute()
  const router = useRouter()
  const answer = computed(() => (here() && cases()?.can_change === true ? cases() : null))
  const fits = computed(() => answer.value !== null && (answer.value.set === null) === (page === 'case-set'))
  const elsewhere = computed(() => answer.value !== null && !fits.value && namedRun(route.query) !== null)
  const run = useRunFill(slug, () => fits.value)

  watch(
    elsewhere,
    (goes) => {
      if (goes) {
        leave()
        void router.replace({ name: page === 'case-set' ? 'case-new' : 'case-set', params: { slug: slug() }, query: { run: route.query.run } })
      }
    },
    { immediate: true },
  )

  /** The state the page shows in place of its form while the run is not there for it; null where it is, or none is named. */
  const away = computed<ResourceState | null>(() => {
    if (elsewhere.value) {
      return 'loading'
    }

    return run.state.value === 'none' || run.state.value === 'ready' ? null : run.state.value
  })

  return { ...run, away }
}

/** The case made for the flow, filled from the run where one was read. */
export const filledBy = (read: RunCase | null, made: CaseForm): CaseForm => (read === null ? made : caseFromRun(read, made))

/** What a save says of a form that still owes the choice of a side. */
export const choiceFault = (form: CaseForm | null): Record<string, string[]> => (owesChoice(form) ? { answer: [FROM_RUN.unmarked(form!.from!.run.id)] } : {})

/** The places of what was said, with the choice's sentence under the choice: the list gives it no link. */
export function withChoiceFault<Said extends { items: PlacedFault[]; byField: Record<string, string[]> }>(said: Said, fields: Record<string, string[]>): Said {
  return fields.answer === undefined ? said : { ...said, byField: { ...said.byField, answer: fields.answer } }
}
