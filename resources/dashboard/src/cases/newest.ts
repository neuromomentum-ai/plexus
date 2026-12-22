import { computed, type ComputedRef } from 'vue'
import type { Graph } from '../graph/edit'
import { useResource } from '../resource'
import type { FlowShown, VersionDetail } from '../types'

export function useNewest(slug: () => string): {
  /** The newest version's graph, or null: none yet, or it could not be read. */
  graph: ComputedRef<Graph | null>
  number: ComputedRef<number | null>
  state: ComputedRef<'loading' | 'ready'>
} {
  const flow = useResource<FlowShown>(() => `flows/${slug()}`)
  const id = computed(() => (flow.state.value === 'ready' ? (flow.data.value?.flow.latest_version?.id ?? null) : null))
  const version = useResource<{ version: VersionDetail }>(() => (id.value === null ? null : `versions/${id.value}`))
  const read = computed(() => (id.value !== null && version.data.value?.version.id === id.value ? version.data.value.version : null))

  const state = computed<'loading' | 'ready'>(() => {
    if (flow.state.value === 'loading') {
      return 'loading'
    }

    // Ready with no version of this id is a read that has not started yet.
    return id.value !== null && read.value === null && (version.state.value === 'loading' || version.state.value === 'ready') ? 'loading' : 'ready'
  })

  return {
    graph: computed(() => read.value?.graph ?? null),
    number: computed(() => (read.value === null ? null : (flow.data.value?.flow.latest_version?.number ?? null))),
    state,
  }
}
