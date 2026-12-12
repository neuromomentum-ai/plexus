import { computed, type ComputedRef, type Ref } from 'vue'
import { useResource, type ResourceState } from '../resource'
import type { FlowShown, VersionDetail } from '../types'
import { approvalNodes } from './approvals'

const NONE: readonly string[] = []

/**
 * The approval nodes of a flow's active version: null until they are read, and none when the flow has no active version or
 * the flow or its graph cannot be read. Nothing is read while they are not `wanted`.
 */
export function useApprovalNodes(flow: Ref<FlowShown | null>, flowState: Ref<ResourceState>, wanted: () => boolean): ComputedRef<readonly string[] | null> {
  const id = computed(() => (wanted() && flowState.value === 'ready' ? (flow.value?.flow.active_version?.id ?? null) : null))
  const { data, state } = useResource<{ version: VersionDetail }>(() => (id.value === null ? null : `versions/${id.value}`))

  return computed(() => {
    if (!wanted()) {
      return NONE
    }

    if (flowState.value === 'loading') {
      return null
    }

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
