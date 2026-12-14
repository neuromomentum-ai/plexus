import { computed, type ComputedRef, type Ref } from 'vue'
import { useResource, type ResourceState } from '../resource'
import type { FlowShown, VersionDetail } from '../types'
import { approvalNodes } from './approvals'

const NONE: readonly string[] = []

/** The approval nodes of the version of this id: null until its graph is read, and none with no id or a graph that cannot be read. */
function useNodesOf(id: ComputedRef<number | null>): ComputedRef<readonly string[] | null> {
  const { data, state } = useResource<{ version: VersionDetail }>(() => (id.value === null ? null : `versions/${id.value}`))

  return computed(() => {
    if (id.value === null) {
      return NONE
    }

    if (data.value?.version.id === id.value) {
      return approvalNodes(data.value.version.graph)
    }

    // Ready without this version's graph is a read that has not started yet.
    return state.value === 'loading' || state.value === 'ready' ? null : NONE
  })
}

/**
 * The approval nodes of a flow's active version and, after them, those of its newest version that the active one lacks:
 * null until both are read, and none of a version there is not or that cannot be read. Nothing is read while they are not
 * `wanted`.
 */
export function useApprovalNodes(flow: Ref<FlowShown | null>, flowState: Ref<ResourceState>, wanted: () => boolean): ComputedRef<readonly string[] | null> {
  const shown = computed(() => (wanted() && flowState.value === 'ready' ? (flow.value?.flow ?? null) : null))
  const active = computed(() => shown.value?.active_version?.id ?? null)
  const newest = computed(() => {
    const id = shown.value?.latest_version?.id ?? null

    return id === active.value ? null : id
  })
  const ofActive = useNodesOf(active)
  const ofNewest = useNodesOf(newest)

  return computed(() => {
    if (!wanted()) {
      return NONE
    }

    if (flowState.value === 'loading' || ofActive.value === null || ofNewest.value === null) {
      return null
    }

    return [...new Set([...ofActive.value, ...ofNewest.value])]
  })
}
